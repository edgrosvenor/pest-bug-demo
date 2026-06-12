# Pest ≥ 4.5 `--parallel` crash: `TestCaseAlreadyInUse` on `vendor/composer/ClassLoader.php`

Minimal, framework-free reproduction of a regression introduced in **Pest v4.5.0**: when any
Pest registration call (`uses()`, `test()`, `it()`, `beforeEach()`, …) executes while a file is
being included **through the Composer autoloader**, Pest attributes the registration to
`vendor/composer/ClassLoader.php` instead of the real file. In `--parallel` runs,
`ClassLoader.php` then enters the list of test files distributed to paratest workers and the
run crashes fatally:

```
Pest\Exceptions\FatalException
  Uncaught Pest\Exceptions\TestCaseAlreadyInUse: Test case [Tests\TestCase] can not be used.
  The folder [/.../vendor/composer/ClassLoader.php] already uses the test case [Tests\TestCase].
  at vendor/pestphp/pest/src/Repositories/TestRepository.php:191
```

Serial runs pass. Pest 4.4.x passes in both modes.

## Reproduce

```bash
composer install
vendor/bin/pest             # 8 passed — OK
vendor/bin/pest --parallel  # CRASH: TestCaseAlreadyInUse on ClassLoader.php
```

The crash is timing-dependent (which worker is handed `ClassLoader.php`, and how many tests it
has run by then), but reproduces reliably with this layout.

### Version matrix (verified)

| Version | Serial | Parallel |
|---|---|---|
| v4.4.6 | ✅ 8 passed | ✅ 8 passed |
| v4.5.0 | ✅ 8 passed | 💥 `TestCaseAlreadyInUse` on `ClassLoader.php` |
| v4.7.3 | ✅ 8 passed | 💥 `TestCaseAlreadyInUse` on `ClassLoader.php` |

Check other versions with e.g. `composer require --dev "pestphp/pest:4.4.6" -W`.

Verified on PHP 8.4.21 (CLI, NTS), phpunit 12.5.29, paratest 7.20.0, macOS.

## How the repro works

```
tests/
├── Pest.php                 # binds Tests\TestCase to Feature/, simulates class discovery
├── TestCase.php
├── Feature/
│   └── Example1Test.php …   # 8 trivial passing tests
└── Support/
    ├── PestStyleOneTest.php # Pest-style files (top-level uses()/it(), NO class) that are
    └── PestStyleTwoTest.php # OUTSIDE every phpunit.xml testsuite
```

`tests/Pest.php` calls `class_exists(Tests\Support\PestStyleOneTest::class)` — once at top
level (fires during collection in the paratest master process) and once in a `beforeEach()`
(fires per test, in every worker). The class doesn't exist — those files are Pest-style and
declare no class — so Composer's PSR-4 fallback finds the file on disk and `include`s it. Its
top-level `uses()`/`it()` calls execute inside an autoload call stack, and Pest ≥ 4.5
attributes all of them to `vendor/composer/ClassLoader.php`.

The `class_exists()` probe (wrapped in a catch-all) simulates what real frameworks do during
boot. The case where we hit this in production: **Laravel's console command discovery** scans
`app/Console/Commands`, derives a class name from each filename, and reflects it inside
`rescue()`. A Pest-style test file co-located in that directory triggers this exact chain on
every application boot — which Laravel's parallel test runner does in the master process and
every worker does per test.

## Root cause

Two changes that landed together in v4.5.0:

1. **`src/Support/Backtrace.php`** — `testFile()` walks the backtrace outward, keeping the last
   file-bearing frame, until it reaches Pest's suite-loader frame. v4.5.0 replaced
   `assert(array_key_exists('file', $trace))` with `break` when a frame has no `file` key.
   The `ClassLoader->loadClass` frame has no `file` (invoked by the engine via
   `spl_autoload_call`), so the walk stops there and returns the last file it saw:
   `vendor/composer/ClassLoader.php` itself.

2. **`src/Functions.php`** — `uses()`, `beforeEach()`, `afterEach()`, `covers()`, `mutates()`
   and `pest()` switched from `Backtrace::file()` (immune — the call-site frame carries the
   real filename) to `Backtrace::testFile()`, so the `uses()` path bindings are misattributed
   too.

The misattributed `it()` calls create a test-case factory keyed to `ClassLoader.php` in the
master process; `WrapperRunner::getTestFiles()` merges Pest's registered filenames into the
distribution list, so a worker is told to `runTest('vendor/composer/ClassLoader.php')`.
Each worker has meanwhile accumulated one misattributed `uses(Tests\TestCase::class)` binding
for that path per autoload re-include (Composer re-`include`s the file on every probe, since
the class never gets defined). When the worker builds the test case for that "file", the
second binding finds the class already assigned and throws `TestCaseAlreadyInUse`.

**Why 4.4.x looked fine:** the old `assert()` threw an `AssertionError` (assertions on) or the
following line threw `TypeError: str_replace(): Argument #3 ($subject) must be of type
array|string, null given` (assertions off) inside the autoload include. Framework catch-alls
(like Laravel's `rescue()`) swallowed it, so nothing was ever registered under a vendor path
and parallel runs stayed green — silently. v4.5.0 turned that silent abort into a "successful"
misattribution.

## Suggested fix directions

1. In `Backtrace::testFile()`, don't terminate the walk on autoloader frames — skip
   `spl_autoload_call`/`ClassLoader` frames so attribution lands on the real file, or keep the
   innermost file-bearing frame seen before the autoload boundary.
2. Never return a `vendor/` path from `testFile()`; throw a descriptive error naming the real
   file instead ("test registration happened while the file was being loaded by the Composer
   autoloader").
3. Defensively filter `vendor/composer/*` paths out of `WrapperRunner::getTestFiles()` so a
   misattribution can never crash workers.

## Workaround for affected users

Make sure no Pest-style (function-based) test file can be reached by the Composer autoloader:
any file whose PSR-4-implied class name might be probed by a framework must either be a
class-based PHPUnit test or live outside autoloadable/scanned paths. For the Laravel case:
never put Pest-style test files in `app/Console/Commands` — class-based test files there are
harmless, because the autoload finds a real class and no top-level code runs.
