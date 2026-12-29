<?php

declare(strict_types=1);

namespace App\QueryFilters;

use Illuminate\Database\Eloquent\Builder;

class Sort extends Filter
{
    protected function applyFilter(Builder $builder): Builder
    {
        $field = request('sort.field') ?? 'occurred_at';
        $order = request('sort.order') ?? 'desc';

        // The id keeps pagination stable when the sorted values are equal.
        return $builder->orderBy($field, $order)->orderBy('id', $order);
    }

    protected function shouldApply(): bool
    {
        return true;
    }
}
