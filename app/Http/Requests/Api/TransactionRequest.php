<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Rules\AccountCurrencyRule;
use App\Rules\ParentCategoryRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransactionRequest extends FormRequest
{
    /**
     * The largest value the integer amount columns can store.
     */
    private const int MAX_AMOUNT = 2147483647;

    public function rules(): array
    {
        $requiredForTransfer = Rule::requiredIf($this->input('type') === TransactionType::Transfer->value);

        return [
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'target_account_id' => [$requiredForTransfer, 'nullable', 'integer', 'exists:accounts,id', 'different:account_id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id', new ParentCategoryRule],
            'type' => ['required', Rule::enum(TransactionType::class)],
            'amount' => ['required', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            'currency' => ['required', Rule::enum(Currency::class), new AccountCurrencyRule($this->input('account_id'))],
            'target_amount' => [$requiredForTransfer, 'nullable', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            'target_currency' => [$requiredForTransfer, 'nullable', Rule::enum(Currency::class), new AccountCurrencyRule($this->input('target_account_id'))],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // The "different" rule compares strictly, so "5" and 5 must become the same id.
        foreach (['account_id', 'target_account_id'] as $field) {
            $accountId = filter_var($this->input($field), FILTER_VALIDATE_INT);

            if ($accountId !== false) {
                $this->merge([$field => $accountId]);
            }
        }

        // Only transfers have a recipient.
        if ($this->input('type') !== TransactionType::Transfer->value) {
            $this->merge([
                'target_account_id' => null,
                'target_amount' => null,
                'target_currency' => null,
            ]);
        }
    }
}
