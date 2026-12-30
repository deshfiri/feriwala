<?php

namespace Database\Factories;

use App\Domain\Account\Models\PendingRegistration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PendingRegistration>
 */
class PendingRegistrationFactory extends Factory
{
    protected $model = PendingRegistration::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'mobile' => '+88017'.fake()->unique()->numerify('########'),
            'password' => 'password',
            'country' => 'BD',
            'locale' => 'en',
            'expires_at' => now()->addDays(PendingRegistration::DAYS),
        ];
    }

    /** Nobody verified it in time. */
    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subMinute()]);
    }
}
