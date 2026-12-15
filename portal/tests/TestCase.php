<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase reuses user IDs across independent test cases.
        config(['cache.api_limiter' => 'array']);
    }
}
