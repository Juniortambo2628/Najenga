<?php

namespace Database\Factories;

use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProjectZoneFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => fake()->randomElement(['Kitchen', 'Living room', 'Garden', 'Main bedroom', 'Bathroom']),
            'budget' => fake()->optional()->numberBetween(50000, 900000),
            'position' => 0,
        ];
    }
}
