<?php

namespace Database\Factories;

use App\Models\AccountNote;
use App\Models\Party;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AccountNote>
 */
class AccountNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => fn (): int => Tenant::create(['name' => fake()->company()])->id,
            'party_id' => fn (array $attributes): int => Party::create(['tenant_id' => $attributes['tenant_id'], 'name' => fake()->name(), 'type' => 'customer'])->id,
            'type' => AccountNote::CREDIT,
            'note_number' => 'CN-'.fake()->unique()->numerify('######'),
            'amount' => fake()->randomFloat(2, 1, 500),
            'note_date' => now()->toDateString(),
            'notes' => null,
        ];
    }

    public function debit(): static
    {
        return $this->state(fn (): array => ['type' => AccountNote::DEBIT, 'note_number' => 'DN-'.fake()->unique()->numerify('######')]);
    }
}
