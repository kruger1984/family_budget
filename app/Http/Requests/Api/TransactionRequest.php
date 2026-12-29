<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\Transaction;
use App\Rules\AccountCurrencyRule;
use App\Rules\ParentCategoryRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TransactionRequest extends FormRequest
{
    /**
     * The largest value the integer amount columns can store.
     */
    private const int MAX_AMOUNT = 2147483647;

    /**
     * ISO 8601 with a required offset, with or without milliseconds.
     */
    private const string DATE_TIME_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp';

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
            'occurred_at' => [
                'bail',
                'sometimes',
                'required',
                'date_format:'.self::DATE_TIME_FORMATS,
                'after_or_equal:1970-01-01T00:00:00Z',
                // The balance changes immediately, so only a day of tolerance for "end of today" is allowed.
                'before_or_equal:'.now()->addDay()->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [$this->ensureCategoryMatchesType(...)];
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
        } else {
            $this->merge(['category_id' => null]);
        }
    }

    /**
     * Check the resulting transaction, because an update may change the type and omit the category.
     */
    private function ensureCategoryMatchesType(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['type', 'category_id'])) {
            return;
        }

        $transaction = $this->route('transaction');

        // The controller answers 403 for inaccessible transactions, so do not reveal their category here.
        if ($transaction instanceof Transaction && ! $this->user()?->can('update', $transaction)) {
            return;
        }

        $currentCategoryId = $transaction instanceof Transaction ? $transaction->category_id : null;
        $category = Category::query()->find($this->has('category_id') ? $this->input('category_id') : $currentCategoryId);

        if ($category && $category->type->value !== $this->input('type')) {
            $validator->errors()->add('category_id', 'The category type must match the transaction type.');
        }
    }
}
