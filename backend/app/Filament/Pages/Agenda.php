<?php

namespace App\Filament\Pages;

use App\Enums\AppointmentStatus;
use App\Enums\DayPeriod;
use App\Enums\DocumentType;
use App\Filament\Actions\AppointmentActions;
use App\Filament\Actions\CheckoutAction;
use App\Filament\Actions\CreateAppointmentAction;
use App\Filament\Actions\WalkInAction;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\ScheduleBlocks\ScheduleBlockActions;
use App\Filament\Resources\WaitlistEntries\WaitlistEntryActions;
use App\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use App\Filament\Support\ClinicalAlerts;
use App\Filament\Support\MenuPending;
use App\Filament\Support\Notify;
use App\Filament\Support\VisitFlags;
use App\Filament\Support\VisitReadiness;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\ScheduleBlock;
use App\Models\Treatment;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\GapFinder;
use App\Services\Billing\BillingService;
use App\Services\Booking\AppointmentService;
use App\Services\Clinical\ConsentService;
use App\Support\Dates;
use App\Support\Money;
use App\Support\Phone;
use App\Support\PlanBar;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;

/**
 * Agenda en calendario: por día (una columna por doctor), por semana (un doctor, o todo el consultorio con los
 * doctores lado a lado) o el día en lista (el celular).
 * Las citas se mueven arrastrándolas. Al tocar una cita se abre un panel al costado con sus datos y
 * botones; al tocar un espacio libre, "Nueva cita" en una ventana sobre la agenda. En la computadora,
 * al lado va el mini calendario con lo lleno que está cada día, "Buscar hueco" y la lista de espera que cabe.
 */
class Agenda extends Page
{
    /** Píxeles por minuto en la grilla. */
    public const SCALE = 1.4;

    /**
     * En la semana las columnas son angostas y el nombre del paciente va en dos líneas en vez de cortarse: cada hora es
     * más alta, para que en una cita de media hora entren el nombre entero, la hora y el tratamiento.
     */
    public const WEEK_SCALE = 1.9;

    protected string $view = 'filament.pages.agenda';

    protected static ?string $title = 'Agenda';

    protected static ?string $slug = 'agenda';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendar;

    /** Lo que espera en la agenda: citas de hoy y mañana por confirmar y cambios de horario pedidos. */
    public static function getNavigationBadge(): ?string
    {
        return MenuPending::badge(MenuPending::agenda());
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return MenuPending::tooltip(MenuPending::agenda());
    }

    /** El día que se mira (Y-m-d). Null solo un instante: cuando se borra la fecha del calendario (updatedDate). */
    #[Url]
    public ?string $date = '';

    #[Url]
    public string $mode = 'day';

    /** El doctor de la semana; 0 es "todo el consultorio". */
    #[Url]
    public ?int $doctor = null;

    /** Tratamiento elegido en "Buscar hueco". Se recuerda: al volver a la agenda ya están sus horas libres. */
    #[Session]
    public ?int $findTreatment = null;

    /** En "Buscar hueco", la parte del día que le acomoda al paciente (DayPeriod). */
    public string $findPeriod = DayPeriod::Any->value;

    /** En "Buscar hueco", el día de la semana que pidió (1 = lunes … 7 = domingo); null, cualquiera. */
    public ?int $findWeekday = null;

    /** En "Buscar hueco", cuántos días con lugar se muestran: "Ver más días" suma de tres en tres. */
    public int $findDays = self::FIND_DAYS;

    /** Mes del mini calendario (Y-m) cuando se mira otro que el del día; vacío, el del día. */
    public string $month = '';

    /**
     * Si el panel del costado se ve: escondido, o en el celular sin abrir, no se calcula en cada recarga (eran casi
     * la mitad de las consultas). Lo avisa la pantalla.
     */
    public bool $railShown = true;

    /**
     * La pantalla desde donde se abrió "Nueva cita" con un enlace (la ficha del paciente, la lista de espera, Hoy):
     * al agendar se vuelve a ella.
     */
    #[Locked]
    public ?string $returnTo = null;

    /** La vista se eligió sola (no la pidió el usuario): en un celular se cambia a la lista del día. */
    protected bool $modeByDefault = false;

    /** Días de la semana (1 = lunes), para "Buscar hueco". */
    private const WEEKDAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    /** Desde cuántos minutos una cita lleva su siguiente paso en la grilla del día. */
    private const STEP_MINUTES = 45;

    /** Días con lugar que muestra "Buscar hueco" de entrada, y hasta cuántos con "Ver más días". */
    private const FIND_DAYS = 3;

    private const FIND_DAYS_MAX = 12;

    /**
     * Lo que toca hacer con la cita según su estado, en orden: en la lista va el primer botón que la persona puede usar
     * (la recepción y el doctor ven pasos distintos, y en una cita de un día anterior solo se puede cerrar). En una
     * cita sin cerrar van todos, y la que quedó como "No asistió" se puede deshacer durante un día.
     */
    private const NEXT_STEPS = [
        'pending' => ['listConfirm', 'listMissed', 'listArrived', 'listStart', 'listComplete'],
        'confirmed' => ['listMissed', 'listArrived', 'listStart', 'listComplete'],
        'checked_in' => ['listStart', 'listComplete'],
        'in_progress' => ['listContinue', 'listStart', 'listComplete'],
        'completed' => ['listCheckout'],
        'no_show' => ['listRebook', 'listUndo'],
        'cancelled' => ['listUndo'],
    ];

    /** Estados en los que van todos sus botones a la vez: a quien faltó se le da otro horario o se deshace el error. */
    private const ALL_STEPS = ['no_show', 'cancelled'];

    /** Cuando van varios botones, cuál es el paso que toca, de más a menos importante (como en las filas de Hoy). */
    private const MAIN_STEPS = ['listArrived', 'listStart', 'listContinue', 'listComplete', 'listCheckout', 'listRebook', 'listConfirm', 'listUndo'];

    /** @var array<int, Appointment|null> Citas abiertas en el panel durante esta petición. */
    protected array $panelAppointments = [];

    /** El día que se miraba antes de cambiar la fecha: si llega una fecha a medio escribir, la agenda se queda ahí. */
    private string $dateBefore = '';

    /**
     * Lo de las columnas a la vista, pedido una sola vez en cada recarga (ver preload).
     *
     * @var array{key: string, appointments: EloquentCollection<int, Appointment>, flags: array<int, array<string, mixed>>, readiness: array<int, array<string, mixed>>, blocks: EloquentCollection<int, ScheduleBlock>, schedules: EloquentCollection<int, DoctorSchedule>, holds: Collection<int, WaitlistEntry>}|null
     */
    private ?array $visible = null;

    public function mount(): void
    {
        $this->date = $this->safeDate($this->date)->toDateString();
        $this->mode = in_array($this->mode, ['day', 'week', 'list'], true) ? $this->mode : 'day';
        $this->doctor = $this->managesAll() ? ($this->doctor ?? ($this->activeDoctors()->first() ?? $this->doctors()->first())?->getKey()) : $this->ownDoctorId();
        $this->returnTo = $this->defaultAction === 'createAppointment' ? self::screenBefore() : null;

        if (! request()->has('mode')) {
            $this->modeByDefault = true;

            // El doctor ve primero su semana.
            if (! $this->managesAll()) {
                $this->mode = 'week';
            }
        }
    }

    /**
     * La pantalla del panel desde la que se llegó, si no es la agenda misma. Solo direcciones de este panel: nunca
     * se vuelve a un sitio de fuera.
     */
    private static function screenBefore(): ?string
    {
        $from = (string) request()->headers->get('referer');
        $path = (string) parse_url($from, PHP_URL_PATH);
        $panel = (string) parse_url(Filament::getCurrentOrDefaultPanel()->getUrl(), PHP_URL_PATH);

        return str_starts_with($from, request()->getSchemeAndHttpHost().'/')
            && ($path === $panel || str_starts_with($path, rtrim($panel, '/').'/'))
            && $path !== parse_url(self::getUrl(), PHP_URL_PATH)
                ? $from
                : null;
    }

    public function shift(int $steps): void
    {
        $this->date = $this->day()->addDays($steps * ($this->mode === 'week' ? 7 : 1))->toDateString();
        $this->month = '';
    }

    public function goToday(): void
    {
        $this->date = today()->toDateString();
        $this->month = '';
    }

    public function updatingDate(): void
    {
        $this->dateBefore = $this->date;
    }

    /**
     * Una fecha a medias ("0002-05-12", de un enlace o de una fecha escrita a mano) o borrada no mueve la agenda,
     * que se queda en el día que se miraba. El calendario manda el día con su hora ("2026-11-25 00:00:00"): cuenta
     * el día.
     */
    public function updatedDate(): void
    {
        $date = substr((string) $this->date, 0, 10);
        $this->date = self::isUsableDate($date) ? $date : ($this->dateBefore ?: today()->toDateString());
        $this->date = $this->safeDate($this->date)->toDateString();
        $this->month = '';
    }

    /**
     * "Ir a la fecha", junto a Atrás, Hoy y Adelante: el calendario del panel, en español y con la fecha en
     * dd/mm/aaaa sea cual sea el idioma de la computadora (el del navegador en inglés decía 11/23/2026).
     */
    public function dateForm(Schema $schema): Schema
    {
        return $schema->components([
            DatePicker::make('date')
                ->label('Ir a la fecha')
                ->hiddenLabel()
                ->native(false)
                ->displayFormat('d/m/Y')
                ->firstDayOfWeek(1)
                ->closeOnDateSelection()
                ->live(),
        ]);
    }

    /**
     * Un toque en un espacio libre de un día que ya pasó: "Nueva cita" empieza en hoy, así que no se abre para
     * otro día sin decirlo. Se avisa.
     */
    public function pastDay(string $date): void
    {
        Notification::make()
            ->warning()
            ->title(ucfirst($this->safeDate($date)->translatedFormat('l j \d\e F')).' ya pasó')
            ->body('Las citas nuevas se agendan desde hoy: elige hoy o un día que viene.')
            ->send();
    }

