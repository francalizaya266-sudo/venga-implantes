<?php

namespace App\Filament\Actions;

use App\Services\Clinical\ClinicalFileService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * "Enlace de tomografía": el centro de imágenes guarda la tomografía y da un enlace para verla. Se pega aquí y queda en
 * la historia, a un toque, sin ocupar espacio: el archivo no se sube.
 */
final class TomographyLinkAction
{
    /**
     * @param  Closure  $patient  Devuelve el paciente (recibe $record, $livewire, etc.).
     * @param  Closure|null  $consultation  Devuelve la atención a la que queda unido.
     */
    public static function make(Closure $patient, ?Closure $consultation = null, string $name = 'tomographyLink'): Action
    {
        return Action::make($name)
            ->label('Enlace de tomografía')
            ->icon(Heroicon::OutlinedLink)
            ->modalHeading('Enlace de la tomografía')
            ->modalDescription('Pega el enlace que dio el centro de imágenes para ver la tomografía. Queda en la historia, a un toque, sin ocupar espacio.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth(Width::ExtraLarge)
            ->schema([
                TextInput::make('link')
                    ->label('Enlace')
                    ->placeholder('https://')
                    ->url()
                    ->rule('url:http,https')
                    ->maxLength(2048)
                    ->required(),
                Grid::make(2)->schema([
                    TextInput::make('title')
                        ->label('Dónde se la tomó (opcional)')
                        ->placeholder('Centro de imágenes')
                        ->maxLength(255),
                    DatePicker::make('taken_at')
                        ->label('Fecha')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->firstDayOfWeek(1)
                        ->closeOnDateSelection()
                        ->default(today())
                        ->maxDate(today())
                        ->required(),
                ]),
            ])
            ->action(function (array $data, Action $action) use ($patient, $consultation): void {
                app(ClinicalFileService::class)->storeLink(
                    $action->evaluate($patient),
                    (string) $data['link'],
                    auth()->user(),
                    $consultation ? $action->evaluate($consultation) : null,
                    $data['title'] ?? null,
                    Carbon::parse($data['taken_at']),
                );

                Notification::make()->success()->title('Enlace de la tomografía guardado')->send();
            });
    }
}
