<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class TransactionService
{
    public function create(
        User $user,
        Category $category,
        string $type,
        int $amount,
        string $description,
        string $source = Transaction::SOURCE_MANUAL,
        ?string $rawMessage = null,
        Carbon|string|null $transactionDate = null,
    ): Transaction {
        return DB::transaction(function () use ($user, $category, $type, $amount, $description, $source, $rawMessage, $transactionDate) {
            $wallet = $user->wallet ?: Wallet::create([
                'user_id' => $user->id,
                'balance_cents' => 0,
                'status' => Wallet::STATUS_ACTIVE,
            ]);

            $transaction = Transaction::create([
                'wallet_id' => $wallet->id,
                'category_id' => $category->id,
                'type' => $type,
                'amount' => $amount,
                'description' => $description,
                'source' => $source,
                'raw_message' => $rawMessage,
                'status' => Transaction::STATUS_COMPLETED,
                'transaction_date' => $transactionDate ? Carbon::parse($transactionDate) : now(),
            ]);

            $wallet->applyDelta($this->effect($type, $amount));
            if ($type === Transaction::TYPE_EXPENSE) {
                app(BudgetNotificationService::class)->checkForUser($user);
            }

            DashboardService::forgetCache($user->id);

            return $transaction->load('category');
        });
    }

    public function update(
        Transaction $transaction,
        ?Category $category,
        ?string $type,
        ?int $amount,
        ?string $description,
        ?string $transactionDate,
    ): Transaction {
        return DB::transaction(function () use ($transaction, $category, $type, $amount, $description, $transactionDate) {
            $wallet = $transaction->wallet;

            $oldAmount = (int) $transaction->amount;
            $oldType = $transaction->type;

            $newType = $type ?? $oldType;
            $newAmount = $amount ?? $oldAmount;

            $wallet->applyDelta($this->effect($newType, $newAmount) - $this->effect($oldType, $oldAmount));

            $transaction->category_id = $category?->id ?? $transaction->category_id;
            $transaction->type = $newType;
            $transaction->amount = $newAmount;

            if ($description !== null) {
                $transaction->description = $description;
            }

            if ($transactionDate !== null) {
                $transaction->transaction_date = $transactionDate;
            }

            $transaction->save();

            if ($newType === Transaction::TYPE_EXPENSE || $category !== null) {
                app(BudgetNotificationService::class)->checkForUser($wallet->user);
            }

            DashboardService::forgetCache($wallet->user_id);

            return $transaction->load('category');
        });
    }

    /** Delete a transaction, undo its effect, and return the new balance. */
    public function delete(Transaction $transaction): int
    {
        return DB::transaction(function () use ($transaction) {
            $wallet = $transaction->wallet;
            $wallet->applyDelta(-$this->effect($transaction->type, (int) $transaction->amount));
            $transaction->delete();

            DashboardService::forgetCache($wallet->user_id);

            return (int) $wallet->balance_cents;
        });
    }

    private function effect(string $type, int $amount): int
    {
        return $type === Transaction::TYPE_INCOME ? $amount : -$amount;
    }
}
