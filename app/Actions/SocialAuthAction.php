<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class SocialAuthAction
{
    /**
     * Retries for deadlocks between simultaneous logins and deletions of the same user.
     */
    private const int DEADLOCK_ATTEMPTS = 3;

    public function execute(SocialiteUser $socialUser, string $provider): User
    {
        $data = [
            'name' => $socialUser->getName(),
            'avatar' => $socialUser->getAvatar(),
        ];

        if ($provider === 'google') {
            $data['google_id'] = $socialUser->getId();
        } elseif ($provider === 'apple') {
            $data['apple_id'] = $socialUser->getId();
        }

        // Apple sends the name only on the first login, so missing values must not overwrite the saved ones.
        $data = array_filter($data, fn (?string $value): bool => $value !== null);

        return DB::transaction(function () use ($socialUser, $data): User {
            /** @var User $user */
            $user = User::withTrashed()->lockForUpdate()->updateOrCreate(['email' => $socialUser->getEmail()], $data);

            // A deleted user who signs in again gets their data back, but only an admin can return the admin rights.
            if ($user->trashed()) {
                $user->is_admin = false;
                $user->restore();
            }

            return $user;
        }, self::DEADLOCK_ATTEMPTS);
    }
}
