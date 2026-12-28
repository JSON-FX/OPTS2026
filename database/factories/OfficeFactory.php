<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Office;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<\App\Models\Office>
 */
class OfficeFactory extends Factory
{
    protected $model = Office::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->unique()->company.' Office',
            'type' => $this->faker->randomElement(['Administrative', 'Executive', 'Financial']),
            // Keep generated codes distinct from named office fixtures such as MBO.
            'abbreviation' => $this->faker->unique()->numerify('TST-#####'),
            'is_active' => true,
            'sso_id' => $this->faker->unique()->numberBetween(1000, 100000000),
        ];
    }
}
