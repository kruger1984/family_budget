<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CategoryType;
use App\Enums\TransactionType;
use App\Exceptions\CategoryChildFamilyException;
use App\Exceptions\CategoryNestingException;
use App\Exceptions\CategoryTypeException;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * @property CategoryType $type
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'type',
        'icon',
        'color',
        'parent_id',
        'family_id',
    ];

    protected $attributes = [
        'type' => CategoryType::Expense->value,
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * Whether the category or its children have transactions that do not fit the given type.
     */
    public function hasTransactionsConflictingWith(CategoryType $type): bool
    {
        return Transaction::query()
            ->whereNotIn('type', [TransactionType::Transfer->value, $type->value])
            ->where(function (Builder $query): void {
                $query->where('category_id', $this->id)
                    ->orWhereIn('category_id', self::query()->select('id')->where('parent_id', $this->id));
            })
            ->exists();
    }

    protected function casts(): array
    {
        return [
            'type' => CategoryType::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Category $category): void {
            if ($category->parent_id) {
                throw_if(
                    $category->id && $category->parent_id === $category->id,
                    InvalidArgumentException::class,
                    'A category cannot be its own parent.'
                );

                /** @var Category|null $parent */
                $parent = self::query()->find($category->parent_id);
                throw_if(
                    $parent && $parent->parent_id !== null,
                    CategoryNestingException::class,
                    'The selected parent is already a subcategory.'
                );
                throw_if(
                    $category->exists && $category->children()->exists(),
                    CategoryNestingException::class,
                    'This category has subcategories and cannot become a subcategory itself.'
                );
                throw_if(
                    $parent->family_id !== $category->family_id,
                    CategoryChildFamilyException::class
                );

                $category->type = $parent->type;
            }

            throw_if(
                $category->exists && $category->isDirty('type') && $category->hasTransactionsConflictingWith($category->type),
                CategoryTypeException::class
            );
        });

        static::saved(function (Category $category): void {
            if ($category->wasChanged('type')) {
                $category->children()->update(['type' => $category->type->value]);
            }
        });
    }

    protected function scopeDefault(Builder $query): Builder
    {
        return $query->whereNull('family_id');
    }

    protected function scopeForFamily(Builder $query, int $familyId): Builder
    {
        return $query->where('family_id', $familyId);
    }
}
