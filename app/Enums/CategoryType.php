<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;

enum CategoryType: string implements HasColor
{
    case Expense = 'expense';
    case Income = 'income';

    public function getColor(): string
    {
        return match ($this) {
            self::Expense => 'danger',
            self::Income => 'success',
        };
    }
}
