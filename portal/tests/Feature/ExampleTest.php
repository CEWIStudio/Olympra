<?php

namespace Tests\Feature;

use App\Services\PersonalSshKeys;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_health_returns_status_without_pruning_ssh_keys(): void
    {
        $this->mock(PersonalSshKeys::class)->shouldNotReceive('prune');

        $this->getJson('/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
