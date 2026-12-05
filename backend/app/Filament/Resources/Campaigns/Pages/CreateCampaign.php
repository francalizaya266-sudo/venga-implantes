<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Filament\Concerns\KeepsSaveInView;
use App\Filament\Resources\Campaigns\CampaignResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateCampaign extends CreateRecord
{
    use KeepsSaveInView;

    protected static string $resource = CampaignResource::class;

    protected static ?string $title = 'Nueva campaña';

    protected static ?string $breadcrumb = 'Nueva';

    protected static bool $canCreateAnother = false;

    /** "Guardar", como en todas las ventanas de alta: aquí decía "Crear". */
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Guardar');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
