<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Schemas;

use App\Enums\CategoryType;
use App\Filament\Resources\Categories\CategoryIcons;
use App\Models\Category;
use Closure;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),

                Select::make('type')
                    ->options(CategoryType::class)
                    ->default(CategoryType::Expense)
                    ->required()
                    ->disabled(fn (?Category $record): bool => $record?->parent_id !== null)
                    ->rule(fn (?Category $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $type = $value instanceof CategoryType ? $value : CategoryType::tryFrom((string) $value);

                        if ($record && $type && $record->type !== $type && $record->hasTransactionsConflictingWith($type)) {
                            $fail('The category type cannot be changed while it has transactions of another type.');
                        }
                    }),

                Select::make('icon')
                    ->label('Icon')
                    ->allowHtml()
                    ->searchable()
                    ->options(CategoryIcons::options())
                    ->required(),

                ColorPicker::make('color'),

                Select::make('family_id')
                    ->relationship('family', 'name')
                    ->disabled(fn (string $operation, $record): bool => $operation === 'edit' && $record && $record->parent_id === null)
                    ->live(),

                Select::make('parent_id')
                    ->label('Parent Category')
                    ->relationship(
                        name: 'parent',
                        titleAttribute: 'name',
                        modifyQueryUsing: function (Builder $query, ?Category $record, Get $get): Builder {
                            $query->whereNull('parent_id');

                            if ($record instanceof Category) {
                                $query->where('id', '!=', $record->id)->where('type', $record->type->value);
                            }

                            if ($familyId = $get('family_id')) {
                                $query->where('family_id', $familyId);
                            }

                            return $query;
                        }
                    )
                    ->searchable()
                    ->hidden(function (string $operation, $livewire, $record): bool {
                        if ($livewire instanceof RelationManager) {
                            return true;
                        }

                        if ($operation === 'create') {
                            return true;
                        }

                        return $record && $record->parent_id === null;
                    })
                    ->preload(),

            ]);
    }
}
