<?php

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\CryptoBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('registers and confirms deposit idempotently', function () {
    $user = User::factory()->create();
    $service = app(CryptoBalanceService::class);

    // Создаем депозит. Он пока ещё не подтвержден
    $pending = $service->registerDeposit($user, 'btc', 50_000, 'dep-1', ['txid' => '0xabc'], 5);
    $duplicate = $service->registerDeposit($user, 'btc', 50_000, 'dep-1', ['txid' => '0xabc'], 5);
    
    // Проверяем не создался ли дупликат. На случай повторных запросов по одной транзакции, например
    expect($pending->is($duplicate))->toBeTrue();

    // Пока что баланс кошелька должен остаться неизменным
    $wallet = Wallet::query()->where('user_id', $user->id)->where('currency', 'BTC')->firstOrFail();
    expect($wallet->balance_atomic)->toBe(0);
    expect($wallet->locked_atomic)->toBe(0);
    
    // Подтверждаем завершение депозита
    $service->confirmDeposit('dep-1');
    $service->confirmDeposit('dep-1');

    $wallet->refresh();
    $pending->refresh();

    expect($wallet->balance_atomic)->toBe(50_000);
    expect($wallet->locked_atomic)->toBe(0);
    expect($pending->status)->toBe(WalletTransaction::STATUS_CONFIRMED);
});

it('reserves funds on spend registration and rejects overdraft', function () {
    $user = User::factory()->create();
    $wallet = Wallet::factory()->for($user)->create([
        'currency' => 'BTC',
        'balance_atomic' => 100_000,
        'locked_atomic' => 0,
    ]);
    $service = app(CryptoBalanceService::class);
    
    // Создаем вывод средств. Он пока ещё не подтвержден
    $service->registerSpend($user, 'btc', 70_000, 'wd-1', WalletTransaction::TYPE_WITHDRAWAL);

    // проверяем, что с баланса ещё не списались средства, но уже залочены в размере вывода
    $wallet->refresh();
    expect($wallet->balance_atomic)->toBe(100_000);
    expect($wallet->locked_atomic)->toBe(70_000);
    
    // проверяем, что мы не сможем сделать заявку на ещё один вывод, когда у нас уже висит одна
    expect(fn () => $service->registerSpend($user, 'btc', 40_000, 'wd-2', WalletTransaction::TYPE_WITHDRAWAL))
        ->toThrow(RuntimeException::class, 'Insufficient available balance.');
});

it('confirms and rejects spend correctly', function () {
    $user = User::factory()->create();
    $wallet = Wallet::factory()->for($user)->create([
        'currency' => 'BTC',
        'balance_atomic' => 200_000,
        'locked_atomic' => 0,
    ]);
    $service = app(CryptoBalanceService::class);
    
    // Проверяем стандартный кейс, когда создали трату и она прошла успешно
    $service->registerSpend($user, 'BTC', 80_000, 'pay-1', WalletTransaction::TYPE_PAYMENT);
    $service->confirmSpend('pay-1');
    $service->confirmSpend('pay-1');

    $wallet->refresh();
    $confirmed = WalletTransaction::query()->where('idempotency_key', 'pay-1')->firstOrFail();

    expect($wallet->balance_atomic)->toBe(120_000);
    expect($wallet->locked_atomic)->toBe(0);
    expect($confirmed->status)->toBe(WalletTransaction::STATUS_CONFIRMED);

    $service->registerSpend($user, 'BTC', 20_000, 'fee-1', WalletTransaction::TYPE_FEE);
    $service->rejectSpend('fee-1', 'manual_risk_review');

    $wallet->refresh();
    $failed = WalletTransaction::query()->where('idempotency_key', 'fee-1')->firstOrFail();
    
    // Проверяем, что после отмены комиссии баланс остался прежним и она не списалась
    expect($wallet->balance_atomic)->toBe(120_000);
    expect($wallet->locked_atomic)->toBe(0);
    expect($failed->status)->toBe(WalletTransaction::STATUS_FAILED);
    expect($failed->risk_note)->toBe('manual_risk_review');
});
