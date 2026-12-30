<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TransactionType;
use App\Support\ValueObjects\Money;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property Carbon|null $deleted_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, Prunable;

    use SoftDeletes {
        restore as private restoreModel;
    }

    /**
     * Retries for deadlocks between users who share families and are deleted or restored at the same time.
     */
    private const int DEADLOCK_ATTEMPTS = 3;

    /**
     * How long a deleted user can come back before the data is erased.
     */
    public const int DAYS_UNTIL_ERASED = 30;

    protected $fillable = [
        'name',
        'email',
        'avatar',
        'password',
        'remember_token',
        'email_verified_at',
        'google_id',
        'apple_id',
        'is_admin',
    ];

    public function families(): BelongsToMany
    {
        return $this->belongsToMany(Family::class)
            ->using(FamilyUser::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isAdmin(): bool
    {
        return $this->is_admin;
    }

    /**
     * The name for the admin panel, where deleted users are marked.
     */
    public function adminLabel(): string
    {
        return $this->trashed() ? "{$this->name} (deleted)" : $this->name;
    }

    /**
     * Delete the user, sign them out everywhere and hand their families over to other members.
     */
    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            /** @var User|null $current */
            $current = self::withTrashed()->lockForUpdate()->find($this->id);

            // Families are restored by the deletion date, so deleting again must not change it.
            if ($current?->trashed() && ! $this->isForceDeleting()) {
                $this->setAttribute('deleted_at', $current->deleted_at)->syncOriginalAttribute('deleted_at');

                return true;
            }

            $this->signOutEverywhere();
            $this->handOverFamilies();

            if ($this->isForceDeleting()) {
                $this->convertTransfersOfErasedAccounts();

                return parent::delete();
            }

            $deleted = parent::delete();

            // Nobody is left in these families, so they are deleted and restored together with the user.
            Family::query()->where('owner_id', $this->id)->update(['deleted_at' => $this->deleted_at]);

            return $deleted;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * Restore the user together with the families that were deleted because nobody was left in them.
     */
    public function restore(): bool
    {
        return DB::transaction(function (): bool {
            /** @var User|null $current */
            $current = self::withTrashed()->lockForUpdate()->find($this->id);
            $deletedAt = $current?->deleted_at;

            $this->setAttribute('deleted_at', $deletedAt)->syncOriginalAttribute('deleted_at');

            if ($deletedAt === null) {
                return $current !== null;
            }

            $restored = $this->restoreModel();

            if ($restored) {
                $this->restoreFamilies($deletedAt);
            }

            return $restored;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * @return Builder<User>
     */
    public function prunable(): Builder
    {
        return self::onlyTrashed()->where('deleted_at', '<=', now()->subDays(self::DAYS_UNTIL_ERASED));
    }

    /**
     * Erase the user unless they came back after the list of users to prune was loaded.
     */
    public function prune(): ?bool
    {
        return DB::transaction(fn (): ?bool => $this->prunable()->whereKey($this->id)->lockForUpdate()->exists()
            ? $this->forceDelete()
            : false, self::DEADLOCK_ATTEMPTS);
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    private function signOutEverywhere(): void
    {
        $this->tokens()->delete();
        DB::table('sessions')->where('user_id', $this->id)->delete();
        self::withTrashed()->whereKey($this->id)->update(['remember_token' => null]);
    }

    private function handOverFamilies(): void
    {
        // Erasing the owner erases their families, so by then the deleted ones need a new owner too.
        Family::withTrashed()
            ->unless($this->isForceDeleting(), fn (Builder $query) => $query->whereNull('deleted_at'))
            ->where('owner_id', $this->id)
            ->lockForUpdate()
            ->get()
            ->each(function (Family $family): void {
                $successor = $family->successor();

                if ($successor instanceof User) {
                    $family->transferTo($successor);
                }
            });
    }

    private function restoreFamilies(Carbon $deletedAt): void
    {
        $families = Family::withTrashed()
            ->with(['owner' => fn (Relation $relation) => $relation->lockForUpdate()])
            ->where(fn (Builder $query) => $query
                ->where('owner_id', $this->id)
                ->orWhereIn('id', FamilyUser::query()->select('family_id')->where('user_id', $this->id)))
            ->lockForUpdate()
            ->get();

        foreach ($families as $family) {
            $isOwner = $family->owner_id === $this->id;
            $ownerDeletedAt = $isOwner ? $deletedAt : $family->owner?->deleted_at;
            // A family deleted on its own has another date and stays deleted.
            if ($ownerDeletedAt === null) {
                continue;
            }
            if ($family->trashed() && ! $ownerDeletedAt->equalTo($family->deleted_at)) {
                continue;
            }

            if (! $isOwner) {
                $family->transferTo($this);
            }

            if ($family->trashed()) {
                $family->restore();
            }
        }
    }

    /**
     * Accounts are erased with their transactions, so transfers to other accounts must become an income or an expense.
     */
    private function convertTransfersOfErasedAccounts(): void
    {
        $accountIds = Account::withTrashed()
            ->where('user_id', $this->id)
            ->orWhereIn('family_id', Family::withTrashed()->select('id')->where('owner_id', $this->id))
            ->pluck('id');

        Transaction::query()
            ->where('type', TransactionType::Transfer)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->whereIn('account_id', $accountIds)->whereNotIn('target_account_id', $accountIds))
                ->orWhere(fn (Builder $q) => $q->whereNotIn('account_id', $accountIds)->whereIn('target_account_id', $accountIds)))
            ->with('targetAccount')
            ->lockForUpdate()
            ->eachById(function (Transaction $transaction) use ($accountIds): void {
                $remainingSide = $accountIds->contains($transaction->account_id)
                    ? [
                        'type' => TransactionType::Income,
                        'account_id' => $transaction->target_account_id,
                        'amount' => $transaction->target_amount ?? new Money(0, $transaction->targetAccount->currency),
                    ]
                    : ['type' => TransactionType::Expense];

                $transaction->update([...$remainingSide, 'target_account_id' => null, 'target_amount' => null]);
            });
    }
}