    /** Mini calendario: otro mes, sin cambiar el día que se mira. */
    public function shiftMonth(int $steps): void
    {
        $this->month = $this->calendarMonth()->addMonthsNoOverflow($steps)->format('Y-m');
    }

    /** "Buscar hueco": elige el tratamiento (de la lista o con un toque; otro toque en el mismo lo quita). */
    public function findFor(int|string|null $treatment, bool $toggle = true): void
    {
        $treatment = is_numeric($treatment) ? (int) $treatment : null;
        $this->findTreatment = $toggle && $treatment === $this->findTreatment ? null : $treatment;
        $this->findDays = self::FIND_DAYS;
    }

    /** "Buscar hueco": el paciente pidió en la mañana o en la tarde (otro toque en lo mismo vuelve a cualquier hora). */
    public function findWhen(string $period): void
    {
        $period = DayPeriod::tryFrom($period) ?? DayPeriod::Any;
        $this->findPeriod = ($period->value === $this->findPeriod ? DayPeriod::Any : $period)->value;
        $this->findDays = self::FIND_DAYS;
    }

    /** "Buscar hueco": el paciente pidió un día de la semana ("solo puedo los sábados"). */
    public function findOn(int|string|null $weekday): void
    {
        $this->findWeekday = is_numeric($weekday) && (int) $weekday >= 1 && (int) $weekday <= 7 ? (int) $weekday : null;
        $this->findDays = self::FIND_DAYS;
    }

    /** "Buscar hueco": quita "en la tarde" y "los sábados" cuando así no hay lugar. */
    public function findAnytime(): void
    {
        $this->findPeriod = DayPeriod::Any->value;
        $this->findWeekday = null;
        $this->findDays = self::FIND_DAYS;
    }

    /** "Buscar hueco": tres días más con lugar. */
    public function findMore(): void
    {
        $this->findDays = min(self::FIND_DAYS_MAX, $this->findDays + self::FIND_DAYS);
    }

    public function updatedDoctor(): void
    {
        if (! $this->managesAll()) {
            $this->doctor = $this->ownDoctorId();
        }
    }

    /** El título es el día (o la semana) que se ve: así no hace falta una línea aparte para la fecha. */
    public function getHeading(): string
    {
        return $this->mode === 'week'
            ? 'Semana del '.$this->weekStart()->translatedFormat('j \d\e F')
            : ucfirst($this->day()->translatedFormat('l j \d\e F'));
    }

    /**
     * Bajo la fecha, qué tan lleno está el día ("82 % ocupado") y, para el administrador, cuánto rindió cada hora
     * atendida ese día. En la semana no: cada día dice lo suyo.
     */
    public function getSubheading(): ?string
    {
        if ($this->mode === 'week') {
            return null;
        }

        $load = app(GapFinder::class)->occupancy($this->activeDoctors(), $this->day(), $this->day())[$this->date] ?? null;

        return collect([
            match (true) {
                $load === null => 'No se atiende',
                $load >= 90 => 'Lleno',
                default => $load.' % ocupado',
            },
            $this->earnedPerHour(),
        ])->filter()->implode(' · ');
    }

    /**
     * "S/ 245 por hora atendida": lo cobrado ese día (lo que suman los reportes como producido) entre las horas de
     * las citas atendidas. Solo el administrador lo ve, y solo si ya se atendió a alguien.
     */
    private function earnedPerHour(): ?string
    {
        /** @var User $user */
        $user = auth()->user();
        $doctors = $this->activeDoctors()->map(fn (Doctor $doctor) => $doctor->getKey())->all();

        if (! $user->isAdmin()) {
            return null;
        }

        $minutes = Appointment::query()
            ->whereIn('doctor_id', $doctors)
            ->where('status', AppointmentStatus::Completed)
            ->whereBetween('starts_at', [$this->day()->startOfDay(), $this->day()->endOfDay()])
            ->get(['starts_at', 'ends_at'])
            ->sum(function (Appointment $appointment): int {
                /** @var CarbonInterface $startsAt */
                $startsAt = $appointment->starts_at;

                return (int) $startsAt->diffInMinutes($appointment->ends_at);
            });

        if ($minutes === 0) {
            return null;
        }

        $earned = (float) Charge::query()
            ->valid()
            ->whereIn('doctor_id', $doctors)
            ->whereBetween('charged_at', [$this->day()->startOfDay(), $this->day()->endOfDay()])
            ->sum(DB::raw('amount - discount'));

        return Money::short(round($earned / ($minutes / 60))).' por hora atendida';
    }

    /** @return list<string> */
    public function getPageClasses(): array
    {
        return ['agenda-page'];
    }

    /**
     * "Nueva cita" a la vista, sin buscar un espacio libre: llega con el día que se mira (y el doctor en la semana).
     * Al lado, "Llegó sin cita" (recepción trabaja aquí: no tiene que ir a Hoy) y, en "Más", bloquear un horario
     * desde el día que se mira y la hoja del día para imprimir.
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAppointmentAction::make('newAppointment')
                ->arguments(['date' => $this->date, 'doctor' => $this->mode === 'week' ? $this->doctor : null]),
            WalkInAction::make()
                ->visible(fn () => AppointmentResource::canCreate()),
            ActionGroup::make([
                ScheduleBlockActions::add('blockSchedule', fn () => [
                    'from_day' => $this->day()->max(today())->toDateString(),
                    'doctor_id' => $this->managesAll() ? ($this->mode === 'week' && ! $this->wholeClinic() ? $this->doctor : null) : $this->ownDoctorId(),
                ]),
                Action::make('printDay')
                    ->label('Imprimir la agenda del día')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->url(fn () => self::printUrl($this->date), shouldOpenInNewTab: true),
            ])
                ->label('Más')
                ->icon(Heroicon::OutlinedEllipsisHorizontal)
                ->color('gray')
                ->button(),
        ];
    }

    /** La hoja del día para imprimir o guardar en PDF: las citas de cada doctor, por si se cae internet o la luz. */
    public static function printUrl(string $date): string
    {
        return Filament::getPanel('admin')->route('agenda.print', ['date' => $date]);
    }

    /** La semana de todo el consultorio: cada día con los doctores lado a lado, para ver qué días están flojos. */
    private function wholeClinic(): bool
    {
        return $this->mode === 'week' && $this->managesAll() && ! $this->doctor && $this->doctors()->count() > 1;
    }

    /**
     * Se abre al soltar una cita en otro horario: dice de dónde a dónde pasa, avisa si cae fuera del
     * horario de atención o en una hora que ya pasó, y pregunta si ya se acordó con el paciente (entonces
     * no se le pide confirmar).
     */
    public function moveAction(): Action
    {
        return Action::make('move')
            ->requiresConfirmation()
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->modalHeading(fn (array $arguments) => match (true) {
                $this->targetIsPast($arguments) => '¿Mover la cita a una hora que ya pasó?',
                $this->outsideHours($arguments) !== null => '¿Mover la cita fuera del horario?',
                default => '¿Mover la cita?',
            })
            ->modalIconColor(fn (array $arguments) => $this->targetIsPast($arguments) || $this->outsideHours($arguments) ? 'warning' : 'primary')
            ->modalDescription(function (array $arguments) {
                $appointment = Appointment::with(['patient', 'doctor'])->find($arguments['id'] ?? null);
                [$doctor, $start] = $this->target($arguments);

                if (! $appointment || ! $doctor || ! $start) {
                    return null;
                }

                $where = $doctor->is($appointment->doctor) ? '' : ' con '.$doctor->name;
                $text = "{$appointment->patient->full_name} pasa del ".Dates::dayAndTime($appointment->starts_at)
                    .' al '.Dates::dayAndTime($start).$where.'.';

                if ($this->targetIsPast($arguments)) {
                    $text .= ' Esa hora ya pasó: no se le prepara aviso al paciente. Si fue sin querer, cancela y suéltala en otra hora.';
                }

                if ($hours = $this->outsideHours($arguments)) {
                    $text .= " Ese horario está fuera de la atención de {$doctor->name} ({$hours}).";
                }

                return $text;
            })
            // En una hora que ya pasó no hay nada que acordar ni que confirmar.
            ->schema(fn (array $arguments) => $this->targetIsPast($arguments) ? [] : [
                Checkbox::make('agreed')
                    ->label('Ya lo acordé con el paciente')
                    ->helperText('Queda confirmada y no se le pide confirmar. Si no, se prepara el aviso para que confirme.'),
            ])
            ->modalSubmitActionLabel(fn (array $arguments) => $this->targetIsPast($arguments) || $this->outsideHours($arguments) ? 'Mover igual' : 'Sí, mover')
            // Soltada donde no cabe (otra cita, un bloqueo, un horario apartado): se dice ahí mismo, sin preguntar
            // antes "¿Mover la cita?". La de otro doctor ni se pregunta.
            ->mountUsing(function (Action $action, array $arguments, ?Schema $schema): void {
                $appointment = Appointment::find($arguments['id'] ?? null);

                if (! $appointment || ! auth()->user()->can('update', $appointment)) {
                    $action->cancel();
                }

                if ($clash = $this->clashAtTarget($appointment, $arguments)) {
                    Notification::make()->danger()->title($clash)->send();

                    $action->cancel();
                }

                $schema?->fill();
            })
            ->action(function (array $arguments, array $data) {
                $appointment = Appointment::find($arguments['id'] ?? null);
                [$doctor, $start] = $this->target($arguments);

                if (! $appointment || ! $doctor || ! $start || ! auth()->user()->can('update', $appointment)) {
                    return;
                }

                $agreed = (bool) ($data['agreed'] ?? false);

                Notify::run(
                    fn () => app(AppointmentService::class)->rescheduleByStaff($appointment, $start, auth()->user(), $doctor, $agreed),
                    AppointmentActions::movedMessage($appointment, $start, $agreed),
                );
            });
    }

    /** La hora donde se soltó la cita ya pasó. */
    private function targetIsPast(array $arguments): bool
    {
        return (bool) $this->target($arguments)[1]?->isPast();
    }

