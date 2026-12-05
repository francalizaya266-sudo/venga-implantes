<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

/**
 * "Página web": todo lo que se cambia de la página del consultorio, en un solo lugar. "Ver la página", que iba como
 * una opción más del menú, es el botón de arriba.
 */
class WebHub extends SectionHub
{
    protected static ?string $title = 'Página web';

    protected static ?string $slug = 'web';

    protected static ?int $navigationSort = 8;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected ?string $subheading = 'Lo que los pacientes ven en la página del consultorio.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewSite')
                ->label('Ver la página')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->color('gray')
                ->url(fn (): string => route('site.home'), shouldOpenInNewTab: true),
        ];
    }
}
