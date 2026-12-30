<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Enums\CategoryType;
use App\Models\Category;
use App\Rules\ValidParentRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCategoryRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::enum(CategoryType::class)],
            'parent_id' => [
                'nullable',
                Rule::exists('categories', 'id')->withoutTrashed(),
                new ValidParentRule,
            ],
            'icon' => ['nullable', 'string'],
            'color' => ['nullable', 'string', 'regex:/^#([a-f0-9]{6}|[a-f0-9]{3})$/i'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [$this->ensureTypeCanBeChanged(...)];
    }

    private function ensureTypeCanBeChanged(Validator $validator): void
    {
        $category = $this->route('category');

        // The controller answers 403 for inaccessible categories, so do not reveal their transactions here.
        if (! $category instanceof Category || ! $this->user()?->can('update', $category)) {
            return;
        }

        if ($validator->errors()->hasAny(['type', 'parent_id'])) {
            return;
        }

        $parent = Category::query()->find($this->has('parent_id') ? $this->input('parent_id') : $category->parent_id);
        $type = $parent->type ?? $this->enum('type', CategoryType::class) ?? $category->type;

        if ($type !== $category->type && $category->hasTransactionsConflictingWith($type)) {
            $validator->errors()->add(
                $parent ? 'parent_id' : 'type',
                'The category type cannot be changed while it has transactions of another type.'
            );
        }
    }
}
