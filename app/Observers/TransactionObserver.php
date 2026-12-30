<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Transaction;

class TransactionObserver
{
    public function created(Transaction $transaction): void
    {
        $this->apply($transaction);
    }

    public function deleted(Transaction $transaction): void
    {
        $this->rollback($transaction);
    }

    public function updated(Transaction $transaction): void
    {
        $originalTransaction = (new Transaction)->setRawAttributes($transaction->getRawOriginal());

        $this->rollback($originalTransaction);
        $this->apply($transaction);
    }

    private function apply(Transaction $transaction): void
    {
        $this->changeBalances($transaction, 1);
    }

    private function rollback(Transaction $transaction): void
    {
        $this->changeBalances($transaction, -1);
    }

    /**
     * @param  1|-1  $direction  1 applies the transaction, -1 reverts it
     */
    private function changeBalances(Transaction $transaction, int $direction): void
    {
        $amount = $transaction->amount->raw() * $direction;

        $this->updateBalance(
            $transaction->account_id,
            $transaction->type === TransactionType::Income ? $amount : -$amount
        );

        if ($transaction->type === TransactionType::Transfer) {
            $this->updateBalance(
                $transaction->target_account_id,
                ($transaction->target_amount?->raw() ?? 0) * $direction
            );
        }

        // Loaded accounts may hold an outdated balance or belong to the previous foreign key.
        $transaction->unsetRelation('account')->unsetRelation('targetAccount');
    }

    private function updateBalance(?int $accountId, int $cents): void
    {
        if ($accountId === null) {
            return;
        }

        // A deleted account can be restored, so its balance must stay correct.
        Account::withTrashed()->whereKey($accountId)->increment('balance', $cents);
    }
}
