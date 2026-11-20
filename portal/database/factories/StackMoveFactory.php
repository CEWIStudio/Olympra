<?php

namespace Database\Factories;

use App\Models\StackMove;
use Illuminate\Database\Eloquent\Factories\Factory;

class StackMoveFactory extends Factory
{
    protected $model = StackMove::class;

    public function definition(): array
    {
        return ['target_port' => 20080, 'state' => 'planned', 'plan' => [], 'result' => null];
    }
}
