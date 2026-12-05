<?php

namespace App\Filament\Resources\Doctors\Tables;

use App\Enums\WebPresence;
use App\Filament\Resources\Doctors\Schemas\DoctorForm;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class DoctorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'schedules'])->withCount('treatments'))
            ->columns([
                // El color de sus citas en la agenda: el punto a la vista y, para el lector de pantalla, su nombre
                // ("Violeta"), no el código "#8b5cf6".
                TextColumn::make('agenda_color')
                    ->label('Color')
                    ->formatStateUsing(fn (?string $state) => new HtmlString(
                        '<span class="color-swatch-dot" style="background-color: '.e((string) Str::sanitizeCssColor($state)).'" aria-hidden="true"></span>'
                        .'<span class="fi-sr-only">'.e(DoctorForm::colorName($state)).'</span>'
                    )),
                TextColumn::make('name')
                    ->label('Doctor')
                    ->searchable()
                    // Activo pero sin horario o sin tratamientos: no se le puede dar citas, y se avisa en la lista.
                    ->description(fn (Doctor $record) => $record->is_active && ($record->schedules->isEmpty() || $record->treatments_count === 0)
                        ? new HtmlString(trim(e((string) $record->specialty).' <span class="help-warning">No se le puede agendar. '
                            .DoctorForm::missingInWords(array_values(array_filter([$record->schedules->isEmpty() ? 'su horario' : null, $record->treatments_count === 0 ? 'sus tratamientos' : null]))).'</span>'))
                        : $record->specialty),
                TextColumn::make('user.email')
                    ->label('Usuario')
                    ->placeholder('Sin usuario')
                    ->toggleable(isToggledHiddenByDefault: true),
                // Su semana en una o dos líneas, no un renglón por día con "Mostrar 3 más": la fila mide como las demás.
                TextColumn::make('schedule_summary')
                    ->label('Atiende')
                    ->state(fn (Doctor $record) => self::scheduleInShort($record))
                    ->wrap()
                    ->placeholder('Sin horario'),
                TextColumn::make('treatments_count')
                    ->label('Tratamientos'),
                // En palabras, no con una X roja que parecía un error.
                TextColumn::make('presence')
                    ->label('Dónde aparece')
                    ->state(fn (Doctor $record) => $record->is_active ? $record->webPresence()->shortLabel() : null)
                    ->color(fn (Doctor $record) => $record->webPresence() === WebPresence::Clinic ? 'gray' : null)
                    ->placeholder('—'),
                // Desactivar lo saca de la agenda y de la web: antes se pregunta y se dice cuántas citas le quedan.
                ToggleColumn::make('is_active')
                    ->label('Activo')
                    ->updateStateUsing(function (Doctor $record, mixed $state, HasActions $livewire): void {
                        if (! $state) {
                            $livewire->mountAction('deactivate', ['doctor' => $record->getKey()]);

                            return;
                        }

                        $record->update(['is_active' => true]);

                        Notification::make()->success()->title($record->name.' vuelve a atender')->body('Ya se le pueden dar citas.')->send();
                    }),
            ])
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->filters([
                TrashedFilter::make(),
            ])
            ->defaultPaginationPageOption(25)
            ->recordActions([
                EditAction::make(),
            ]);
    }

    /**
     * Su horario de la semana en pocas palabras: los días seguidos con las mismas horas van juntos, "Lun a Sáb
     * 09:00–13:00, 15:00–19:00", y los que tienen otras horas siguen después de un punto, "· Dom 09:00–12:00".
     */
    public static function scheduleInShort(Doctor $doctor): ?string
    {
        $hoursByWeekday = $doctor->schedules
            ->sortBy('starts_at')
            ->groupBy('weekday')
            ->sortKeys()
            ->map(fn (Collection $ranges) => $ranges
                ->map(fn (DoctorSchedule $range) => substr($range->starts_at, 0, 5).'–'.substr($range->ends_at, 0, 5))
                ->unique()
                ->implode(', '));

        $groups = [];

        foreach ($hoursByWeekday as $weekday => $hours) {
            $last = array_key_last($groups);

            if ($last !== null && $groups[$last]['hours'] === $hours && $groups[$last]['to'] === $weekday - 1) {
                $groups[$last]['to'] = $weekday;
            } else {
                $groups[] = ['from' => $weekday, 'to' => $weekday, 'hours' => $hours];
            }
        }

        $short = fn (int $weekday): string => mb_substr(DoctorForm::WEEKDAYS[$weekday] ?? 'Día', 0, 3);

        return collect($groups)
            ->map(fn (array $group) => match ($group['to'] - $group['from']) {
                0 => $short($group['from']),
                1 => $short($group['from']).' y '.$short($group['to']),
                default => $short($group['from']).' a '.$short($group['to']),
            }.' '.$group['hours'])
            ->implode(' · ') ?: null;
    }
}
