<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs after the app boots but before RefreshDatabase: refuse to touch a non-test database.
     */
    protected function setUpTraits()
    {
        if (! $this->app->environment('testing')) {
            throw new RuntimeException('Tests are not running in the "testing" environment (cached config?). Run: sail artisan optimize:clear');
        }

        return parent::setUpTraits();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
