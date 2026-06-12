<?php

// Pest-style file (no class declared) that is only ever loaded through the
// Composer autoloader — it is outside the phpunit.xml testsuite directories.

uses(Tests\TestCase::class);

it('passes in support file One', function () {
    expect(true)->toBeTrue();
});
