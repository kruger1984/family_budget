<?php

declare(strict_types=1);

namespace App\Filament\Resources\Accounts\RelationManagers;

use App\Enums\Currency;
use App\Enums\TransactionType;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Transactions\Schemas\TransactionForm;
use App\Models\Account;
use App\Models\Transaction;
use App\Support\ValueObjects\Money;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('type')
                    ->badge()
                    ->searchable(),
                TextColumn::make('amount')
                    ->formatStateUsing(fn ($state) => $state instanceof Money ? number_format($state->raw() / 100, 2) : $state)
                    ->sortable(),
                TextColumn::make('category.name')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->formatStateUsing(fn (string $state, Transaction $record): string => $record->user?->adminLabel() ?? $state)
                    ->placeholder('Deleted user')
                    ->searchable(),
                TextColumn::make('occurred_at')
                    ->label('Date')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                CreateAction::make('expense')
                    ->hidden(fn (): bool => $this->isOwnerAccountDeleted())
                    ->label('Expense')
                    ->icon('heroicon-o-minus-circle')
                    ->color('danger')
                    ->slideOver()
                    ->after(fn () => $this->dispatch(EditAccount::BALANCE_CHANGED_EVENT))
                    ->fillForm(fn (): array => $this->getOwnerAccountDefaults())
                    ->mutateDataUsing(fn (array $data): array => $this->mutateTransactionData($data, TransactionType::Expense))
                    ->schema(TransactionForm::getSingleTransactionSchema(TransactionType::Expense)),

                CreateAction::make('income')
                    ->hidden(fn (): bool => $this->isOwnerAccountDeleted())
                    ->label('Income')
                    ->icon('heroicon-o-plus-circle')
                    ->color('success')
                    ->slideOver()
                    ->after(fn () => $this->dispatch(EditAccount::BALANCE_CHANGED_EVENT))
                    ->fillForm(fn (): array => $this->getOwnerAccountDefaults())
                    ->mutateDataUsing(fn (array $data): array => $this->mutateTransactionData($data, TransactionType::Income))
                    ->schema(TransactionForm::getSingleTransactionSchema(TransactionType::Income)),

                CreateAction::make('transfer')
                    ->hidden(fn (): bool => $this->isOwnerAccountDeleted())
                    ->label('Transfer')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('info')
                    ->modalWidth('2xl')
                    ->after(fn () => $this->dispatch(EditAccount::BALANCE_CHANGED_EVENT))
                    ->fillForm(fn (): array => $this->getOwnerAccountDefaults())
                    ->mutateDataUsing(fn (array $data): array => $this->mutateTransactionData($data, TransactionType::Transfer))
                    ->steps(TransactionForm::getTransferWizardSteps()),
            ])
            ->recordActions([
                EditAction::make()
                    ->after(fn () => $this->dispatch(EditAccount::BALANCE_CHANGED_EVENT)),
                DeleteAction::make()
                    ->after(fn () => $this->dispatch(EditAccount::BALANCE_CHANGED_EVENT)),
            ]);
    }

    public function form(Schema $schema): Schema
    {
        return TransactionForm::configure($schema);
    }

    private function isOwnerAccountDeleted(): bool
    {
        /** @var Account $account */
        $account = $this->getOwnerRecord();

        return $account->trashed();
    }

    /**
     * @return array{account_id: int, currency: string}
     */
    private function getOwnerAccountDefaults(): array
    {
        /** @var Account $account */
        $account = $this->getOwnerRecord();

        /** @var Currency|string $currency */
        $currency = $account->currency;

        return [
            'account_id' => $account->id,
            'currency' => $currency instanceof Currency ? $currency->value : (string) $currency,
            'occurred_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mutateTransactionData(array $data, TransactionType $type): array
    {
        /** @var Account $account */
        $account = $this->getOwnerRecord();

        $data['type'] = $type;
        $data['account_id'] = $account->id;

        /** @var Currency|string $currency */
        $currency = $account->currency;
        $data['currency'] = $currency instanceof Currency ? $currency->value : (string) $currency;

        return $data;
    }
}
