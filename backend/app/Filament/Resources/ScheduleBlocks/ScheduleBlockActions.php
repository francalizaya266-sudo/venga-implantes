<?php

namespace App\Filament\Resources\ScheduleBlocks;

use App\Filament\Resources\ScheduleBlocks\Pages\ManageScheduleBlocks;
use App\Filament\Resources\WhatsappMessages\WhatsappMessageResource;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\ScheduleBlock;
use App\Models\Treatment;
use App\Models\User;
use App\Services\Agenda\BlockNotices;
use App\Services\Agenda\BlockScheduler;
use App\Services\Agenda\HolidayCalendar;
use App\Support\Dates;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

/** Bloquear un horario (uno suelto o repetido cada semana) y cargar los feriados del año, desde "Bloqueos" o desde la agenda. */
final class ScheduleBlockActions
{
    /**
     * "Bloquear horario": la misma ventana en la lista de bloqueos y en la agenda, donde llega con el día que se mira.
     * Si quedan citas dentro, se dice cuáles: el bloqueo no las mueve.
     *
     * @param  (Closure(): array<string, mixed>)|null  $with  Lo que llega puesto desde la agenda (el día, el doctor).
     */
    public static function add(string $name = 'create', ?Closure $with = null): CreateAction
    {
        return CreateAction::make($name)
            ->model(ScheduleBlock::class)
            ->label('Bloquear horario')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->modalHeading('Bloquear horario')
            ->modalDescription('La agenda y la web dejan de ofrecer ese horario. Las citas que ya estaban ahí no se mueven solas: se te avisa cuáles son.')
            ->modalSubmitActionLabel('Bloquear')
            ->modalWidth(Width::TwoExtraLarge)
            ->visible(fn () => auth()->user()->can('create', ScheduleBlock::class))
            ->schema(fn (Schema $schema) => ScheduleBlockResource::form($schema))
            ->fillForm(fn () => ScheduleBlockResource::defaults($with ? $with() : []))
            ->createAnother(false)
            ->using(function (array $data): ScheduleBlock {
                /** @var User $user */
                $user = auth()->user();

                $blocks = app(BlockScheduler::class)->create(
                    $user,
                    ManageScheduleBlocks::forOwnAgenda(ScheduleBlockResource::toAttributes($data)),
                    (int) ($data['repeat_weeks'] ?? 1),
                );

                ManageScheduleBlocks::warnAboutAppointments(...$blocks->all());

                return $blocks->first();
            })
            ->successNotificationTitle(fn (array $data) => (int) ($data['repeat_weeks'] ?? 1) > 1
                ? 'Horario bloqueado en '.(int) $data['repeat_weeks'].' semanas'
                : 'Horario bloqueado');
    }

