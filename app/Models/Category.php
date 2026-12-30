<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CategoryType;
use App\Enums\TransactionType;
use App\Exceptions\CategoryChildFamilyException;
use App\Exceptions\CategoryNestingException;
use App\Exceptions\CategoryRestoreException;
use App\Exceptions\CategoryTypeException;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @property CategoryType $type
 * @property Carbon|null $deleted_at
 */
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    use SoftDeletes {
        restore as private restoreModel;
    }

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
        return $this->belongsTo(self::class, 'parent_id')->withTrashed();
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
                    ->orWhereIn('category_id', self::withTrashed()->select('id')->where('parent_id', $this->id));
            })
            ->exists();
    }

    /**
     * Delete the category together with its subcategories.
     */
    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            /** @var Category|null $current */
            $current = self::withTrashed()->lockForUpdate()->find($this->id);

            // Subcategories are restored by the deletion date, so deleting again must not change it.
            if ($current?->trashed() && ! $this->isForceDeleting()) {
                $this->setAttribute('deleted_at', $current->deleted_at)->syncOriginalAttribute('deleted_at');

                return true;
            }

            return parent::delete();
        });
    }

    /**
     * Restore the category together with the subcategories that were deleted with it.
     */
    public function restore(): bool
    {
        return DB::transaction(fn (): bool => $this->restoreModel());
    }

    /**
     * Why the category cannot be restored, or null if it can.
     */
    public function restoreBlocker(): ?string
    {
        if (! $this->trashed()) {
            return null;
        }

        if (! $this->parent_id) {
            $hasDuplicateNames = self::onlyTrashed()
                ->select('name')
                ->where('parent_id', $this->id)
                ->where('deleted_at', $this->deleted_at)
                ->groupBy('name')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            return $hasDuplicateNames ? 'Some of its deleted subcategories have the same name.' : null;
        }

        /** @var Category|null $parent */
        $parent = self::query()->find($this->parent_id);

        if (! $parent) {
            return 'Restore the parent category first.';
        }

        if ($parent->parent_id !== null) {
            return 'The parent category is now a subcategory itself.';
        }

        $nameIsTaken = $parent->children()
            ->where('name', $this->name)
            ->where('family_id', $this->family_id)
            ->whereKeyNot($this->id)
            ->exists();

        return $nameIsTaken ? 'The parent category already has a subcategory with this name.' : null;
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
                $parent = self::withTrashed()->find($category->parent_id);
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
                self::withTrashed()->where('parent_id', $category->id)->update(['type' => $category->type->value]);
            }
        });

        static::deleted(function (Category $category): void {
            if (! $category->isForceDeleting()) {
                $category->children()->update(['deleted_at' => $category->deleted_at]);
            }
        });

        static::restoring(function (Category $category): void {
            $blocker = $category->restoreBlocker();

            throw_if($blocker !== null, CategoryRestoreException::class, $blocker);
        });

        static::restored(function (Category $category): void {
            // Subcategories deleted earlier on their own have another date and stay deleted.
            self::onlyTrashed()
                ->where('parent_id', $category->id)
                ->where('deleted_at', $category->getPrevious()['deleted_at'] ?? null)
                ->restore();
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
