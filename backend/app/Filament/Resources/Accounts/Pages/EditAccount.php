<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Filament\Concerns\KeepsSaveInView;
use App\Filament\Resources\Accounts\AccountResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditAccount extends EditRecord
{
    use KeepsSaveInView;

    protected static string $resource = AccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
