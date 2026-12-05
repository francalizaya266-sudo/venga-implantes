<?php

namespace App\Filament\Resources\Consultations\Pages;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationGap;
use App\Filament\Concerns\HasNoBreadcrumbs;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Support\Notify;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\User;
use App\Services\Clinical\ConsultationGaps;
use App\Services\Clinical\ConsultationService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ListConsultations extends ListRecords
{
    use HasNoBreadcrumbs;

    protected static string $resource = ConsultationResource::class;

    protected ?string $subheading = 'Cada visita atendida, con lo que se le hizo. Lo normal es abrirla con "Atender" en la cita; aquí también atiendes a alguien sin cita.';

    /**
     * Lo que les falta a las atenciones terminadas del último mes, calculado una vez por pedido: lo usan el número
     * de la pestaña, su lista y la columna "Le falta".
     *
     * @var array<int, array{doctor_id: int, gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}>|null
     */
    protected ?array $incomplete = null;

    /**
     * "Sin terminar" cuenta lo mismo que el número del menú: las atenciones propias que siguen abiertas (o
     * todas, para quien no atiende). Mientras una siga abierta no se cobra ni avanza el plan.
     *
     * "Incompletas": las terminadas del último mes a las que les falta algo de la historia. Su número cuenta las
     * que todavía se pueden completar (reabriéndolas en sus primeras 24 horas, o firmando el consentimiento), y
     * van primero; las demás quedan a la vista del doctor y del administrador.
     */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('Todas'),
            'open' => Tab::make('Sin terminar')
                ->badge(fn () => self::unfinished(ConsultationResource::getEloquentQuery())->count() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('closed_at')),
            'incomplete' => Tab::make('Incompletas')
                ->badge(fn () => $this->stillToComplete() ?: null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $this->onlyIncomplete($query)),
            'today' => Tab::make('De hoy')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('attended_at', today())),
        ];
    }

    /** En "Incompletas", lo que le falta a cada una en lugar del estado (todas están terminadas). */
    public function table(Table $table): Table
    {
        $table->getColumn('closed_at')?->hidden(fn () => $this->activeTab === 'incomplete');

        return $table->pushColumns([
            TextColumn::make('gaps')
                ->label('Le falta')
                ->state(fn (Consultation $record) => array_map(fn (ConsultationGap $gap) => $gap->getLabel(), $this->incompleteConsultations()[$record->getKey()]['gaps'] ?? []))
                ->badge()
                ->color(fn (Consultation $record) => isset($this->incompleteConsultations()[$record->getKey()]) && ConsultationGaps::canStillBeCompleted($this->incompleteConsultations()[$record->getKey()]) ? 'warning' : 'gray')
                ->description(fn (Consultation $record) => $this->howToComplete($record))
                ->visible(fn () => $this->activeTab === 'incomplete')
                ->extraCellAttributes(['style' => 'min-width: 15rem'])
                ->wrap(),
        ]);
    }

    /**
     * Las incompletas que ve quien mira: el administrador, las de todos; un doctor, las suyas, que son las que
     * puede reabrir.
     *
     * @return array<int, array{doctor_id: int, gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}>
     */
    public function incompleteConsultations(): array
    {
        /** @var User $user */
        $user = auth()->user();

        if (! $user->isAdmin() && $user->doctorId() === null) {
            return [];
        }

        return $this->incomplete ??= app(ConsultationGaps::class)->recent($user->isAdmin() ? null : $user->doctorId());
    }

    /** Las que todavía se pueden completar; para quien atiende, las suyas (como "Sin terminar"). */
    private function stillToComplete(): int
    {
        $doctorId = auth()->user()->doctorId();

        return collect($this->incompleteConsultations())
            ->filter(fn (array $entry) => ($doctorId === null || $entry['doctor_id'] === $doctorId) && ConsultationGaps::canStillBeCompleted($entry))
            ->count();
    }

    /** Solo las incompletas, primero las que todavía se pueden completar: son las que cuenta el número de la pestaña. */
    private function onlyIncomplete(Builder $query): Builder
    {
        $incomplete = $this->incompleteConsultations();
        $first = array_keys(array_filter($incomplete, fn (array $entry) => ConsultationGaps::canStillBeCompleted($entry)));

        return $query
            ->whereKey(array_keys($incomplete))
            ->when($first !== [], fn (Builder $query) => $query->orderByRaw('case when '.$query->qualifyColumn('id').' in ('.implode(',', array_map('intval', $first)).') then 0 else 1 end'));
    }

    /** Cómo se completa: reabriéndola mientras se pueda, y el consentimiento, en su ficha. */
    private function howToComplete(Consultation $record): ?string
    {
        $entry = $this->incompleteConsultations()[$record->getKey()] ?? null;

        if ($entry === null) {
            return null;
        }

        $until = $entry['reopens_until'];

        return collect([
            collect($entry['gaps'])->contains(fn (ConsultationGap $gap) => $gap->needsReopening())
                ? ($until ? 'Se puede reabrir hasta '.($until->isToday() ? 'hoy' : 'mañana').' a las '.$until->format('H:i').'.' : 'Ya no se puede reabrir: pasaron 24 horas.')
                : null,
            in_array(ConsultationGap::Consent, $entry['gaps'], true) ? 'El consentimiento se firma en su ficha, en Consentimientos.' : null,
        ])->filter()->implode(' ');
    }

    /** Las que siguen abiertas; para un doctor, las suyas, que son las que le toca terminar. */
    private static function unfinished(Builder $query): Builder
    {
        $doctorId = auth()->user()->doctorId();

        return $query
            ->whereNull('closed_at')
            ->when($doctorId !== null, fn (Builder $mine) => $mine->where('doctor_id', $doctorId));
    }

    protected function getHeaderActions(): array
    {
        return [self::withoutAppointmentAction()];
    }

    /** Atención sin cita: urgencia o paciente que pasó directo. */
    public static function withoutAppointmentAction(?Patient $patient = null): Action
    {
        return Action::make('withoutAppointment')
            ->label($patient ? 'Nueva atención' : 'Atención sin cita')
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn () => auth()->user()->can('create', Consultation::class) && (! $patient || auth()->user()->can('updateClinical', $patient)))
            ->modalHeading('Nueva atención')
            ->modalSubmitActionLabel('Empezar')
            ->schema(array_values(array_filter([
                $patient ? null : Select::make('patient_id')
                    ->label('Paciente')
                    ->placeholder('Busca por nombre, DNI o celular')
                    ->searchable()
                    ->live()
                    ->getSearchResultsUsing(fn (string $search) => PatientResource::getEloquentQuery()->search($search)->limit(20)->get()->mapWithKeys(fn (Patient $p) => [$p->getKey() => $p->selectLabel()]))
                    ->getOptionLabelUsing(fn ($value) => Patient::find($value)?->selectLabel())
                    // Un doctor busca solo entre sus pacientes: si no lo encuentra, se le dice por qué y qué hacer.
                    ->noSearchResultsMessage(fn () => auth()->user()->managesAllAgendas()
                        ? null
                        : 'Solo salen tus pacientes. Si es nuevo o lo atiende otro doctor, pide a recepción que lo pase con «Llegó sin cita».')
                    ->required(),
                // Tiene cita hoy: lo normal es atender esa, para que no quede como falta y su plan avance.
                Toggle::make('use_appointment')
                    ->label(fn (Get $get) => 'Atender su cita de hoy'.(($today = self::todaysAppointment($patient?->getKey() ?? $get('patient_id'))) ? ' de las '.$today->starts_at->format('H:i') : ''))
                    ->helperText('Así la cita queda atendida y avanza lo de su plan. Desmárcalo solo si es una urgencia aparte y vendrá igual a su cita.')
                    ->default(true)
                    ->visible(fn (Get $get) => self::todaysAppointment($patient?->getKey() ?? $get('patient_id')) !== null)
                    ->live(),
                Select::make('treatment_id')
                    ->label('Tratamiento (opcional)')
                    ->helperText('Llega marcado en "Lo que se hizo" para cobrarse al terminar. Si tiene plantilla, se precarga.')
                    ->options(fn () => Treatment::query()->active()->orderBy('sort_order')->pluck('name', 'id'))
                    ->hidden(fn (Get $get) => $get('use_appointment') && self::todaysAppointment($patient?->getKey() ?? $get('patient_id')) !== null),
            ])))
            ->action(function (array $data, Action $action) use ($patient) {
                $patient ??= Patient::find($data['patient_id']);

                if (! $patient || ! auth()->user()->can('updateClinical', $patient)) {
                    $action->failureNotificationTitle('No atiendes a este paciente. Pide a recepción que le agende una cita contigo.')->failure();

                    return;
                }

                $consultations = app(ConsultationService::class);
                $consultation = null;
                $appointment = ($data['use_appointment'] ?? false) ? self::todaysAppointment($patient->getKey()) : null;
                $resumes = $appointment === null && $consultations->unfinishedWithoutAppointment($patient, auth()->user()) !== null;
                Notify::run(
                    function () use ($patient, $data, $consultations, $appointment, &$consultation) {
                        $consultation = $appointment
                            ? $consultations->startFromAppointment($appointment, auth()->user())
                            : $consultations->startWithoutAppointment($patient, auth()->user(), Treatment::find($data['treatment_id'] ?? null));
                    },
                    match (true) {
                        $appointment !== null => 'Se atiende su cita de hoy de las '.$appointment->starts_at->format('H:i'),
                        $resumes => 'Ya tenía una atención sin terminar: se retoma esa',
                        default => 'Atención iniciada',
                    },
                );

                if ($consultation) {
                    Notify::heldMedications($consultations->heldMedications());
                    $action->redirect(ConsultationResource::getUrl('edit', ['record' => $consultation]));
                }
            });
    }

    /** La cita de hoy del paciente con quien atiende, si todavía no se terminó: la que toca atender en vez de abrir otra. */
    public static function todaysAppointment(mixed $patientId): ?Appointment
    {
        $doctorId = auth()->user()->doctorId();

        if (blank($patientId) || $doctorId === null) {
            return null;
        }

        return Appointment::query()
            ->where('patient_id', $patientId)
            ->where('doctor_id', $doctorId)
            ->whereIn('status', AppointmentStatus::open())
            ->startsOn(today())
            ->orderBy('starts_at')
            ->first();
    }
}
