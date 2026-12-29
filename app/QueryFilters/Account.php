<?php

declare(strict_types=1);

namespace App\QueryFilters;

use Illuminate\Database\Eloquent\Builder;

class Account extends Filter
{
    protected function applyFilter(Builder $builder): Builder
    {
        return $builder->where(fn (Builder $query) => $query
            ->where('account_id', request('account'))
            ->orWhere('target_account_id', request('account')));
    }

    protected function shouldApply(): bool
    {
        return request()->filled('account');
    }
}
