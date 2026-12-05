<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Resources\Accounts\AccountActions;
use App\Filament\Resources\Accounts\AccountResource;
use App\Models\Account;
use App\Support\Phone;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAccount extends ViewRecord
{
    protected static string $resource = AccountResource::class;

    /** "912 345 670": el celular es lo que se busca y lo que se reconoce. */
    public function getTitle(): string
    {
        /** @var Account $account */
        $account = $this->getRecord();

        return Phone::display($account->phone);
    }

    /** "Celulares y familias › 912 345 670", como en el menú y sin el "Ver" del final. */
    public function getBreadcrumbs(): array
    {
        return [
            AccountResource::getUrl('index') => 'Celulares y familias',
            $this->getTitle(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            AccountActions::sendAccessLink(),
            AccountActions::unblock(),
            EditAction::make()->color('gray'),
            // Bloquear y cerrar Mi cuenta van en el menú ⋮: se usan poco y el rojo queda para lo urgente.
            ActionGroup::make([AccountActions::forgetDevices(), AccountActions::block()]),
        ];
    }
}
