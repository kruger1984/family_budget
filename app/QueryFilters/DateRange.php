<?php

declare(strict_types=1);

namespace App\QueryFilters;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;

class DateRange extends Filter
{
    protected function applyFilter(Builder $builder): Builder
    {
        return $builder
            ->when(request('from'), fn (Builder $query, string $from) => $query->where('occurred_at', '>=', Date::parse($from)->utc()))
            ->when(request('to'), fn (Builder $query, string $to) => $query->where('occurred_at', '<=', $this->parseUpperBound($to)));
    }

    protected function shouldApply(): bool
    {
        return request()->hasAny(['from', 'to']);
    }

    /**
     * A date without time includes the whole day.
     */
    private function parseUpperBound(string $to): CarbonInterface
    {
        $date = Date::parse($to)->utc();

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1 ? $date->endOfDay() : $date;
    }
}
