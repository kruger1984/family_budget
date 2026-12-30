<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Enums\CategoryType;
use App\Rules\ValidParentRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CategoryRequest extends FormRequest
{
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
}
