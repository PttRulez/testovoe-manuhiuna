## Как проверить работу локально:
```bash
cd testovoe-manuhina
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate:fresh
php artisan test --compact --filter=CryptoBalanceServiceTest
```

## Описание
Реализован простой модуль учета крипто-баланса пользователя для:
- зачисления средств;
- списания средств (выводы, платежи, комиссии);
- учета асинхронности и базовых рисков.

Решение сделано в формате сервисного слоя (без HTTP-контроллеров), чтобы бизнес-логику можно было использовать из `Jobs`, `Controllers`, `Listeners`, `Commands`.

## Что реализовано

### 1) Структура данных
- `database/migrations/2026_02_22_062113_create_wallets_table.php`
  - таблица `wallets`:
    - `user_id`
    - `currency`
    - `balance_atomic` (общий баланс в минимальных единицах)
    - `locked_atomic` (зарезервированные средства)
- `database/migrations/2026_02_22_062114_create_wallet_transactions_table.php`
  - таблица `wallet_transactions` (ledger операций):
    - `wallet_id`
    - `idempotency_key` (уникальный ключ идемпотентности)
    - `type` (`deposit`, `withdrawal`, `payment`, `fee`)
    - `status` (`pending`, `confirmed`, `failed`)
    - `amount_atomic`
    - `risk_score`, `risk_note`
    - `meta`, `confirmed_at`

### 2) Модели
- `app/Models/Wallet.php`
- `app/Models/WalletTransaction.php`
- `app/Models/User.php` (добавлена связь `wallets()`)

### 3) Основная бизнес-логика
- `app/Services/CryptoBalanceService.php`

Методы сервиса:
- `registerDeposit(...)` — регистрация входящего депозита (создает `pending` запись).
- `confirmDeposit(...)` — подтверждение депозита (увеличивает баланс, переводит в `confirmed`).
- `registerSpend(...)` — регистрация расходной операции (резервирует средства в `locked_atomic`, создает `pending`).
- `confirmSpend(...)` — подтверждение расхода (уменьшает баланс, снимает резерв).
- `rejectSpend(...)` — отклонение расхода (снимает резерв, переводит в `failed`).