    /**
     * Por qué la cita no cabe donde se soltó: se cruza con otra cita o con un bloqueo, el horario está apartado para
     * alguien de la lista de espera, o el paciente ya está a esa hora en otro sillón. Dicho como en el resto del
     * panel; null si cabe.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function clashAtTarget(Appointment $appointment, array $arguments): ?string
    {
        [$doctor, $start] = $this->target($arguments);

        if (! $doctor || ! $start) {
            return null;
        }

        return app(AppointmentService::class)->clashWhenMovedByStaff($appointment, $doctor, $start)?->getMessage();
    }

    /**
     * Si la cita, soltada ahí, queda fuera del horario de atención del doctor: devuelve ese horario
     * ("de 09:00 a 13:00 y de 15:00 a 19:00", o "no atiende ese día"); null si cae dentro.
     */
    private function outsideHours(array $arguments): ?string
    {
        $appointment = Appointment::with('treatment')->find($arguments['id'] ?? null);
        [$doctor, $start] = $this->target($arguments);

        if (! $appointment || ! $doctor || ! $start) {
            return null;
        }

        $end = $start->addMinutes((int) $appointment->starts_at->diffInMinutes($appointment->ends_at));
        $ranges = app(AvailabilityService::class)->workingRanges($doctor, $start);

        if ($ranges->contains(fn (array $r) => $start->gte($r['start']) && $end->lte($r['end']))) {
            return null;
        }

        return $ranges->isEmpty()
            ? 'no atiende ese día'
            : $ranges->map(fn (array $r) => 'de '.$r['start']->format('H:i').' a '.$r['end']->format('H:i'))->join(', ', ' y ');
    }

    /** Panel al costado con la cita: datos, saldo y los botones del día, sin salir de la agenda. */
    public function appointmentAction(): Action
    {
        return Action::make('appointment')
            ->record(fn (array $arguments) => $this->panelAppointment($arguments['id'] ?? null))
            ->authorize(fn (?Appointment $record) => $record !== null && auth()->user()->can('view', $record))
            ->slideOver()
            ->modalWidth(Width::Medium)
            ->modalHeading(fn (Appointment $record) => $record->patient->full_name)
            ->modalDescription(fn (Appointment $record) => ucfirst($record->starts_at->translatedFormat('l j \d\e F'))
                .' · '.$record->starts_at->format('H:i').'–'.$record->ends_at->format('H:i'))
            ->modalContent(fn (Appointment $record, Action $action) => view('filament.pages.agenda-appointment', [...$this->panelData($record), 'action' => $action]))
            // La nota interna se agrega o se edita desde su bloque, sin ir a "Más".
            ->registerModalActions([
                AppointmentActions::notes()
                    ->name('editNotes')
                    ->label(fn (Appointment $record) => filled($record->internal_notes) ? 'Editar' : 'Agregar nota')
                    ->link()
                    ->size(Size::Small),
            ])
            ->modalSubmitAction(false)
            // Se cierra con la X o tocando fuera: un botón "Cerrar" más empujaba los del día a otra línea en el celular.
            ->modalCancelAction(false)
            // No es un formulario: su pie es la fila de pasos del día, con el principal primero y "Más" al final.
            ->modalFooterActionsAlignment(Alignment::Start)
            ->extraModalFooterActions(fn () => AppointmentActions::panel());
    }

    /**
     * Se abre al tocar un espacio libre o una hora de "Buscar hueco": ya viene con el doctor, el día, la hora (y el
     * tratamiento). También la abre el enlace "Agendar" de otra pantalla: entonces, al agendar (o con "Volver sin
     * agendar") se regresa a esa pantalla, donde sale el aviso de la cita creada.
     */
    public function createAppointmentAction(): Action
    {
        return CreateAppointmentAction::make()
            ->modalCancelAction(fn (Action $action) => $this->openedFromAnotherScreen()
                ? $action->label('Volver sin agendar')->url($this->returnTo)
                : $action)
            ->after(function (): void {
                if ($this->openedFromAnotherScreen()) {
                    $this->redirect($this->returnTo);
                }
            });
    }

    /** ¿"Nueva cita" se abrió con el enlace de otra pantalla, y no tocando la agenda? */
    private function openedFromAnotherScreen(): bool
    {
        return $this->returnTo !== null && (bool) ($this->mountedActions[0]['context']['mountedFromUrl'] ?? false);
    }

    /** Ofrecer por WhatsApp la hora libre a alguien de la lista de espera, desde el panel de la agenda. */
    public function offerAction(): Action
    {
        return WaitlistEntryActions::offer()
            ->record(fn (array $arguments) => WaitlistEntry::query()->with(['patient.account', 'treatment'])->whereHas('patient')->find($arguments['entry'] ?? null))
            ->hidden(fn (?WaitlistEntry $record) => $record === null);
    }

    /*
     * El botón del siguiente paso en la lista del día: las mismas acciones del panel de la cita, con otro nombre
     * para no confundirse con las del panel.
     */

