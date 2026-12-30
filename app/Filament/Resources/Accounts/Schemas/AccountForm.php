<?php

declare(strict_types=1);

namespace App\Filament\Resources\Accounts\Schemas;

use App\Enums\AccountType;
use App\Enums\Currency;
use App\Models\Account;
use App\Models\User;
use App\Support\ValueObjects\Money;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class AccountForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                Select::make('family_id')
                    ->relationship(
                        name: 'family',
                        titleAttribute: 'name',
                        // A deleted family stays selected, but cannot be chosen.
                        modifyQueryUsing: fn (Builder $query, ?Account $record): Builder => $query
                            ->withoutGlobalScopes([SoftDeletingScope::class])
                            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhere('id', $record?->family_id))
                    )
                    ->label('Family')
                    ->live()
                    ->hidden(fn ($livewire): bool => $livewire instanceof RelationManager)

                    ->requiredWithout('user_id')
                    ->disabled(fn (Get $get): bool => filled($get('user_id')))
                    ->prohibits('user_id')
                    ->validationMessages([
                        'required_without' => 'Choose family or user',
                        'prohibits' => 'An account cannot belong to both a family and a user at the same time.',
                    ]),

                Select::make('user_id')
                    ->relationship(
                        name: 'user',
                        titleAttribute: 'name',
                        // A deleted user stays selected, but cannot be chosen.
                        modifyQueryUsing: fn (Builder $query, ?Account $record): Builder => $query
                            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhere('id', $record?->user_id))
                    )
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => $record->adminLabel())
                    ->label('User')
                    ->live()
                    ->hidden(fn ($livewire): bool => $livewire instanceof RelationManager)
                    ->requiredWithout('family_id')
                    ->disabled(fn (Get $get): bool => filled($get('family_id')))
                    ->prohibits('family_id')
                    ->validationMessages([
                        'required_without' => 'Choose family or user',
                        'prohibits' => 'Choose one thing.',
                    ]),
                Select::make('type')
                    ->options(AccountType::class)
                    ->default('cash')
                    ->required(),
                Select::make('currency')
                    ->options(Currency::class)
                    ->default('UAH')
                    ->disabled(fn (string $operation): bool => $operation === 'edit')
                    ->dehydrated()
                    ->required(),

                Hidden::make('loaded_balance')
                    ->formatStateUsing(fn (?Account $record): int|float|null => $record?->balance->value())
                    ->dehydrated(false),

                TextInput::make('balance')
                    ->required()
                    ->formatStateUsing(function ($state) {
                        if ($state instanceof Money) {
                            return $state->raw() / 100;
                        }

                        return $state;
                    })
                    ->dehydrateStateUsing(function (string|int|float $state, Get $get): Money {
                        $currencyValue = $get('currency');

                        $currency = $currencyValue instanceof Currency
                            ? $currencyValue
                            : Currency::tryFrom($currencyValue) ?? Currency::UAH;

                        $amountInCents = (int) round((float) $state * 100);

                        return new Money($amountInCents, $currency);
                    })
                    // Save the balance only if it was edited, or transactions made meanwhile would be lost.
                    ->dehydrated(fn (Get $get, string $operation): bool => $operation !== 'edit'
                        || (float) $get('balance') !== (float) $get('loaded_balance'))
                    ->default(0),
            ]);
    }
}
