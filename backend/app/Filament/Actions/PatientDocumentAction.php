<?php

namespace App\Filament\Actions;

use App\Enums\PatientDocumentType;
use App\Models\Consultation;
use App\Models\ConsultationDiagnosis;
use App\Models\PatientDocument;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Documentos para el paciente desde la atención: constancia de atención, orden de radiografía o tomografía,
 * derivación y descanso médico. Salen llenos con los datos del paciente y del doctor (con su COP), quedan en su
 * historia y se imprimen o se guardan en PDF para mandarlos por WhatsApp.
 */
final class PatientDocumentAction
{
    /** Los exámenes que se piden al centro de imágenes. */
    public const EXAMS = ['Tomografía (cone beam)', 'Radiografía panorámica', 'Radiografía periapical', 'Radiografía cefalométrica', 'Radiografía oclusal', 'Radiografía de aleta de mordida'];

    /** A quién se deriva. */
    public const SPECIALTIES = ['Periodoncia', 'Endodoncia', 'Ortodoncia', 'Cirugía bucal y maxilofacial', 'Odontopediatría', 'Rehabilitación oral', 'Medicina general', 'Otra especialidad'];

    /**
     * @param  Closure(): Consultation  $consultation
     */
    public static function make(Closure $consultation): Action
    {
        return Action::make('patientDocument')
            ->label('Documento')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('gray')
            ->visible(fn () => auth()->user()->can('viewClinical', $consultation()->patient))
            ->modalHeading(fn () => 'Documento para '.data_get($consultation(), 'patient.full_name'))
            ->modalDescription('Sale lleno con sus datos y los del doctor, y queda en su historia. Se imprime o se guarda en PDF para mandarlo por WhatsApp.')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Preparar el documento')
            ->fillForm(fn () => self::defaults($consultation()))
            ->schema([
                ToggleButtons::make('type')
                    ->label('¿Qué documento?')
                    ->options(PatientDocumentType::class)
                    ->required()
                    ->live()
                    ->columnSpanFull(),
                Grid::make(2)
                    ->visible(fn (Get $get) => self::is($get, PatientDocumentType::Attendance))
                    ->schema([
                        TimePicker::make('attendance.from')->label('Llegó a las')->seconds(false)->required(),
                        TimePicker::make('attendance.to')->label('Salió a las')->seconds(false)->required(),
                        TextInput::make('attendance.for')->label('Para presentar en (opcional)')->placeholder('Su centro de trabajo')->maxLength(120)->columnSpanFull(),
                    ]),
                Grid::make(2)
                    ->visible(fn (Get $get) => self::is($get, PatientDocumentType::Imaging))
                    ->schema([
                        Select::make('imaging.exam')->label('Examen')->options(array_combine(self::EXAMS, self::EXAMS))->required(),
                        TextInput::make('imaging.area')->label('Zona o piezas')->placeholder('Pieza 36, maxilar inferior')->required()->maxLength(120),
                        TextInput::make('imaging.reason')->label('Motivo')->placeholder('Evaluación para implante')->required()->maxLength(200)->columnSpanFull(),
                        Textarea::make('imaging.notes')->label('Indicaciones para el centro de imágenes (opcional)')->rows(2)->maxLength(500)->columnSpanFull(),
                    ]),
                Grid::make(2)
                    ->visible(fn (Get $get) => self::is($get, PatientDocumentType::Referral))
                    ->schema([
                        Select::make('referral.specialty')->label('Especialidad')->options(array_combine(self::SPECIALTIES, self::SPECIALTIES))->required(),
                        TextInput::make('referral.to')->label('Doctor o centro (opcional)')->maxLength(120),
                        Textarea::make('referral.reason')->label('Para qué lo derivamos')->rows(2)->required()->maxLength(500)->columnSpanFull(),
                        Textarea::make('referral.summary')->label('Lo que encontramos y lo que hicimos (opcional)')->rows(3)->maxLength(1000)->columnSpanFull(),
                    ]),
                Grid::make(2)
                    ->visible(fn (Get $get) => self::is($get, PatientDocumentType::RestNote))
                    ->schema([
                        TextInput::make('rest.days')->label('Días de descanso')->integer()->minValue(1)->maxValue(30)->required(),
                        DatePicker::make('rest.from')->label('Desde')->native(false)->displayFormat('d/m/Y')->required(),
                        TextInput::make('rest.diagnosis')->label('Diagnóstico')->required()->maxLength(300)->columnSpanFull(),
                    ]),
            ])
            ->action(function (array $data) use ($consultation) {
                $visit = $consultation();
                $type = $data['type'] instanceof PatientDocumentType ? $data['type'] : PatientDocumentType::from($data['type']);
                $document = PatientDocument::create([
                    'patient_id' => $visit->patient_id,
                    'doctor_id' => $visit->doctor_id,
                    'consultation_id' => $visit->getKey(),
                    'type' => $type,
                    'data' => array_filter($data[self::section($type)] ?? [], filled(...)),
                    'issued_at' => now(),
                    'created_by_user_id' => auth()->id(),
                ]);

                Notification::make()
                    ->success()
                    ->title($type->getLabel().' lista')
                    ->body('Quedó en su historia. Ábrela para imprimirla o guardarla en PDF.')
                    ->actions([
                        Action::make('print')->label('Abrir para imprimir')->button()->url(self::printUrl($document), shouldOpenInNewTab: true),
                    ])
                    ->persistent()
                    ->send();
            });
    }

    public static function printUrl(PatientDocument $document): string
    {
        return Filament::getPanel('admin')->route('print.document', ['document' => $document]);
    }

    /** Dónde van los datos de cada documento en el formulario. */
    public static function section(PatientDocumentType $type): string
    {
        return match ($type) {
            PatientDocumentType::Attendance => 'attendance',
            PatientDocumentType::Imaging => 'imaging',
            PatientDocumentType::Referral => 'referral',
            PatientDocumentType::RestNote => 'rest',
        };
    }

    /** Lo que ya se sabe por la atención: la hora en que llegó y salió y su diagnóstico. */
    private static function defaults(Consultation $consultation): array
    {
        $diagnosis = self::diagnosisOf($consultation);

        return [
            'type' => PatientDocumentType::Attendance->value,
            'attendance' => ['from' => CarbonImmutable::parse($consultation->attended_at)->format('H:i'), 'to' => CarbonImmutable::parse($consultation->closed_at ?? now())->format('H:i')],
            'imaging' => ['reason' => $diagnosis],
            'rest' => ['days' => 1, 'from' => today()->toDateString(), 'diagnosis' => $diagnosis],
        ];
    }

    /** Como en la receta: "K02.1 Caries de la dentina (pieza 36)". */
    public static function diagnosisOf(Consultation $consultation): string
    {
        return ConsultationDiagnosis::query()
            ->where('consultation_id', $consultation->getKey())
            ->with('icd10Code')
            ->get()
            ->map(function (ConsultationDiagnosis $diagnosis) {
                $code = data_get($diagnosis, 'icd10Code.code');
                $name = $code ? $code.' '.data_get($diagnosis, 'icd10Code.description') : $diagnosis->description;

                return $name.($diagnosis->tooth ? " (pieza {$diagnosis->tooth})" : '');
            })
            ->implode('; ');
    }

    private static function is(Get $get, PatientDocumentType $type): bool
    {
        $value = $get('type');

        return ($value instanceof PatientDocumentType ? $value : PatientDocumentType::tryFrom((string) $value)) === $type;
    }
}