    public function listConfirmAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::confirm(), 'listConfirm');
    }

    public function listMissedAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::missed(), 'listMissed');
    }

    public function listArrivedAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::arrived(), 'listArrived');
    }

    public function listStartAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::start(), 'listStart');
    }

    public function listContinueAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::continueConsultation(), 'listContinue');
    }

    public function listCompleteAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::complete(), 'listComplete');
    }

    public function listCheckoutAction(): Action
    {
        return $this->forListedAppointment(CheckoutAction::make(), 'listCheckout');
    }

    public function listUndoAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::undo(), 'listUndo');
    }

    public function listRebookAction(): Action
    {
        return $this->forListedAppointment(AppointmentActions::rebook(), 'listRebook');
    }

    /**
     * Los pasos que esta persona puede dar con la cita: lo normal es uno, el que sigue (o ninguno, si ya no queda
     * nada por hacer). En una cita sin cerrar van todos juntos, como en su panel: "No asistió" nunca es el único
     * botón de un paciente que quizá sí vino.
     *
     * El paso que toca va en celeste suave, como en las filas de Hoy y de Citas, y los demás con borde: el único botón
     * relleno de la Agenda es "Nueva cita". Antes cada paso iba relleno y con su color ("Cobrar" verde aquí y celeste
     * en Hoy).
     *
     * @return list<Action>
     */
    public function nextSteps(int $id, string $status, bool $unclosed = false): array
    {
        $steps = [];
        $all = $unclosed || in_array($status, self::ALL_STEPS, true);

        foreach (self::NEXT_STEPS[$status] ?? [] as $name) {
            $action = ($this->getAction($name))(['id' => $id]);

            if ($action->isVisible()) {
                $steps[] = $action;

                if (! $all) {
                    break;
                }
            }
        }

        $names = array_map(fn (Action $step) => $step->getName(), $steps);
        $main = collect(self::MAIN_STEPS)->first(fn (string $name) => in_array($name, $names, true)) ?? ($names[0] ?? null);

        foreach ($steps as $step) {
            if ($step->getName() === $main) {
                $step->color('primary')->outlined(false)->extraAttributes(['class' => 'tonal-step'], merge: true);
            } else {
                $step->color($step->getColor() === 'danger' ? 'danger' : 'gray')->outlined();
            }
        }

        return $steps;
    }

    private function forListedAppointment(Action $action, string $name): Action
    {
        return $action
            ->name($name)
            ->record(fn (array $arguments) => $this->panelAppointment($arguments['id'] ?? null))
            ->hidden(fn (?Appointment $record) => $record === null || ! auth()->user()->can('view', $record));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $columns = $this->mode === 'day' ? array_map(fn (array $column) => [...$column, 'appointments' => array_map(
            // Las citas largas del día traen su siguiente paso en la tarjeta (las cortas no tienen lugar).
            fn (array $card) => [...$card, 'step' => self::takesStep($card)],
            $column['appointments'],
        )], $this->columns()) : $this->columns();
        [$from, $to] = $this->visibleMinutes($columns);

        if ($this->mode === 'day') {
            $this->preloadPanel(collect($columns)->flatMap(fn (array $column) => array_column(array_filter($column['appointments'], fn (array $card) => $card['step']), 'id'))->all());
        }

        return [
            'columns' => $columns,
            'from' => $from,
            'to' => $to,
            'scale' => $this->mode === 'week' ? self::WEEK_SCALE : self::SCALE,
            'hours' => range(intdiv($from, 60), intdiv($to - 1, 60)),
            'doctors' => $this->managesAll() ? $this->doctors()->mapWithKeys(fn (Doctor $doctor) => [$doctor->getKey() => $doctor->name.($doctor->is_active ? '' : ' (ya no atiende)')]) : collect(),
            'wholeClinic' => $this->wholeClinic(),
            // Hay alguna cita en la grilla que quien mira puede arrastrar a otro horario.
            'canDrag' => $this->mode !== 'list' && collect($columns)->contains(fn (array $column) => collect($column['appointments'])->contains('draggable', true)),
            // En la semana de todo el consultorio, quién es quién: el color de cada doctor.
            'doctorKey' => $this->wholeClinic()
                ? $this->doctors()->map(fn (Doctor $doctor) => ['name' => $doctor->name, 'initials' => self::initials($doctor->name), 'color' => $doctor->agenda_color ?: '#1e4f91'])->all()
                : [],
            'modeByDefault' => $this->modeByDefault,
            'rail' => $this->railShown ? $this->rail() : null,
            'list' => $this->mode === 'list' ? $this->listOfTheDay($columns) : null,
        ];
    }

    /**
     * El panel al costado: el mes con lo lleno de cada día, "Buscar hueco" y quién de la lista de espera cabe.
     * En la semana, solo del doctor que se mira.
     *
     * @return array<string, mixed>
     */
    private function rail(): array
    {
        $finder = app(GapFinder::class);
        $doctors = $this->railDoctors();
        $month = $this->calendarMonth();
        $first = $month->startOfWeek(CarbonImmutable::MONDAY);
        $last = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);
        $load = $finder->occupancy($doctors, $first, $last);
        $selected = $this->mode === 'week'
            ? [$this->weekStart()->toDateString(), $this->weekStart()->addDays(6)->toDateString()]
            : [$this->date, $this->date];

        $days = [];

        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            $date = $day->toDateString();
            $days[] = [
                'date' => $date,
                'number' => $day->day,
                'label' => ucfirst($day->translatedFormat('l j \d\e F')).self::loadLabel($load[$date] ?? null),
                'load' => $load[$date] ?? null,
                'level' => self::loadLevel($load[$date] ?? null),
                'isOtherMonth' => $day->month !== $month->month,
                'isToday' => $day->isToday(),
                'isPast' => $day->lt(today()),
                'isSelected' => $date >= $selected[0] && $date <= $selected[1],
                'isRangeStart' => $date === $selected[0],
                'isRangeEnd' => $date === $selected[1],
            ];
        }

        [$quick, $others] = $this->findableTreatments($doctors);
        $treatment = $this->findTreatment ? $quick->concat($others)->firstWhere('id', $this->findTreatment) : null;
        $period = DayPeriod::tryFrom($this->findPeriod) ?? DayPeriod::Any;
        $found = $treatment ? $finder->nextSlots($treatment, $doctors, $this->day(), $this->findDays, period: $period, weekday: $this->findWeekday) : [];

        /** @var User $user */
        $user = auth()->user();

        return [
            'month' => ucfirst($month->translatedFormat('F Y')),
            'days' => $days,
            'quick' => $quick,
            'others' => $others,
            'treatment' => $treatment,
            'slots' => $treatment ? array_map(fn (array $day) => [
                'label' => match (true) {
                    $day['date']->isToday() => 'Hoy',
                    $day['date']->isTomorrow() => 'Mañana',
                    default => ucfirst($day['date']->translatedFormat($day['date']->isSameMonth(today()) ? 'l j' : 'l j \\d\\e F')),
                },
                'date' => $day['date']->toDateString(),
                'slots' => array_map(fn (array $slot) => [
                    'time' => $slot['time'],
                    'recommended' => $slot['recommended'],
                    'doctor' => $slot['doctor']->getKey(),
                    'doctorName' => $slot['doctor']->name,
                    'initials' => self::initials($slot['doctor']->name),
                    'color' => $slot['doctor']->agenda_color ?: '#1e4f91',
                ], $day['slots']),
            ], $found) : null,
            'period' => $period,
            'weekdays' => $treatment ? $this->findableWeekdays($doctors) : [],
            'duration' => $treatment ? self::durationText($treatment, $doctors) : null,
            'canFindMore' => count($found) === $this->findDays && $this->findDays < self::FIND_DAYS_MAX,
            'notFound' => $treatment ? 'No hay horas libres para '.mb_strtolower($treatment->name)
                .match ($period) {
                    DayPeriod::Morning => ' en la mañana',
                    DayPeriod::Afternoon => ' en la tarde',
                    DayPeriod::Any => '',
                }
                .($this->findWeekday ? ' los '.self::weekdayPlural($this->findWeekday) : '')
                .' en las próximas '.intdiv(GapFinder::searchDays($this->findWeekday), 7).' semanas.' : null,
            'filtered' => $period !== DayPeriod::Any || $this->findWeekday !== null,
            'severalDoctors' => $doctors->count() > 1,
            'waitlist' => $user->can('viewAny', WaitlistEntry::class) ? $finder->waitlistFits($doctors, $this->day()) : [],
            'waitlistUrl' => $user->can('viewAny', WaitlistEntry::class) ? WaitlistEntryResource::getUrl() : null,
            'dayName' => $this->day()->isToday() ? 'hoy' : ($this->day()->isTomorrow() ? 'mañana' : 'el '.$this->day()->translatedFormat('l j')),
            'searchDays' => GapFinder::SEARCH_DAYS,
            'canCreate' => AppointmentResource::canCreate(),
        ];
    }

    /** @return Collection<int, Doctor> Solo los que atienden: a quien ya no atiende no se le buscan huecos. */
    private function railDoctors(): Collection
    {
        return $this->mode === 'week' && ! $this->wholeClinic() ? $this->activeDoctors()->where('id', $this->weekDoctor()?->getKey())->values() : $this->activeDoctors();
    }

    /** @return Collection<int, Doctor> */
    private function activeDoctors(): Collection
    {
        return $this->doctors()->filter(fn (Doctor $doctor) => $doctor->is_active)->values();
    }

    /**
     * Para "Buscar hueco": los días de la semana en que atiende alguno de los doctores que se miran, para
     * contestar "solo puedo los sábados".
     *
     * @param  Collection<int, Doctor>  $doctors
     * @return array<int, string> Día (1 = lunes) => "Lunes"
     */
    private function findableWeekdays(Collection $doctors): array
    {
        return DoctorSchedule::query()
            ->whereIn('doctor_id', $doctors->modelKeys())
            ->where(fn (Builder $query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', today()))
            ->distinct()
            ->orderBy('weekday')
            ->pluck('weekday')
            ->mapWithKeys(fn (int $weekday) => [$weekday => self::WEEKDAYS[$weekday] ?? null])
            ->filter()
            ->all();
    }

    /** Como lo pide el paciente: "lunes", "sábados". */
    private static function weekdayPlural(int $weekday): string
    {
        $name = mb_strtolower(self::WEEKDAYS[$weekday]);

        return str_ends_with($name, 's') ? $name : $name.'s';
    }

    /**
     * Cuánto dura el tratamiento con quienes lo hacen: "45 min", o "30 a 45 min" si no todos tardan lo mismo.
     *
     * @param  Collection<int, Doctor>  $doctors
     */
    private static function durationText(Treatment $treatment, Collection $doctors): ?string
    {
        $minutes = $doctors
            ->filter(fn (Doctor $doctor) => $doctor->treatments->contains($treatment->getKey()))
            ->map(fn (Doctor $doctor) => $doctor->durationFor($treatment))
            ->unique()
            ->sort()
            ->values();

        return match (true) {
            $minutes->isEmpty() => null,
            $minutes->count() === 1 => $minutes->first().' min',
            default => $minutes->first().' a '.$minutes->last().' min',
        };
    }

    /**
     * Para "Buscar hueco": los cuatro tratamientos que más se agendan (a la vista, un toque) y los demás en una lista.
     * Solo los que hace alguno de los doctores que se miran.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @return array{0: Collection<int, Treatment>, 1: Collection<int, Treatment>}
     */
    private function findableTreatments(Collection $doctors): array
    {
        $offered = Treatment::query()
            ->active()
            ->whereHas('doctors', fn (Builder $query) => $query->whereKey($doctors->modelKeys()))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $popular = Treatment::mostBookedIds($doctors->modelKeys());

        $quick = $offered
            ->sortBy(fn (Treatment $treatment) => [$popular->search($treatment->getKey()) === false ? PHP_INT_MAX : $popular->search($treatment->getKey()), $treatment->sort_order])
            ->take(4)
            ->values();

        return [$quick, $offered->reject(fn (Treatment $treatment) => $quick->contains($treatment))->values()];
    }

    /**
     * El día en lista, para el celular: las citas de todos los doctores en orden de hora, los bloqueos, los huecos
     * donde aún entra una cita (con "Agendar") y la línea de ahora.
     *
     * @param  list<array<string, mixed>>  $columns
     * @return array<string, mixed>
     */
    private function listOfTheDay(array $columns): array
    {
        $day = $this->day();
        $several = count($columns) > 1;
        $nowMinute = now()->hour * 60 + now()->minute;
        $items = [];
        $free = 0;

        $this->preloadPanel(collect($columns)->flatMap(fn (array $column) => array_column($column['appointments'], 'id'))->all());

        foreach ($columns as $column) {
            $doctor = $several ? ['name' => $column['title'], 'initials' => $column['initials'], 'color' => $column['color']] : null;

            foreach ($column['appointments'] as $appointment) {
                $items[] = ['type' => 'appointment', 'at' => $appointment['start'], 'order' => 1, 'doctor' => $doctor, 'length' => self::duration($appointment['end'] - $appointment['start'])] + $appointment;
            }

            foreach ($column['blocks'] as $block) {
                $wholeDay = $block['start'] === 0 && $block['end'] >= 24 * 60;
                $items[] = [
                    'type' => 'block',
                    'at' => $wholeDay ? -1 : $block['start'],
                    'order' => 0,
                    'doctor' => $doctor,
                    'time' => $wholeDay ? 'Todo el día' : self::clock($block['start']).' – '.self::clock(min($block['end'], 24 * 60 - 1)),
                    'label' => $block['label'],
                    'hold' => $block['hold'],
                ];
            }

            $doctorModel = $this->activeDoctors()->firstWhere('id', $column['doctorId']);

            if ($day->gte(today()) && $doctorModel !== null) {

                foreach (app(AvailabilityService::class)->dayGaps($doctorModel, $day, $day->isToday() ? now() : null)['gaps'] as $gap) {
                    $minutes = (int) $gap['start']->diffInMinutes($gap['end']);
                    $free += $minutes;
                    $items[] = [
                        'type' => 'gap',
                        'at' => $this->minuteOf($gap['start']),
                        'order' => 2,
                        'doctor' => $doctor,
                        'doctorId' => $column['doctorId'],
                        'start' => $gap['start']->format('H:i'),
                        'time' => $gap['start']->format('H:i').' – '.$gap['end']->format('H:i'),
                        'length' => self::duration($minutes),
                    ];
                }
            }
        }

        if ($day->isToday()) {
            $items[] = ['type' => 'now', 'at' => $nowMinute, 'order' => -1, 'time' => now()->format('H:i')];
        }

        usort($items, fn (array $a, array $b) => [$a['at'], $a['order']] <=> [$b['at'], $b['order']]);

        $appointments = collect($items)->where('type', 'appointment');
        $waiting = $appointments->where('status', AppointmentStatus::CheckedIn->value)->where('unclosed', false)->count();
        $cancelled = $this->cancelledOn($day, array_column($columns, 'doctorId'));
        $this->preloadPanel(array_column($cancelled, 'id'));

        return [
            'items' => $items,
            'summary' => collect([
                $appointments->isEmpty() ? 'Sin citas' : $appointments->count().' '.($appointments->count() === 1 ? 'cita' : 'citas'),
                $waiting ? $waiting.' en sala' : null,
                $free ? self::duration($free).' '.($free < 120 && $free >= 60 ? 'libre' : 'libres') : null,
            ])->filter()->implode(' · '),
            'week' => $this->weekStrip(),
            'canCreate' => AppointmentResource::canCreate(),
            'cancelled' => $cancelled,
            'empty' => collect($columns)->contains(fn (array $column) => $column['working'] !== []) ? 'No hay citas este día.' : 'Nadie atiende este día.',
        ];
    }

    /**
     * Las citas canceladas de ese día: ya no ocupan la agenda, pero al final de la lista siguen a mano para ver por
     * qué se cancelaron y, durante un día, deshacerlo.
     *
     * @param  list<int>  $doctorIds
     * @return list<array{id: int, time: string, patient: string, treatment: string, reason: string|null, url: string}>
     */
    private function cancelledOn(CarbonImmutable $day, array $doctorIds): array
    {
        return Appointment::query()
            ->with(['patient', 'treatment'])
            ->whereIn('doctor_id', $doctorIds)
            ->whereBetween('starts_at', [$day->startOfDay(), $day->endOfDay()])
            ->where('status', AppointmentStatus::Cancelled)
            ->orderBy('starts_at')
            ->get()
            ->map(fn (Appointment $appointment) => self::cancelledCard($appointment))
            ->all();
    }

    /** @return array{id: int, time: string, patient: string, treatment: string, reason: string|null, url: string} */
    private static function cancelledCard(Appointment $appointment): array
    {
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;

        return [
            'id' => $appointment->getKey(),
            'time' => $startsAt->format('H:i'),
            'patient' => $patient->full_name,
            'treatment' => $treatment->name,
            'reason' => $appointment->cancellation_reason,
            'url' => AppointmentResource::getUrl('view', ['record' => $appointment]),
        ];
    }

    /**
     * Los días de la semana arriba de la lista, con lo lleno de cada uno. Los días que nadie atiende no van (salvo el que se mira).
     *
     * @return list<array<string, mixed>>
     */
    private function weekStrip(): array
    {
        $start = $this->weekStart();
        $load = app(GapFinder::class)->occupancy($this->activeDoctors(), $start, $start->addDays(6));
        $letters = ['L', 'M', 'X', 'J', 'V', 'S', 'D'];

        return collect(range(0, 6))
            ->map(fn (int $i) => $start->addDays($i))
            ->filter(fn (CarbonImmutable $day) => ($load[$day->toDateString()] ?? null) !== null || $day->toDateString() === $this->date)
            ->map(fn (CarbonImmutable $day) => [
                'date' => $day->toDateString(),
                'letter' => $letters[$day->dayOfWeekIso - 1],
                'number' => $day->day,
                'label' => ucfirst($day->translatedFormat('l j')).self::loadLabel($load[$day->toDateString()] ?? null),
                'load' => $load[$day->toDateString()] ?? null,
                'level' => self::loadLevel($load[$day->toDateString()] ?? null),
                'isSelected' => $day->toDateString() === $this->date,
                'isToday' => $day->isToday(),
                'isPast' => $day->lt(today()),
            ])
            ->values()
            ->all();
    }

    /**
     * Las citas de la lista se cargan juntas (con lo que piden sus botones), no una por una.
     *
     * @param  list<int>  $ids
     */
    private function preloadPanel(array $ids): void
    {
        Appointment::query()
            ->with(['patient.account', 'patient.medicalBackground', 'treatment', 'doctor', 'consultation'])
            ->whereKey($ids)
            ->get()
            ->each(fn (Appointment $appointment) => $this->panelAppointments[$appointment->getKey()] = $appointment);
    }

    private function calendarMonth(): CarbonImmutable
    {
        return preg_match('/^\d{4}-\d{2}$/', $this->month)
            ? CarbonImmutable::createFromFormat('!Y-m', $this->month)->startOfMonth()
            : $this->day()->startOfMonth();
    }

    /** Lo lleno de un día en cuatro pasos, para el color de su barra. */
    private static function loadLevel(?int $load): string
    {
        return match (true) {
            $load === null => 'closed',
            $load >= 90 => 'full',
            $load >= 60 => 'busy',
            $load > 0 => 'some',
            default => 'empty',
        };
    }

    private static function loadLabel(?int $load): string
    {
        return match (true) {
            $load === null => ' · no se atiende',
            $load >= 90 => ' · lleno',
            default => ' · '.$load.' % ocupado',
        };
    }

    private static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes.' min';
        }

        return intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60) : '');
    }

    private static function clock(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    /**
     * Columnas de la grilla con su horario de atención, bloqueos y citas.
     *
     * @return list<array<string, mixed>>
     */
    private function columns(): array
    {
        if ($this->wholeClinic()) {
            $this->preload($this->doctors(), $this->weekStart(), $this->weekStart()->addDays(6));

            return $this->clinicWeekColumns();
        }

        if ($this->mode === 'week') {
            $this->preload($this->doctors()->where('id', $this->weekDoctor()?->getKey())->values(), $this->weekStart(), $this->weekStart()->addDays(6));
        } else {
            $this->preload($this->doctors(), $this->day(), $this->day());
        }

        $targets = $this->mode === 'week'
            ? collect(range(0, 6))
                ->map(fn (int $i) => [$this->weekDoctor(), $this->weekStart()->addDays($i)])
                ->filter(fn (array $t) => $t[0] !== null)
            : $this->doctors()->map(fn (Doctor $d) => [$d, $this->day()]);

        // En la semana no van los días sin atención ni citas; y quien ya no atiende solo ocupa columna el día que tiene citas.
        return $targets->map(fn (array $target) => $this->column(...$target))
            ->reject(fn (array $column) => ($this->mode === 'week' || ! $column['attending']) && $column['working'] === [] && $column['appointments'] === [])
            ->values()
            ->all();
    }

    /** El doctor de la semana. Si se pidió "todo el consultorio" y hay uno solo, ese. */
    private function weekDoctor(): ?Doctor
    {
        return $this->doctors()->firstWhere('id', $this->doctor) ?? ($this->doctors()->count() === 1 ? $this->doctors()->first() : null);
    }

    /**
     * La semana de todo el consultorio: una columna por día con las citas de todos, cada doctor en su carril (y
     * con su color), el horario en que atiende alguno y los bloqueos de todo el consultorio. Arriba, lo lleno del día.
     *
     * @return list<array<string, mixed>>
     */
    private function clinicWeekColumns(): array
    {
        $doctors = $this->doctors();
        $start = $this->weekStart();
        $load = app(GapFinder::class)->occupancy($this->activeDoctors(), $start, $start->addDays(6));

        return collect(range(0, 6))
            ->map(function (int $i) use ($doctors, $start, $load) {
                $day = $start->addDays($i);
                // Solo quienes atienden o tienen citas ese día ocupan un carril.
                $present = $doctors
                    ->map(fn (Doctor $doctor) => $this->column($doctor, $day))
                    ->filter(fn (array $column) => $column['working'] !== [] || $column['appointments'] !== [])
                    ->values();
                $lanes = (int) $present->sum(fn (array $column) => self::lanesOf($column));
                $offset = 0;
                $appointments = [];
                $laneBlocks = [];

                foreach ($present as $column) {
                    foreach ($column['appointments'] as $card) {
                        $appointments[] = [
                            ...$card,
                            'lane' => $offset + $card['lane'],
                            'lanes' => $lanes,
                            'doctor' => ['name' => $column['title'], 'initials' => $column['initials'], 'color' => $column['color']],
                        ];
                    }

                    // Las vacaciones o permisos de cada doctor, y lo apartado para la lista de espera, en su carril.
                    foreach (array_filter($column['blocks'], fn (array $block) => $block['own']) as $block) {
                        $laneBlocks[] = [
                            ...$block,
                            'label' => $column['initials'].' · '.$block['label'],
                            'title' => $column['title'].': '.$block['label'],
                            'lane' => $offset,
                            'span' => self::lanesOf($column),
                            'lanes' => $lanes,
                        ];
                    }

                    $offset += self::lanesOf($column);
                }

                return [
                    ...$this->dayHeading($day),
                    'key' => '0|'.$day->toDateString(),
                    'color' => '#1e4f91',
                    'initials' => '',
                    'doctorId' => 0,
                    'treatments' => $this->activeDoctors()->flatMap(fn (Doctor $doctor) => $doctor->treatments->modelKeys())->unique()->values()->all(),
                    'working' => self::mergedRanges($present->flatMap(fn (array $column) => $column['working'])->all()),
                    'blocks' => $this->blocksOn($day)
                        ->filter(fn (ScheduleBlock $block) => $block->doctor_id === null)
                        ->map(fn (ScheduleBlock $block) => $this->blockCard($block, $day))
                        ->values()
                        ->all(),
                    'laneBlocks' => $laneBlocks,
                    'taken' => $present->flatMap(fn (array $column) => $column['taken'])->unique(fn (array $slot) => implode('|', $slot))->values()->all(),
                    'appointments' => collect($appointments)->sortBy('start')->values()->all(),
                    'load' => $load[$day->toDateString()] ?? null,
                    'level' => self::loadLevel($load[$day->toDateString()] ?? null),
                ];
            })
            ->reject(fn (array $column) => $column['working'] === [] && $column['appointments'] === [])
            ->values()
            ->all();
    }

    /** Cuántos carriles pide un doctor en un día: uno, salvo que tenga citas a la misma hora (un sobrecupo). */
    private static function lanesOf(array $column): int
    {
        return max([1, ...array_column($column['appointments'], 'lanes')]);
    }

    /**
     * Tramos que se pisan o se tocan, unidos en uno: el horario en que atiende al menos un doctor.
     *
     * @param  list<array{start: int, end: int}>  $ranges
     * @return list<array{start: int, end: int}>
     */
    private static function mergedRanges(array $ranges): array
    {
        usort($ranges, fn (array $a, array $b) => $a['start'] <=> $b['start']);
        $merged = [];

        foreach ($ranges as $range) {
            $last = count($merged) - 1;

            if ($last >= 0 && $range['start'] <= $merged[$last]['end']) {
                $merged[$last]['end'] = max($merged[$last]['end'], $range['end']);
            } else {
                $merged[] = $range;
            }
        }

        return $merged;
    }

    /**
     * Lo que la cabecera de una columna dice del día.
     *
     * @return array<string, mixed>
     */
    private function dayHeading(CarbonImmutable $day): array
    {
        return [
            'title' => ucfirst($day->translatedFormat('D j')),
            'subtitle' => null,
            'weekday' => ucfirst($day->translatedFormat('D')),
            'dayNumber' => $day->day,
            'isToday' => $day->isToday(),
            'isPast' => $day->lt(today()),
            'date' => $day->toDateString(),
        ];
    }

    /**
     * Un bloqueo como franja de la grilla en ese día.
     *
     * @return array{start: int, end: int, label: string, hold: bool, own: bool}
     */
    private function blockCard(ScheduleBlock $block, CarbonImmutable $day): array
    {
        return [
            'start' => $block->starts_at->lt($day) ? 0 : $this->minuteOf($block->starts_at),
            'end' => $block->ends_at->gt($day->endOfDay()) ? 24 * 60 : $this->minuteOf($block->ends_at),
            'label' => $block->reason ?: $block->type->getLabel(),
            'hold' => false,
            // Solo de ese doctor (sus vacaciones), no de todo el consultorio.
            'own' => $block->doctor_id !== null,
        ];
    }

    /**
     * La columna de un doctor en un día: su horario de atención, sus bloqueos y sus citas.
     *
     * @return array<string, mixed>
     */
    private function column(Doctor $doctor, CarbonImmutable $day): array
    {
        $visible = $this->visible ?? $this->preload(new EloquentCollection([$doctor]), $day, $day);
        $blocks = $this->blocksOn($day)->filter(fn (ScheduleBlock $block) => $block->doctor_id === null || (int) $block->doctor_id === (int) $doctor->getKey())->values();
        // Quien ya no atiende no tiene horario abierto: su columna muestra solo las citas que le quedan.
        $working = $doctor->is_active
            ? app(AvailabilityService::class)->rangesOf($visible['schedules']->filter(fn (DoctorSchedule $schedule) => (int) $schedule->doctor_id === (int) $doctor->getKey()), $day)
                ->map(fn (array $r) => ['start' => $this->minuteOf($r['start']), 'end' => $this->minuteOf($r['end'])])
                ->all()
            : [];
        $appointments = $this->appointmentsFor($doctor, $day, $blocks)->all();
        // Lo ofrecido a alguien de la lista de espera queda apartado mientras responde.
        $holds = $visible['holds']
            ->filter(function (WaitlistEntry $hold) use ($doctor, $day): bool {
                /** @var CarbonInterface $offeredFrom */
                $offeredFrom = $hold->offered_starts_at;
                /** @var CarbonInterface $offeredUntil */
                $offeredUntil = $hold->offered_until;

                return (int) $hold->offered_doctor_id === (int) $doctor->getKey() && $offeredFrom->lt($day->endOfDay()) && $offeredUntil->gt($day->startOfDay());
            })
            ->values();

        return [
            ...$this->dayHeading($day),
            'key' => $doctor->getKey().'|'.$day->toDateString(),
            'title' => $this->mode === 'week' && ! $this->wholeClinic() ? ucfirst($day->translatedFormat('D j')) : $doctor->name,
            'subtitle' => $this->mode === 'week' ? null : ($doctor->is_active ? $doctor->specialty : 'Ya no atiende: solo sus citas pendientes'),
            'color' => $doctor->agenda_color ?: '#1e4f91',
            'initials' => self::initials($doctor->name),
            'doctorId' => $doctor->getKey(),
            'attending' => $doctor->is_active,
            'treatments' => $doctor->treatments->modelKeys(),
            'working' => $working,
            'blocks' => [
                ...$blocks->map(fn (ScheduleBlock $block) => $this->blockCard($block, $day)),
                ...$holds->map(fn (WaitlistEntry $hold) => [
                    'start' => $this->holdMinutes($hold)[0],
                    'end' => $this->holdMinutes($hold)[1],
                    'label' => 'Apartado para '.$hold->patient->full_name.' · hasta las '.$hold->held_until->format('H:i'),
                    'hold' => true,
                    'own' => true,
                ]),
            ],
            'taken' => $this->takenSlots($doctor, $day, $appointments, $blocks, $holds),
            'appointments' => $appointments,
            // Hoy, en el día: a quién atiende ahora y cuántos lo esperan en sala.
            'live' => $this->mode === 'day' && $day->isToday() ? self::doctorNow($appointments, $working) : null,
        ];
    }

    /**
     * Lo que una cita arrastrada no puede pisar en la columna de ese doctor, para avisar "ocupado" antes de soltarla:
     * las citas que ocupan su horario (con su tiempo para preparar el sillón), los bloqueos y lo apartado para la
     * lista de espera. Son las mismas reglas con que el servidor decide al soltarla.
     *
     * De cada tramo: `id` es la cita (0 si no es una), `doctor` de quién es (0, de todo el consultorio), `patient`
     * para quién se apartó (a él no le estorba) y `buffer` si además hay que dejarle libre el tiempo de preparar el
     * sillón de la cita que se mueve (un bloqueo no lo pide).
     *
     * @param  list<array<string, mixed>>  $appointments
     * @param  Collection<int, ScheduleBlock>  $blocks
     * @param  Collection<int, WaitlistEntry>  $holds
     * @return list<array{from: int, to: int, id: int, doctor: int, patient: int, buffer: bool}>
     */
    private function takenSlots(Doctor $doctor, CarbonImmutable $day, array $appointments, Collection $blocks, Collection $holds): array
    {
        $doctorId = (int) $doctor->getKey();

        return [
            ...collect($appointments)
                ->filter(fn (array $card) => $card['occupies'])
                ->map(fn (array $card) => ['from' => $card['start'], 'to' => $card['until'], 'id' => $card['id'], 'doctor' => $doctorId, 'patient' => 0, 'buffer' => true])
                ->values(),
            ...$blocks->map(fn (ScheduleBlock $block) => [
                'from' => $this->blockCard($block, $day)['start'],
                'to' => $this->blockCard($block, $day)['end'],
                'id' => 0,
                'doctor' => $block->doctor_id === null ? 0 : $doctorId,
                'patient' => 0,
                'buffer' => false,
            ]),
            ...$holds->map(fn (WaitlistEntry $hold) => [
                'from' => $this->holdMinutes($hold)[0],
                'to' => $this->holdMinutes($hold)[1],
                'id' => 0,
                'doctor' => $doctorId,
                'patient' => (int) $hold->patient_id,
                'buffer' => true,
            ]),
        ];
    }

    /**
     * De qué minuto a qué minuto del día va lo apartado para alguien de la lista de espera.
     *
     * @return array{0: int, 1: int}
     */
    private function holdMinutes(WaitlistEntry $hold): array
    {
        /** @var CarbonInterface $offeredFrom */
        $offeredFrom = $hold->offered_starts_at;
        /** @var CarbonInterface $offeredUntil */
        $offeredUntil = $hold->offered_until;

        return [$this->minuteOf($offeredFrom), $this->minuteOf($offeredUntil)];
    }

    /**
     * "Atendiendo a Rosa Quispe · 28 min · 1 en sala" o "Libre · 2 en sala", con lo que ya dicen sus citas (las que
     * nadie cerró no cuentan). Fuera de su horario y sin nadie, nada.
     *
     * @param  list<array<string, mixed>>  $cards
     * @param  list<array{start: int, end: int}>  $working
     * @return array{text: string, busy: bool, waiting: int}|null
     */
    private static function doctorNow(array $cards, array $working): ?array
    {
        $now = now()->hour * 60 + now()->minute;
        $current = collect($cards)->first(fn (array $card) => $card['status'] === AppointmentStatus::InProgress->value && ! $card['unclosed']);
        $waiting = collect($cards)->filter(fn (array $card) => $card['status'] === AppointmentStatus::CheckedIn->value && ! $card['unclosed'])->count();
        $atWork = collect($working)->contains(fn (array $range) => $now >= $range['start'] && $now < $range['end']);

        if ($current === null && $waiting === 0 && ! $atWork) {
            return null;
        }

        return [
            'text' => collect([
                $current ? 'Atendiendo a '.$current['shortName'].($current['state']['minutes'] !== null ? ' · '.Dates::duration($current['state']['minutes']) : '') : 'Libre',
                $waiting > 0 ? $waiting.' en sala' : null,
            ])->filter()->implode(' · '),
            'busy' => $current !== null,
            'waiting' => $waiting,
        ];
    }

    /** Iniciales del doctor para su círculo en la cabecera: "Dr. Jassmanny Neil Vega Jaen" queda "JV" (el nombre y el primer apellido). */
    private static function initials(string $name): string
    {
        $words = collect(preg_split('/\s+/u', trim($name)) ?: [])
            ->reject(fn (string $word) => preg_match('/^(dr|dra|dr\(a\)|od|c\.?d)\.?$/iu', $word) === 1)
            ->values();

        $surname = $words->count() >= 4 ? $words->get(2) : $words->last();

        return mb_strtoupper(mb_substr((string) $words->first(), 0, 1).($words->count() > 1 ? mb_substr((string) $surname, 0, 1) : ''));
    }

    /**
     * Pide de una vez lo de todas las columnas a la vista (las citas con sus avisos, los bloqueos, los horarios y lo
     * apartado para la lista de espera): la semana pedía lo mismo por cada día y por cada doctor.
     *
     * @param  Collection<int, Doctor>  $doctors
     * @return array{key: string, appointments: EloquentCollection<int, Appointment>, flags: array<int, array<string, mixed>>, readiness: array<int, array<string, mixed>>, blocks: EloquentCollection<int, ScheduleBlock>, schedules: EloquentCollection<int, DoctorSchedule>, holds: Collection<int, WaitlistEntry>}
     */
    private function preload(Collection $doctors, CarbonImmutable $from, CarbonImmutable $to): array
    {
        /** @var list<int> $ids */
        $ids = $doctors->map(fn (Doctor $doctor) => (int) $doctor->getKey())->values()->all();
        $key = implode(',', $ids).'|'.$from->toDateString().'|'.$to->toDateString();

        if ($this->visible !== null && $this->visible['key'] === $key) {
            return $this->visible;
        }

        /** @var User $user */
        $user = auth()->user();
        $seesMoney = $user->can('viewAny', Charge::class);
        [$start, $end] = [$from->startOfDay(), $to->endOfDay()];

        $appointments = Appointment::query()
            ->with(['patient' => fn ($patient) => $patient->with('account')->when($seesMoney, fn ($q) => $q->withBalance()), 'treatment'])
            ->whereIn('doctor_id', $ids)
            ->whereBetween('starts_at', [$start, $end])
            ->where('status', '!=', AppointmentStatus::Cancelled)
            ->orderBy('starts_at')
            ->get();

        return $this->visible = [
            'key' => $key,
            'appointments' => $appointments,
            'flags' => VisitFlags::for($appointments, $user),
            'readiness' => VisitReadiness::for($appointments, $user),
            'blocks' => ScheduleBlock::query()
                ->where(fn (Builder $q) => $q->whereNull('doctor_id')->orWhereIn('doctor_id', $ids))
                ->where('starts_at', '<', $end)
                ->where('ends_at', '>', $start)
                ->get(),
            'schedules' => DoctorSchedule::query()->whereIn('doctor_id', $ids)->get(),
            'holds' => app(AvailabilityService::class)->holdsOf($ids, $start, $end),
        ];
    }

    /** @return Collection<int, ScheduleBlock> Los bloqueos ya pedidos que tocan ese día (de un doctor o de todos). */
    private function blocksOn(CarbonImmutable $day): Collection
    {
        return ($this->visible['blocks'] ?? new EloquentCollection)
            ->filter(function (ScheduleBlock $block) use ($day): bool {
                /** @var CarbonInterface $startsAt */
                $startsAt = $block->starts_at;
                /** @var CarbonInterface $endsAt */
                $endsAt = $block->ends_at;

                return $startsAt->lt($day->endOfDay()) && $endsAt->gt($day->startOfDay());
            })
            ->values();
    }

    /**
     * @param  Collection<int, ScheduleBlock>  $blocks  Los bloqueos de ese día: la cita que cae en uno se marca para moverla.
     * @return Collection<int, array<string, mixed>>
     */
    private function appointmentsFor(Doctor $doctor, CarbonImmutable $day, Collection $blocks): Collection
    {
        /** @var User $user */
        $user = auth()->user();
        $seesMoney = $user->can('viewAny', Charge::class);
        $visible = $this->visible ?? $this->preload(new EloquentCollection([$doctor]), $day, $day);
        $flags = $visible['flags'];
        $readiness = $visible['readiness'];

        return $visible['appointments']
            ->filter(function (Appointment $a) use ($doctor, $day): bool {
                /** @var CarbonInterface $startsAt */
                $startsAt = $a->starts_at;

                return (int) $a->doctor_id === (int) $doctor->getKey() && $startsAt->between($day->startOfDay(), $day->endOfDay());
            })
            ->values()
            ->map(fn (Appointment $a) => [
                'id' => $a->getKey(),
                'start' => $this->minuteOf($a->starts_at),
                'end' => $this->minuteOf($a->ends_at),
                'until' => $this->minuteOf($a->occupied_until),
                'time' => $a->starts_at->format('H:i').'–'.$a->ends_at->format('H:i'),
                'startTime' => $a->starts_at->format('H:i'),
                'patient' => $a->patient->full_name,
                'shortName' => $a->patient->short_name,
                'phone' => $a->patient->account ? Phone::display($a->patient->account->phone) : null,
                'phoneLink' => $a->patient->account ? 'tel:'.Phone::normalize($a->patient->account->phone) : null,
                'treatment' => $a->treatment->name,
                'treatmentId' => $a->treatment_id,
                'status' => $a->status->value,
                'statusLabel' => $a->status->getLabel(),
                'unclosed' => self::isUnclosed($a),
                'needsCall' => $a->needsCall() && ! self::isUnclosed($a),
                // Se bloqueó ese horario con la cita ya dada: hasta moverla, el paciente vendría igual.
                'inBlock' => $a->status->isChangeable() && ! $a->ends_at->isPast() && self::blockOver($a, $blocks) !== null,
                'isNew' => $a->is_new_patient,
                // Se agendó a propósito encima de otra cita: una urgencia que el doctor aceptó ver.
                'overbooked' => $a->is_overbooked,
                'owes' => $seesMoney && (float) $a->patient->balance_due > 0 ? Money::short($a->patient->balance_due) : null,
                'hasNote' => filled($a->patient_note) || filled($a->internal_notes),
                // Alerta médica (solo para quien ve lo clínico), sesión del plan, pidió cambio y si suele faltar.
                'flags' => $flags[$a->getKey()],
                // Con su tiempo: "En sala · 12 min", "En atención · 28 min".
                'state' => self::liveState($a),
                // Consentimiento (solo si el tratamiento lo pide, para quien atiende) y lo que espera del laboratorio.
                'consent' => $readiness[$a->getKey()]['consent'],
                'lab' => $readiness[$a->getKey()]['lab'],
                // Atendida y sin deuda: es lo que "Enfoque" atenúa.
                'settled' => self::isSettled($a, $seesMoney),
                'url' => AppointmentResource::getUrl('view', ['record' => $a]),
                'draggable' => $a->status->isChangeable() && $user->can('update', $a),
                'doctorId' => (int) $a->doctor_id,
                'patientId' => (int) $a->patient_id,
                'occupies' => self::occupiesItsTime($a),
            ])
            ->map(fn (array $card) => [...$card, 'hint' => self::hint($card)])
            ->pipe(fn (Collection $cards) => self::inLanes($cards));
    }

    /**
     * Una cita de 45 minutos o más, sola en su carril y que nadie dejó sin cerrar, tiene lugar para su siguiente
     * paso en la grilla del día.
     *
     * @param  array<string, mixed>  $card
     */
    private static function takesStep(array $card): bool
    {
        return $card['end'] - $card['start'] >= self::STEP_MINUTES && $card['lanes'] === 1 && ! $card['unclosed'];
    }

    /** La cita ocupa su horario. La que no asistió o se canceló ya lo dejó libre: otra puede soltarse encima. */
    private static function occupiesItsTime(Appointment $appointment): bool
    {
        /** @var AppointmentStatus $status */
        $status = $appointment->status;

        return in_array($status, AppointmentStatus::occupying(), true);
    }

    /** Atendida y sin deuda (para quien no ve los saldos, atendida basta): lo que "Enfoque" deja tenue. */
    private static function isSettled(Appointment $appointment, bool $seesMoney): bool
    {
        /** @var AppointmentStatus $status */
        $status = $appointment->status;
        /** @var Patient $patient */
        $patient = $appointment->patient;

        return $status === AppointmentStatus::Completed && ! ($seesMoney && (float) $patient->getAttribute('balance_due') > 0);
    }

    /**
     * Sin cerrar: ya pasó su hora y nadie marcó si vino, quedó abierta de otro día, o sigue "en sala" o "en atención"
     * horas después de su hora. Lo mismo que dicen Hoy y la sala de espera.
     */
    public static function isUnclosed(Appointment $appointment): bool
    {
        return $appointment->isUnclosed() || $appointment->isForgottenInClinic();
    }

    /**
     * El estado de la cita con su tiempo, para el panel y la tarjeta: "En sala · 12 min" (en rojo con
     * Appointment::LONG_WAIT_MINUTES de demora, como la sala de espera de Hoy) o "En atención · 28 min" (en ámbar si
     * ya pasó la hora en que debía terminar). Si nadie la cerró, el tiempo no se cuenta: lo dice "Sin cerrar".
     *
     * @return array{label: string, color: string, long: bool, minutes: int|null}
     */
    public static function liveState(Appointment $appointment): array
    {
        /** @var AppointmentStatus $status */
        $status = $appointment->status;
        /** @var CarbonInterface $endsAt */
        $endsAt = $appointment->ends_at;
        /** @var CarbonInterface|null $startedAt */
        $startedAt = $appointment->started_at;
        $waiting = self::isUnclosed($appointment) ? null : $appointment->waitingMinutes();
        $attending = $status === AppointmentStatus::InProgress && $startedAt !== null && ! self::isUnclosed($appointment) ? (int) $startedAt->diffInMinutes(now()) : null;

        return match (true) {
            $waiting !== null => ['label' => 'En sala · '.Dates::duration($waiting), 'color' => $appointment->waitsTooLong() ? 'danger' : $status->getColor(), 'long' => $appointment->waitsTooLong(), 'minutes' => $waiting],
            $attending !== null => ['label' => 'En atención · '.Dates::duration($attending), 'color' => $endsAt->isPast() ? 'warning' : $status->getColor(), 'long' => $endsAt->isPast(), 'minutes' => $attending],
            default => ['label' => $status->getLabel(), 'color' => $status->getColor(), 'long' => false, 'minutes' => null],
        };
    }

    /**
     * El globo de la tarjeta al pasar el mouse: todo lo que dice la tarjeta, también las etiquetas que en la semana
     * (o en una tarjeta angosta) no entran.
     *
     * @param  array<string, mixed>  $card
     */
    private static function hint(array $card): string
    {
        $changeable = in_array($card['status'], ['pending', 'confirmed'], true);

        return collect([
            $card['time'],
            $card['patient'],
            $card['treatment'].($card['flags']['session'] ? ' ('.mb_strtolower($card['flags']['session']).')' : ''),
            $card['state']['label'],
            $card['phone'],
            $card['unclosed'] ? 'Sin cerrar: '.($changeable ? 'falta marcar si vino' : 'vino y falta cerrar su atención') : null,
            $card['needsCall'] ? 'Por confirmar: llamar' : null,
            $card['inBlock'] ? 'Cae en un horario bloqueado: hay que moverla' : null,
            $card['overbooked'] ? 'Sobrecupo' : null,
            $card['flags']['alert'] ? 'Alerta médica: '.$card['flags']['alert'] : null,
            $card['flags']['reschedule'] ? 'Pidió cambio de horario' : null,
            $card['flags']['noShows'],
            $card['isNew'] ? 'Paciente nuevo' : null,
            $card['owes'] ? 'Debe '.$card['owes'] : null,
            $card['hasNote'] ? 'Tiene una nota' : null,
            match ($card['consent']) {
                true => 'Consentimiento firmado',
                false => 'Falta el consentimiento',
                default => null,
            },
            $card['lab'] ? 'Laboratorio: '.$card['lab']['title'] : null,
        ])->filter()->implode(' · ');
    }

    /**
     * Citas que coinciden en hora se reparten el ancho de la columna, lado a lado: ninguna tapa a otra.
     * Cada una lleva su carril ("lane") y cuántos carriles tiene su grupo ("lanes").
     *
     * @param  Collection<int, array<string, mixed>>  $cards  Ordenadas por hora de inicio.
     * @return Collection<int, array<string, mixed>>
     */
    public static function inLanes(Collection $cards): Collection
    {
        $placed = [];
        $group = [];
        $laneEnds = [];
        $groupEnd = -1;

        $close = function () use (&$placed, &$group, &$laneEnds) {
            foreach ($group as $card) {
                $placed[] = [...$card, 'lanes' => count($laneEnds)];
            }
            $group = [];
            $laneEnds = [];
        };

        foreach ($cards as $card) {
            if ($card['start'] >= $groupEnd) {
                $close();
            }

            $lane = collect($laneEnds)->search(fn (int $end) => $end <= $card['start']);
            $lane = $lane === false ? count($laneEnds) : $lane;
            $laneEnds[$lane] = $card['end'];
            $groupEnd = max($groupEnd, $card['end']);
            $group[] = [...$card, 'lane' => $lane];
        }

        $close();

        return collect($placed);
    }

    /**
     * El bloqueo que se cruza con la cita, si hay uno.
     *
     * @param  Collection<int, ScheduleBlock>  $blocks
     */
    private static function blockOver(Appointment $appointment, Collection $blocks): ?ScheduleBlock
    {
        return $blocks->first(fn (ScheduleBlock $block) => $block->starts_at->lt($appointment->ends_at) && $block->ends_at->gt($appointment->starts_at));
    }

    /** La cita del panel, cargada una sola vez por petición. */
    private function panelAppointment(mixed $id): ?Appointment
    {
        $id = (int) $id;

        if (! array_key_exists($id, $this->panelAppointments)) {
            $this->panelAppointments[$id] = Appointment::query()
                ->with(['patient.account', 'patient.medicalBackground', 'treatment', 'doctor'])
                ->find($id);
        }

        return $this->panelAppointments[$id];
    }

    /**
     * Lo que muestra el panel. El saldo y lo que hay que cobrar solo para quien maneja la caja;
     * las alertas médicas solo para quien ve lo clínico.
     *
     * @return array<string, mixed>
     */
    private function panelData(Appointment $appointment): array
    {
        /** @var User $user */
        $user = auth()->user();
        $seesMoney = $user->can('viewAny', Charge::class);
        $balance = $seesMoney ? $appointment->patient->balance() : null;
        $toCharge = $seesMoney && in_array($appointment->status, [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::InProgress], true)
            ? app(BillingService::class)->estimateFor($appointment)
            : null;

        $clinical = $user->canSeeClinical();

        return [
            'appointment' => $appointment,
            'unclosed' => self::isUnclosed($appointment),
            ...self::panelBlocks($appointment, $clinical),
            'phone' => $appointment->patient->account ? Phone::display($appointment->patient->account->phone) : null,
            'phoneLink' => $appointment->patient->account ? 'tel:'.Phone::normalize($appointment->patient->account->phone) : null,
            'balance' => $balance,
            'toCharge' => $toCharge,
            'alerts' => $clinical ? ClinicalAlerts::for($appointment->patient) : null,
            'alertsSevere' => $clinical && ClinicalAlerts::isSevere($appointment->patient),
            'patientUrl' => PatientResource::getUrl('view', ['record' => $appointment->patient]),
            'appointmentUrl' => AppointmentResource::getUrl('view', ['record' => $appointment]),
            'series' => $appointment->seriesPosition(),
            // Si es una sesión de su plan: la barra de sus sesiones y el paso que toca.
            'sessions' => self::sessionsOf($appointment),
            'block' => $appointment->status->isChangeable() && ! $appointment->ends_at->isPast()
                ? self::blockOver($appointment, ScheduleBlock::query()->affecting($appointment->doctor, $appointment->starts_at, $appointment->ends_at)->get())
                : null,
        ];
    }

    /**
     * La barra de las sesiones del procedimiento del plan que es esta cita: las hechas, esta y las que faltan.
     *
     * @return array{segments: list<'done'|'current'|'todo'>, label: string, step: string|null}|null
     */
    private static function sessionsOf(Appointment $appointment): ?array
    {
        /** @var TreatmentPlanItem|null $item */
        $item = $appointment->planItem;
        /** @var AppointmentStatus $status */
        $status = $appointment->status;

        return in_array($status, AppointmentStatus::missed(), true) ? null : PlanBar::forVisit($item, attended: $status === AppointmentStatus::Completed);
    }

    /**
     * Lo nuevo del panel por bloques: el estado con sus minutos, las iniciales y el documento del paciente, cuánto
     * dura la cita y, solo para quien atiende, si hay antecedentes (y si dicen algo) y el consentimiento cuando el
     * tratamiento lo pide.
     *
     * @return array{state: array{label: string, color: string, long: bool}, initials: string, document: string|null, length: string, isToday: bool, health: array{background: string, url: string, consent: bool|null}|null}
     */
    private static function panelBlocks(Appointment $appointment, bool $clinical): array
    {
        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        /** @var CarbonInterface $endsAt */
        $endsAt = $appointment->ends_at;
        /** @var DocumentType|null $documentType */
        $documentType = $patient->document_type;

        return [
            'state' => self::liveState($appointment),
            // Nombre y apellido paterno: "María Quispe Huamán" es MQ.
            'initials' => mb_strtoupper(mb_substr(trim((string) $patient->first_name), 0, 1).mb_substr(trim((string) $patient->last_name), 0, 1)),
            'document' => $patient->document_number ? ($documentType?->getLabel() ?? 'Doc.').' '.$patient->document_number : null,
            'length' => self::duration((int) $startsAt->diffInMinutes($endsAt)),
            'isToday' => $startsAt->isToday(),
            'health' => $clinical ? [
                'background' => match (true) {
                    $patient->medicalBackground === null => 'missing',
                    ClinicalAlerts::for($patient) === [] => 'clear',
                    default => 'alerts',
                },
                'url' => PatientResource::getUrl('clinical', ['record' => $patient]),
                'consent' => app(ConsentService::class)->signedForVisit($appointment),
            ] : null,
        ];
    }

    /**
     * Los doctores activos y, además, quien ya no atiende pero todavía tiene citas por atender: esas citas no
     * pueden desaparecer de la agenda. A este último no se le ofrecen horarios nuevos.
     *
     * @return Collection<int, Doctor>
     */
    private function doctors(): Collection
    {
        return once(fn () => Doctor::query()
            ->where(fn (Builder $q) => $q->active()->orWhereHas('appointmentsToAttend'))
            ->with('treatments')
            ->when(! $this->managesAll(), fn (Builder $q) => $q->whereKey($this->ownDoctorId() ?? 0))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get());
    }

    /**
     * Rango de minutos a mostrar, en horas enteras: de la primera hora de atención (o cita) a la última.
     *
     * @param  list<array<string, mixed>>  $columns
     * @return array{0: int, 1: int}
     */
    private function visibleMinutes(array $columns): array
    {
        $edges = collect($columns)->flatMap(fn (array $c) => [
            ...array_map(fn (array $r) => [$r['start'], $r['end']], $c['working']),
            ...array_map(fn (array $a) => [$a['start'], $a['until']], $c['appointments']),
        ]);

        $from = (int) ($edges->min(fn (array $e) => $e[0]) ?? 8 * 60);
        $to = (int) ($edges->max(fn (array $e) => $e[1]) ?? 20 * 60);

        return [intdiv($from, 60) * 60, (int) ceil($to / 60) * 60];
    }

    /**
     * Doctor y hora donde se soltó la cita.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: Doctor|null, 1: CarbonImmutable|null}
     */
    private function target(array $arguments): array
    {
        [$doctorId, $date] = array_pad(explode('|', (string) ($arguments['column'] ?? '')), 2, null);
        $time = (string) ($arguments['time'] ?? '');

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) || ! preg_match('/^\d{2}:\d{2}$/', $time)) {
            return [null, null];
        }

        // En la semana de todo el consultorio la columna es el día: la cita sigue con su doctor.
        $doctorId = (int) $doctorId ?: Appointment::query()->whereKey($arguments['id'] ?? null)->value('doctor_id');

        return [
            $this->doctors()->firstWhere('id', (int) $doctorId),
            CarbonImmutable::parse("{$date} {$time}"),
        ];
    }

    private function minuteOf(\DateTimeInterface $time): int
    {
        return (int) $time->format('G') * 60 + (int) $time->format('i');
    }

    private function day(): CarbonImmutable
    {
        return $this->safeDate($this->date);
    }

    private function weekStart(): CarbonImmutable
    {
        return $this->day()->startOfWeek(CarbonImmutable::MONDAY);
    }

    private function safeDate(?string $date): CarbonImmutable
    {
        return self::isUsableDate($date) ? CarbonImmutable::parse($date)->startOfDay() : CarbonImmutable::today();
    }

    /** Una fecha entera y de estos tiempos: no "2026-02-31" ni el año 2 de una fecha a medio escribir. */
    private static function isUsableDate(?string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[1] >= 2000
            && (int) $parts[1] <= 2100;
    }

    private function managesAll(): bool
    {
        /** @var User $user */
        $user = auth()->user();

        return $user->managesAllAgendas();
    }

    private function ownDoctorId(): ?int
    {
        /** @var User $user */
        $user = auth()->user();

        return $user->doctorId();
    }
}
