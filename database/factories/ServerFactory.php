<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class ServerFactory extends Factory
{
    public function definition(): array
    {
        return [
            // The server form refuses an apostrophe.
            'name' => str_replace("'", '', fake()->unique()->name()),
            'ip' => fake()->unique()->ipv4(),
            'private_key_id' => 1,
        ];
    }
}