    /**
     * "Cargar feriados": los del año, de una vez, como días completos para todo el consultorio. Se marcan los que
     * el consultorio no atiende; los que ya pasaron o ya están bloqueados no aparecen.
     */
    public static function loadHolidays(): Action
    {
        return Action::make('loadHolidays')
            ->label('Cargar feriados')
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->modalHeading('Cargar los feriados del año')
            ->modalDescription('Marca los feriados en que el consultorio no atiende. Cada uno queda como un bloqueo de día completo para todos los doctores; si después deciden atender ese día, se borra su bloqueo.')
            ->modalSubmitActionLabel('Bloquear esos días')
            ->modalWidth(Width::TwoExtraLarge)
            ->visible(fn () => auth()->user()->managesAllAgendas())
            ->fillForm(function (): array {
                // En diciembre ya casi no quedan: se propone el año que viene.
                $year = app(BlockScheduler::class)->pendingHolidays(today()->year) === [] ? today()->year + 1 : today()->year;

                return ['year' => $year, 'days' => array_keys(app(BlockScheduler::class)->pendingHolidays($year))];
            })
            ->schema([
                Select::make('year')
                    ->label('Año')
                    ->options([today()->year => (string) today()->year, today()->year + 1 => (string) (today()->year + 1)])
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('days', array_keys(app(BlockScheduler::class)->pendingHolidays((int) $state)))),
                CheckboxList::make('days')
                    ->label('Feriados en que no se atiende')
                    ->options(fn (Get $get) => collect(app(BlockScheduler::class)->pendingHolidays((int) $get('year')))
                        ->map(fn (string $name, string $date) => ucfirst(CarbonImmutable::parse($date)->translatedFormat('l j \d\e F')).' · '.$name)
                        ->all())
                    ->columns(2)
                    ->bulkToggleable()
                    ->required()
                    ->validationMessages(['required' => 'Marca al menos un feriado.'])
                    ->visible(fn (Get $get) => app(BlockScheduler::class)->pendingHolidays((int) $get('year')) !== []),
                Text::make(fn (Get $get) => 'Los feriados que quedan de '.$get('year').' ya están bloqueados.')
                    ->visible(fn (Get $get) => app(BlockScheduler::class)->pendingHolidays((int) $get('year')) === []),
                // De dónde sale la lista, sin el nombre del servicio (Nager.Date): al día por internet, o solo la del
                // sistema si la consulta no respondió.
                Text::make(fn (Get $get) => app(HolidayCalendar::class)->includesNagerDate((int) $get('year'))
                    ? 'Lista de feriados nacionales al día: se acaba de consultar por internet.'
                    : 'No se pudo consultar la lista por internet: estos son los feriados que el sistema ya conoce. Revisa si este año se agregó alguno por ley.'),
            ])
            ->action(function (array $data): void {
                /** @var User $user */
                $user = auth()->user();
                $blocks = app(BlockScheduler::class)->loadHolidays($user, $data['days'] ?? []);

                Notification::make()
                    ->success()
                    ->title(match ($blocks->count()) {
                        0 => 'No había feriados por cargar',
                        1 => '1 feriado bloqueado',
                        default => $blocks->count().' feriados bloqueados',
                    })
                    ->body($blocks->isEmpty() ? null : 'La agenda y la web ya no ofrecen esos días.')
                    ->send();

                ManageScheduleBlocks::warnAboutAppointments(...$blocks->all());
            });
    }

    /**
     * "Avisar a los pacientes": si el doctor no puede venir, a cada cita que quedó dentro del bloqueo le llega su enlace
     * para elegir otro horario, en vez de moverlas una por una. Se dice a quiénes, con el porqué listo para retocar;
     * a quien ya se le pidió no se le repite y a quien no tiene celular se le avisa aparte.
     */
    public static function notifyPatients(): Action
    {
        return Action::make('notifyPatients')
            ->label('Avisar a los pacientes')
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('warning')
            ->visible(fn (ScheduleBlock $record) => (int) $record->getAttribute('appointments_inside') > 0
                && auth()->user()->can('create', ScheduleBlock::class))
            ->modalHeading('Avisar a los pacientes')
            ->modalDescription('A cada uno le llega por WhatsApp su enlace para elegir otro horario, aunque falte menos de un día. Mientras no elija, su cita sigue en la agenda marcada dentro del bloqueo, y no se le manda el recordatorio.')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Preparar los avisos')
            ->fillForm(fn (ScheduleBlock $record) => ['reason' => BlockNotices::reason($record)])
            ->schema(fn (ScheduleBlock $record) => [
                Text::make(self::whoIsInside(self::inside($record))),
                Textarea::make('reason')
                    ->label('Por qué no se atiende')
                    ->helperText('Va al comienzo del mensaje, antes de su cita y del enlace para elegir otro horario.')
                    ->rows(2)
                    ->required()
                    ->maxLength(300),
            ])
            ->action(function (ScheduleBlock $record, array $data): void {
                $toAsk = self::inside($record)->reject(fn (Appointment $appointment) => BlockNotices::alreadyAsked($appointment));
                $result = app(BlockNotices::class)->notify($toAsk, (string) $data['reason']);

                self::notified($result['queued'], $result['without_phone']);
            });
    }

    /** @return Collection<int, Appointment> Las citas por venir que siguen dentro del bloqueo, por hora. */
    private static function inside(ScheduleBlock $block): Collection
    {
        return ManageScheduleBlocks::appointmentsInside($block)
            ->with(['patient.account', 'doctor', 'treatment', 'campaign'])
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * Una línea por cita: quién, cuándo y a qué, y si ya se le pidió o no tiene celular.
     *
     * @param  Collection<int, Appointment>  $appointments
     */
    private static function whoIsInside(Collection $appointments): HtmlString
    {
        return new HtmlString('<ul class="block-notices">'.$appointments->map(function (Appointment $appointment): string {
            /** @var Patient $patient */
            $patient = $appointment->patient;
            /** @var Treatment $treatment */
            $treatment = $appointment->treatment;
            $note = match (true) {
                BlockNotices::alreadyAsked($appointment) => '<small>(ya se le pidió elegir otro)</small>',
                $patient->account === null => '<small class="is-warning">(sin celular: avísale tú)</small>',
                default => '',
            };

            return '<li><strong>'.e($patient->full_name).'</strong> · '.e(Dates::shortDayAndTime($appointment->starts_at)).' · '.e($treatment->name).' '.$note.'</li>';
        })->implode('').'</ul>');
    }

    /**
     * Cuántos avisos quedaron listos y adónde ir a enviarlos; a quién hay que avisarle aparte.
     *
     * @param  list<string>  $withoutPhone
     */
    private static function notified(int $queued, array $withoutPhone): void
    {
        $sent = match (true) {
            $queued > 0 => 'Cada uno lleva su enlace para elegir otro horario. Quien elija, sale de este día solo y a recepción le llega el aviso.',
            $withoutPhone === [] => 'A todos ya se les había pedido elegir otro horario.',
            default => '',
        };
        $call = $withoutPhone === [] ? '' : 'Sin celular, '.(count($withoutPhone) === 1 ? 'avísale' : 'avísales').' tú a '.self::names($withoutPhone).'.';

        Notification::make()
            ->title(match ($queued) {
                0 => 'No se preparó ningún aviso',
                1 => '1 aviso listo en Avisos',
                default => "{$queued} avisos listos en Avisos",
            })
            ->body(trim($sent.' '.$call))
            ->status($withoutPhone === [] ? 'success' : 'warning')
            ->actions($queued > 0 ? [
                Action::make('send')->label('Ir a Avisos')->url(WhatsappMessageResource::getUrl('index')),
            ] : [])
            ->persistent()
            ->send();
    }

    /** @param  list<string>  $names  "Rosa Quispe", "Rosa Quispe y Luis Mamani", "Ana, Luis y Rosa". */
    private static function names(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' y '.end($names) : $names[0];
    }
}
