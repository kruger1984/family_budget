<?php

declare(strict_types=1);

namespace App\QueryFilters;

use Illuminate\Database\Eloquent\Builder;

class Account extends Filter
{
    protected function applyFilter(Builder $builder): Builder
    {
        return $builder->where('account_id', request('account'));
    }

    protected function filterName(): string
    {
        return 'account';
    }
}
