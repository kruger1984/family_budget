<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class SocialAuthAction
{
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
            $user = User::withTrashed()->updateOrCreate(['email' => $socialUser->getEmail()], $data);

            // A deleted user who signs in again gets their data back.
            if ($user->trashed()) {
                $user->restore();
            }

            return $user;
        });
    }
}
