<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\CalendarItem>
 */
class CalendarItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition()
    {
        return [
            'day_of_week' => 1,
            'frequency' => 'weekly',
            'start_time' => '08:00',
            'stop_time' => '12:00',
        ];
    }
}
