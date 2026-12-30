<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Transaction;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AccountCurrencyRule implements ValidationRule
{
    public function __construct(private readonly mixed $accountId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($this->accountId) || ! is_string($value)) {
            return;
        }

        $account = Account::withTrashed()->whereKey((int) $this->accountId)->first();

        // The controller answers 403 for inaccessible accounts, so do not reveal their currency here.
        if (! $account || ! request()->user()?->can('create', [Transaction::class, $account])) {
            return;
        }

        if ($account->currency !== Currency::tryFrom($value)) {
            $fail('The :attribute must match the currency of the account.');
        }
    }
}
