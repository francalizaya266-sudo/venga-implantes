<?php

namespace App\Filament\Actions;

use App\Enums\Sex;
use App\Models\MedicalBackground;
use App\Models\Patient;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * Registrar o corregir los antecedentes médicos (alergias, enfermedades, medicamentos, embarazo) en una
 * ventana, sin salir de donde se está: la historia clínica o la atención en curso.
 */
final class EditMedicalBackgroundAction
{
    /** Las tres respuestas de "¿Fuma?" en la ventana. Se guardan como sí, no o vacío (no se preguntó). */
    private const SMOKES = 'yes';

    private const DOES_NOT_SMOKE = 'no';

    private const NOT_ASKED = 'unknown';

    /** @param  Closure  $patient  Devuelve el paciente (recibe el registro de la pantalla como $record). */
    public static function make(Closure $patient, string $name = 'editBackground'): Action
    {
        $resolve = fn (Action $action): Patient => $action->evaluate($patient);

        return Action::make($name)
            ->label(fn (Action $action) => $resolve($action)->medicalBackground ? 'Editar' : 'Registrar antecedentes')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize(fn (Action $action) => auth()->user()->can('updateClinical', $resolve($action)))
            ->modalHeading('Antecedentes médicos')
            ->modalDescription('Pregunta por alergias, enfermedades y medicamentos. Si no tiene, toca "No tiene" para dejarlo registrado.')
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(function (Action $action) use ($resolve): array {
                $saved = $resolve($action)->medicalBackground?->only([
                    'conditions', 'allergies', 'medications', 'surgeries', 'is_pregnant', 'pregnancy_weeks', 'is_breastfeeding', 'smoker', 'notes',
                ]) ?? [];

                return [...$saved, 'smoker' => self::smokingAnswer($saved['smoker'] ?? null)];
            })
            ->schema(fn (Action $action) => [
                Textarea::make('allergies')
                    ->label('Alergias')
                    ->placeholder('Ej.: penicilina, látex.')
                    ->hintAction(self::noneAction('noAllergies', 'allergies'))
                    ->rows(2),
                CheckboxList::make('conditions')
                    ->label('Enfermedades')
                    ->options(MedicalBackground::CONDITIONS)
                    ->columns(2),
                Textarea::make('medications')
                    ->label('Medicamentos que toma')
                    ->placeholder('Ej.: anticoagulantes, insulina')
                    ->hintAction(self::noneAction('noMedications', 'medications'))
                    ->rows(2),
                Textarea::make('surgeries')
                    ->label('Operaciones o internamientos')
                    ->rows(2),
                // Tres respuestas y no un interruptor: apagado quedaba guardado "No" aunque nadie lo hubiera preguntado, y
                // de ese dato sale el aviso de riesgo antes de una cirugía o un implante.
                ToggleButtons::make('smoker')
                    ->label('¿Fuma?')
                    ->options([self::SMOKES => 'Sí', self::DOES_NOT_SMOKE => 'No', self::NOT_ASKED => 'No se preguntó'])
                    ->inline()
                    ->dehydrateStateUsing(fn (?string $state): ?bool => match ($state) {
                        self::SMOKES => true,
                        self::DOES_NOT_SMOKE => false,
                        default => null,
                    }),
                Grid::make(3)
                    ->schema([
                        Toggle::make('is_pregnant')
                            ->label('Embarazada')
                            ->live()
                            ->visible($resolve($action)->sex !== Sex::Male),
                        TextInput::make('pregnancy_weeks')
                            ->label('Semanas')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(42)
                            ->visible(fn (Get $get) => (bool) $get('is_pregnant')),
                        Toggle::make('is_breastfeeding')
                            ->label('Dando de lactar')
                            ->visible($resolve($action)->sex !== Sex::Male),
                    ]),
                Textarea::make('notes')
                    ->label('Otras notas')
                    ->rows(2),
            ])
            ->action(function (array $data, Action $action) use ($resolve) {
                $patient = $resolve($action);

                $patient->medicalBackground()->updateOrCreate([], [
                    ...$data,
                    'pregnancy_weeks' => ($data['is_pregnant'] ?? false) ? ($data['pregnancy_weeks'] ?? null) : null,
                    'updated_by_user_id' => auth()->id(),
                    // Guardados por el equipo, ya están confirmados aunque los haya llenado el paciente.
                    'filled_by_patient_at' => null,
                ]);
                $patient->unsetRelation('medicalBackground');

                Notification::make()->success()->title('Antecedentes guardados')->send();
            });
    }

    /**
     * "Sin antecedentes relevantes", de un toque: se le preguntó y no tiene alergias, enfermedades ni toma
     * medicamentos. Queda con la fecha y quién lo registró, igual que si se hubiera llenado la ventana.
     *
     * @param  Closure  $patient  Devuelve el paciente (recibe el registro de la pantalla como $record).
     */
    public static function nothingRelevant(Closure $patient, string $name = 'nothingRelevant'): Action
    {
        $resolve = fn (Action $action): Patient => $action->evaluate($patient);

        return Action::make($name)
            ->label('Sin antecedentes relevantes')
            ->icon(Heroicon::OutlinedCheck)
            ->color('gray')
            ->tooltip('No tiene alergias ni enfermedades y no toma medicamentos')
            ->authorize(fn (Action $action) => auth()->user()->can('updateClinical', $resolve($action)))
            ->visible(fn (Action $action) => $resolve($action)->medicalBackground === null)
            ->action(function (Action $action) use ($resolve) {
                $patient = $resolve($action);

                // Si otro ya los registró mientras tanto, no se pisan.
                $patient->medicalBackground()->firstOrCreate([], [
                    'conditions' => [],
                    'allergies' => 'Ninguna',
                    'medications' => 'Ninguna',
                    'notes' => 'Sin antecedentes relevantes',
                    'updated_by_user_id' => auth()->id(),
                ]);
                $patient->unsetRelation('medicalBackground');

                Notification::make()->success()->title('Antecedentes guardados: sin nada relevante')->send();
            });
    }

    /** Lo guardado en "Fuma" (sí, no o vacío), como el botón que le toca en la ventana. */
    private static function smokingAnswer(?bool $smoker): string
    {
        return match ($smoker) {
            true => self::SMOKES,
            false => self::DOES_NOT_SMOKE,
            null => self::NOT_ASKED,
        };
    }

    /** "No tiene", de un toque: deja escrito "Ninguna" para que se sepa que se preguntó. */
    private static function noneAction(string $name, string $field): Action
    {
        return Action::make($name)
            ->label('No tiene')
            ->icon(Heroicon::OutlinedCheck)
            ->action(fn (Set $set) => $set($field, 'Ninguna'));
    }
}
