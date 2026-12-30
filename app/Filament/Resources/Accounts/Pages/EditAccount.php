<?php

declare(strict_types=1);

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Resources\Accounts\AccountResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\On;

class EditAccount extends EditRecord
{
    public const string BALANCE_CHANGED_EVENT = 'account-balance-changed';

    protected static string $resource = AccountResource::class;

    /**
     * Keep the form from saving an outdated balance after a transaction changes it.
     */
    #[On(self::BALANCE_CHANGED_EVENT)]
    public function refreshBalance(): void
    {
        $this->getRecord()->refresh();
        $this->refreshFormData(['balance']);
        $this->data['loaded_balance'] = $this->data['balance'];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
