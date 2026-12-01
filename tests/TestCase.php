<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Sleep;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Never really wait: a test that needs to know how long the application waits asks the fake (Sleep::fake()).
     */
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
