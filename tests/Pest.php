<?php

uses(Tests\TestCase::class)->in('Feature');

/*
 * Simulates a framework probing classes by name while booting the application.
 * Real-world example: Laravel's console command discovery reflects a class
 * name derived from every file in app/Console/Commands, wrapped in rescue()
 * (a catch-all). When a Pest-style test file is co-located there, the implied
 * class does not exist, so Composer's PSR-4 fallback includes the file via
 * the autoloader, executing its top-level uses()/it() calls inside an
 * autoload call stack.
 *
 * Top-level call below: fires during collection in the main process.
 * beforeEach: fires per test, like a framework booting a fresh app per test.
 */
function simulateFrameworkClassDiscovery(): void
{
    foreach ([Tests\Support\PestStyleOneTest::class, Tests\Support\PestStyleTwoTest::class] as $class) {
        try {
            class_exists($class);
        } catch (Throwable) {
            // Mirrors Laravel's rescue() around command discovery.
        }
    }
}

simulateFrameworkClassDiscovery();

beforeEach(function (): void {
    simulateFrameworkClassDiscovery();
});
