<?php

namespace Tests\Feature;

use App\Http\Middleware\ApiRateLimit;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApiRateLimitTest extends TestCase
{
    public function test_api_budget_is_per_user_and_recovers_after_one_minute(): void
    {
        config(['cache.api_limiter' => 'file']);
        $this->freezeTime();
        Route::get('/limit-test', fn () => response('ok'))->middleware(ApiRateLimit::class);
        $user = new GenericUser(['id' => Str::uuid()->toString()]);
        $this->actingAs($user);
        for ($i = 1; $i <= 120; $i++) {
            $this->getJson('/limit-test')->assertOk()->assertHeader('X-RateLimit-Remaining', 120 - $i);
        }
        $this->getJson('/limit-test')->assertStatus(429)->assertHeader('Retry-After', 60);
        $this->actingAs(new GenericUser(['id' => Str::uuid()->toString()]));
        $this->getJson('/limit-test')->assertOk()->assertHeader('X-RateLimit-Remaining', 119);
        $this->travel(61)->seconds();
        $this->actingAs($user)->getJson('/limit-test')->assertOk()->assertHeader('X-RateLimit-Remaining', 119);
    }
}
