<?php

namespace App\Filament\Resources\Faqs\Pages;

use App\Filament\Concerns\HasSectionTrail;
use App\Filament\Resources\Faqs\FaqResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageFaqs extends ManageRecords
{
    use HasSectionTrail;

    protected static string $resource = FaqResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nueva pregunta'),
        ];
    }
}
