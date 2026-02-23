<?php

namespace App\Services;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class CryptoBalanceService
{
    public function registerDeposit(
        User $user,
        string $currency,
        int $amountAtomic,
        string $idempotencyKey,
        array $meta = [],
        int $riskScore = 0
    ): WalletTransaction {
        $this->assertAmount($amountAtomic);
        $this->assertRiskScore($riskScore);

        return DB::transaction(function () use ($user, $currency, $amountAtomic, $idempotencyKey, $meta, $riskScore): WalletTransaction {
            $existing = WalletTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $wallet = $this->findOrCreateWallet($user, $currency);

            return $wallet->transactions()->create([
                'idempotency_key' => $idempotencyKey,
                'type' => WalletTransaction::TYPE_DEPOSIT,
                'status' => WalletTransaction::STATUS_PENDING,
                'amount_atomic' => $amountAtomic,
                'risk_score' => $riskScore,
                'meta' => $meta,
            ]);
        });
    }

    public function confirmDeposit(string $idempotencyKey): WalletTransaction
    {
        return DB::transaction(function () use ($idempotencyKey): WalletTransaction {
            $transaction = WalletTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->firstOrFail();

            if ($transaction->status === WalletTransaction::STATUS_CONFIRMED) {
                return $transaction;
            }

            if ($transaction->status !== WalletTransaction::STATUS_PENDING || $transaction->type !== WalletTransaction::TYPE_DEPOSIT) {
                throw new RuntimeException('Only pending deposit transaction can be confirmed.');
            }

            $wallet = Wallet::query()
                ->whereKey($transaction->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            $wallet->balance_atomic += $transaction->amount_atomic;
            $wallet->save();

            $transaction->status = WalletTransaction::STATUS_CONFIRMED;
            $transaction->confirmed_at = now();
            $transaction->save();

            return $transaction;
        });
    }

    public function registerSpend(
        User $user,
        string $currency,
        int $amountAtomic,
        string $idempotencyKey,
        string $type = WalletTransaction::TYPE_WITHDRAWAL,
        array $meta = [],
        int $riskScore = 0
    ): WalletTransaction {
        $this->assertAmount($amountAtomic);
        $this->assertRiskScore($riskScore);
        $this->assertSpendType($type);

        return DB::transaction(function () use ($user, $currency, $amountAtomic, $idempotencyKey, $type, $meta, $riskScore): WalletTransaction {
            $existing = WalletTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $wallet = $this->findOrCreateWallet($user, $currency);

            if ($wallet->availableAtomic() < $amountAtomic) {
                throw new RuntimeException('Insufficient available balance.');
            }

            $wallet->locked_atomic += $amountAtomic;
            $wallet->save();

            return $wallet->transactions()->create([
                'idempotency_key' => $idempotencyKey,
                'type' => $type,
                'status' => WalletTransaction::STATUS_PENDING,
                'amount_atomic' => $amountAtomic,
                'risk_score' => $riskScore,
                'meta' => $meta,
            ]);
        });
    }

    public function confirmSpend(string $idempotencyKey): WalletTransaction
    {
        return DB::transaction(function () use ($idempotencyKey): WalletTransaction {
            $transaction = WalletTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->firstOrFail();

            if ($transaction->status === WalletTransaction::STATUS_CONFIRMED) {
                return $transaction;
            }

            if ($transaction->status !== WalletTransaction::STATUS_PENDING || $transaction->type === WalletTransaction::TYPE_DEPOSIT) {
                throw new RuntimeException('Only pending spend transaction can be confirmed.');
            }

            $wallet = Wallet::query()
                ->whereKey($transaction->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($wallet->locked_atomic < $transaction->amount_atomic || $wallet->balance_atomic < $transaction->amount_atomic) {
                throw new RuntimeException('Wallet amount mismatch.');
            }

            $wallet->locked_atomic -= $transaction->amount_atomic;
            $wallet->balance_atomic -= $transaction->amount_atomic;
            $wallet->save();

            $transaction->status = WalletTransaction::STATUS_CONFIRMED;
            $transaction->confirmed_at = now();
            $transaction->save();

            return $transaction;
        });
    }

    public function rejectSpend(string $idempotencyKey, string $reason = 'risk_rejected'): WalletTransaction
    {
        return DB::transaction(function () use ($idempotencyKey, $reason): WalletTransaction {
            $transaction = WalletTransaction::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->firstOrFail();

            if ($transaction->status !== WalletTransaction::STATUS_PENDING) {
                return $transaction;
            }

            if ($transaction->type === WalletTransaction::TYPE_DEPOSIT) {
                throw new RuntimeException('Only pending spend transaction can be rejected.');
            }

            $wallet = Wallet::query()
                ->whereKey($transaction->wallet_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($wallet->locked_atomic < $transaction->amount_atomic) {
                throw new RuntimeException('Wallet lock amount mismatch.');
            }

            $wallet->locked_atomic -= $transaction->amount_atomic;
            $wallet->save();

            $transaction->status = WalletTransaction::STATUS_FAILED;
            $transaction->risk_note = $reason;
            $transaction->save();

            return $transaction;
        });
    }

    protected function findOrCreateWallet(User $user, string $currency): Wallet
    {
        $normalizedCurrency = strtoupper($currency);

        $wallet = Wallet::query()
            ->where('user_id', $user->id)
            ->where('currency', $normalizedCurrency)
            ->lockForUpdate()
            ->first();

        if ($wallet !== null) {
            return $wallet;
        }

        return Wallet::query()->create([
            'user_id' => $user->id,
            'currency' => $normalizedCurrency,
            'balance_atomic' => 0,
            'locked_atomic' => 0,
        ]);
    }

    protected function assertAmount(int $amountAtomic): void
    {
        if ($amountAtomic <= 0) {
            throw new InvalidArgumentException('Amount must be positive.');
        }
    }

    protected function assertRiskScore(int $riskScore): void
    {
        if ($riskScore < 0 || $riskScore > 100) {
            throw new InvalidArgumentException('Risk score must be between 0 and 100.');
        }
    }

    protected function assertSpendType(string $type): void
    {
        $allowedTypes = [
            WalletTransaction::TYPE_WITHDRAWAL,
            WalletTransaction::TYPE_PAYMENT,
            WalletTransaction::TYPE_FEE,
        ];

        if (! in_array($type, $allowedTypes, true)) {
            throw new InvalidArgumentException('Unsupported spend type.');
        }
    }
}
