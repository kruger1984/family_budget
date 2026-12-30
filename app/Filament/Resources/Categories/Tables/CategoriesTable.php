<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\Tables;

use App\Enums\CategoryType;
use App\Filament\Resources\Families\FamilyResource;
use App\Models\Category;
use App\Models\Family;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('parent')->whereNull('parent_id'))
            ->columns([
                TextColumn::make('name')
                    ->label('Name')
                    ->formatStateUsing(fn (string $state, $record): string => $record->parent_id ? '— '.$state : $state)
                    ->sortable()
                    ->searchable(),
                TextColumn::make('type')
                    ->badge(),
                ViewColumn::make('icon_and_color')
                    ->label('Icon')
                    ->view('filament.tables.columns.category-icon'),
                TextColumn::make('family.name')
                    ->label('Owner')
                    ->state(function (Category $record): string {
                        /** @var Family|null $family */
                        $family = $record->family;

                        return $family->name ?? ($record->family_id ? 'Deleted family' : 'System');
                    })
                    ->badge()
                    ->color(fn (string $state): string => $state === 'System' ? 'gray' : 'info')
                    ->icon(fn (string $state): string => $state === 'System' ? 'heroicon-m-cpu-chip' : 'heroicon-m-users')
                    ->url(function (Category $record): ?string {
                        /** @var Family|null $family */
                        $family = $record->family;

                        return $family
                            ? FamilyResource::getUrl('edit', ['record' => $family->getKey()])
                            : null;
                    })
                    ->searchable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make(),
                SelectFilter::make('type')
                    ->options(CategoryType::class),
                SelectFilter::make('families')
                    ->searchable()
                    ->preload()
                    ->relationship('family', 'name'),
            ])
            ->recordActions([
                EditAction::make(),
                RestoreAction::make()
                    ->disabled(fn (Category $record): bool => $record->restoreBlocker() !== null)
                    ->tooltip(fn (Category $record): ?string => $record->restoreBlocker()),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}
