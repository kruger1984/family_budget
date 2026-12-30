<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categories\RelationManagers;

use App\Filament\Resources\Categories\CategoryIcons;
use App\Models\Category;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class ChildrenRelationManager extends RelationManager
{
    protected static string $relationship = 'children';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with('parent')
                ->withoutGlobalScopes([SoftDeletingScope::class]))
            ->columns([
                TextColumn::make('name')->label('Name'),
                ViewColumn::make('icon_and_color')
                    ->label('Icon')
                    ->view('filament.tables.columns.category-icon'),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->hidden(function (): bool {
                        /** @var Category $owner */
                        $owner = $this->getOwnerRecord();

                        return $owner->trashed();
                    })
                    ->mutateDataUsing(function (array $data): array {
                        /** @var Category $owner */
                        $owner = $this->getOwnerRecord();

                        $data['family_id'] = $owner->family_id;
                        $data['parent_id'] = $owner->id;

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make()
                    ->disabled(fn (Category $record): bool => $record->restoreBlocker() !== null)
                    ->tooltip(fn (Category $record): ?string => $record->restoreBlocker()),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),

                Select::make('icon')
                    ->label('Icon')
                    ->allowHtml()
                    ->searchable()
                    ->options(CategoryIcons::options())
                    ->nullable(),
            ]);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var Category $ownerRecord */
        return $ownerRecord->parent_id === null;
    }
}
