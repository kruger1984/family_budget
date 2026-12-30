<?php

declare(strict_types=1);

namespace App\Filament\Resources\Families\RelationManagers;

use App\Filament\Resources\Accounts\Schemas\AccountForm;
use App\Models\Family;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class AccountsRelationManager extends RelationManager
{
    protected static string $relationship = 'accounts';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes([SoftDeletingScope::class]))
            ->columns([
                TextColumn::make('name')->label('Account name'),
                TextColumn::make('type')->label('Type')->badge(),
                TextColumn::make('balance')->label('Balance')->money('UAH'),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->hidden(function (): bool {
                        /** @var Family $owner */
                        $owner = $this->getOwnerRecord();

                        return $owner->trashed();
                    })
                    ->mutateDataUsing(function (array $data): array {

                        /** @var Family $owner */
                        $owner = $this->getOwnerRecord();

                        $data['family_id'] = $owner->id;

                        $data['user_id'] = null;

                        return $data;
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return AccountForm::configure($schema);
    }
}
