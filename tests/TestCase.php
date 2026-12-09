<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests render panel HTML, not CSS: the staffsus Vite theme is only built in the Docker image,
     * so without this every full-page render would fail on a missing Vite manifest in CI.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }
}
