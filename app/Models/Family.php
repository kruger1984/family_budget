<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use Database\Factories\FamilyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property Carbon|null $deleted_at
 * @property-read User|null $owner
 */
class Family extends Model
{
    /** @use HasFactory<FamilyFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = ['name', 'owner_id'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(FamilyUser::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id')->withTrashed();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(FamilyInvitation::class);
    }

    /**
     * The member who should own the family instead of the current owner.
     */
    public function successor(): ?User
    {
        /** @var User|null $successor */
        $successor = $this->members()
            ->whereKeyNot($this->owner_id)
            ->orderByRaw('CASE family_user.role WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END', [Role::Owner->value, Role::Admin->value])
            ->orderBy('family_user.id')
            // Wait for a member who is being deleted right now, so that the family is not handed over to them.
            ->lockForUpdate()
            ->first();

        return $successor;
    }

    /**
     * Make the user the owner, the previous owner stays an ordinary member.
     */
    public function transferTo(User $newOwner): void
    {
        DB::transaction(function () use ($newOwner): void {
            $this->members()->updateExistingPivot($this->owner_id, ['role' => Role::Member]);
            $this->members()->updateExistingPivot($newOwner->id, ['role' => Role::Owner]);
            $this->update(['owner_id' => $newOwner->id]);
            $this->unsetRelation('owner')->unsetRelation('members');
        });
    }

    protected static function booted(): void
    {
        static::restored(function (Family $family): void {
            /** @var User|null $owner */
            $owner = $family->owner()->first();
            $successor = $owner?->trashed() ? $family->successor() : null;

            if ($successor instanceof User) {
                $family->transferTo($successor);
            }
        });
    }
}
