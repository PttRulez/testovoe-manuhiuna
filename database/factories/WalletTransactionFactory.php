<?php

namespace Database\Factories;

use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\WalletTransaction>
 */
class WalletTransactionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wallet_id' => Wallet::factory(),
            'idempotency_key' => (string) fake()->uuid(),
            'type' => WalletTransaction::TYPE_DEPOSIT,
            'status' => WalletTransaction::STATUS_PENDING,
            'amount_atomic' => fake()->numberBetween(1, 10_000_000),
            'risk_score' => fake()->numberBetween(0, 100),
            'risk_note' => null,
            'meta' => null,
            'confirmed_at' => null,
        ];
    }
}
