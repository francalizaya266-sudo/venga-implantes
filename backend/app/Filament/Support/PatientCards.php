<?php

namespace App\Filament\Support;

use App\Enums\AppointmentStatus;
use App\Enums\PlanItemStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\TreatmentPlans\TreatmentPlanResource;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\Patients\PatientInsights;
use App\Support\Money;
use App\Support\PlanBar;
use App\Support\TreatmentSteps;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * La ficha en tarjetas, bajo la alerta médica: cómo va su plan con su barra de avance, el saldo en grande con
 * "Cobrar", su próxima cita y su última atención. Cada tarjeta dice lo suyo en una línea grande y lleva a donde se
 * resuelve. Lo demás (laboratorio, faltas, cumpleaños) sigue en etiquetas en el resumen.
 *
 * @phpstan-type CardLink array{label: string, url: string|null, action: string|null, primary: bool}
 * @phpstan-type Card array{key: string, title: string, icon: string, value: string, tone: string, bar: list<'done'|'current'|'todo'>|null, detail: string|null, note: string|null, link: CardLink|null}
 */
final class PatientCards
{
    /**
     * @param  bool  $withActions  La página tiene la ventana de cobrar (la ficha): "Cobrar" la abre ahí mismo.
     * @param  string|null  $step  El siguiente paso que ya se muestra arriba (PatientSummary): lo que dice no se repite.
     * @return list<Card>
     */
    public static function for(Patient $patient, User $user, bool $withActions = false, ?string $step = null): array
    {
        $insights = app(PatientInsights::class);
        $here = self::inCourse($patient);

        return array_values(array_filter([
            self::plan($patient, $user, $step),
            $user->can('viewAny', Charge::class) ? self::balance($patient, $insights, $withActions && $user->can('create', Payment::class)) : null,
            self::nextVisit($patient, $user, $here),
            self::lastVisit($patient, $insights, $step, $here),
        ]));
    }

    /** La cita de hoy en curso: llegó y está en sala, o ya pasó con el doctor. */
    private static function inCourse(Patient $patient): ?Appointment
    {
        return Appointment::query()->whereBelongsTo($patient)->inCourse()->with(['treatment', 'planItem'])->orderBy('starts_at')->first();
    }

    /**
     * Su plan aceptado: cuántos procedimientos van hechos, uno por tramo en la barra, y en qué está. Sin plan, el
     * presupuesto que no respondió; sin nada de eso, no hay tarjeta.
     *
     * @return Card|null
     */
    private static function plan(Patient $patient, User $user, ?string $step): ?array
    {
        $patients = Patient::query()->whereKey($patient->getKey());
        /** @var TreatmentPlan|null $plan */
        $plan = $patient->treatmentPlans()->whereIn('status', TreatmentPlan::ACCEPTED_STATUSES)->oldest('id')->first();

        if ($plan === null) {
            return $step !== 'plan_answer' && (clone $patients)->withPlanAwaitingAnswer()->exists()
                ? self::card('plan', 'Plan de tratamiento', 'heroicon-m-clipboard-document-list', 'Presupuesto sin respuesta', 'warning')
                : null;
        }

        $items = TreatmentPlanItem::query()
            ->whereBelongsTo($plan, 'plan')
            ->whereNot('status', PlanItemStatus::Cancelled)
            ->with('treatment')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $done = $items->reject(fn (TreatmentPlanItem $item) => $item->isOpen())->count();
        $unscheduled = $step !== 'schedule' && (clone $patients)->withUnscheduledPlan()->exists();

        return [
            ...self::card('plan', 'Plan de tratamiento', 'heroicon-m-clipboard-document-list', "{$done} de {$items->count()} hechos", $done === $items->count() ? 'success' : 'gray'),
            'bar' => PlanBar::forPlan($items),
            'detail' => self::workingOn($items, withTooth: $user->canSeeClinical()),
            'note' => $unscheduled ? 'Falta agendar lo que sigue' : null,
            'link' => match (true) {
                $unscheduled => self::link('Agendar', AppointmentResource::newUrl(['patient' => $patient->getKey()]), primary: true),
                $user->can('viewBudget', $plan) => self::link('Ver plan', TreatmentPlanResource::getUrl('view', ['record' => $plan])),
                default => null,
            },
        ];
    }

    /**
     * En qué está su plan: el procedimiento empezado, con su paso o sus sesiones ("En curso: Implante · pieza 36,
     * paso 3 de 6: El hueso lo abraza"), o el primero por hacer. La pieza, solo para quien atiende.
     *
     * @param  Collection<int, TreatmentPlanItem>  $items
     */
    private static function workingOn(Collection $items, bool $withTooth): ?string
    {
        $started = $items->first(fn (TreatmentPlanItem $item) => $item->isOpen() && (int) $item->sessions_done > 0);

        if ($started === null) {
            $next = $items->first(fn (TreatmentPlanItem $item) => $item->isOpen());

            return $next ? 'Sigue: '.$next->label($withTooth) : null;
        }

        $kind = TreatmentSteps::kindOf($started);

        if ($kind === null) {
            return 'En curso: '.$started->label($withTooth).', '.$started->sessions_done.' de '.$started->sessions_planned.' sesiones';
        }

        $steps = TreatmentSteps::for($kind);
        $current = TreatmentSteps::currentStep($kind, $started);

        return 'En curso: '.$started->label($withTooth).', paso '.$current.' de '.count($steps).': '.$steps[$current - 1]['title'];
    }

    /**
     * El saldo en grande: lo que debe en rojo con "Cobrar", al día en verde o lo que tiene a favor con "Devolver".
     *
     * @return Card
     */
    private static function balance(Patient $patient, PatientInsights $insights, bool $canCollect): array
    {
        $balance = $patient->balance();
        $late = $balance > 0 ? $insights->lateInstallments($patient) : null;

        return [
            ...self::card('balance', 'Saldo', 'heroicon-m-banknotes', Money::balance($balance), match (true) {
                $balance > 0 => 'danger',
                $balance < 0 => 'info',
                default => 'success',
            }),
            'note' => $late ? 'Cuota vencida el '.$late['since']->translatedFormat('j \d\e F') : null,
            'link' => match (true) {
                ! $canCollect || $balance == 0 => null,
                $balance > 0 => self::action('Cobrar', 'collectPayment', primary: true),
                default => self::action('Devolver', 'refund'),
            },
        ];
    }

    /**
     * Su próxima cita. Si está en el consultorio ahora, eso: decir "Sin cita" con la paciente sentada en sala confundía.
     *
     * @return Card
     */
    private static function nextVisit(Patient $patient, User $user, ?Appointment $here): array
    {
        $upcoming = AppointmentResource::getEloquentQuery()
            ->whereBelongsTo($patient)
            ->where('ends_at', '>', now())
            ->whereIn('status', AppointmentStatus::changeable());

        if ($here !== null) {
            return self::visitInCourse($here, $user, $upcoming->count());
        }

        /** @var Appointment|null $next */
        $next = (clone $upcoming)
            ->with(['treatment', 'planItem'])
            ->orderBy('starts_at')
            ->first();

        if ($next === null) {
            return [
                ...self::card('next', 'Próxima cita', 'heroicon-m-calendar-days', 'Sin cita', 'gray'),
                'link' => self::link('Agendar', AppointmentResource::newUrl(['patient' => $patient->getKey()])),
            ];
        }

        /** @var TreatmentPlanItem|null $item */
        $item = $next->planItem;
        /** @var Treatment|null $treatment */
        $treatment = $next->treatment;
        /** @var CarbonInterface $startsAt */
        $startsAt = $next->starts_at;
        // Si es una sesión de su plan, la barra de sus sesiones y el paso que toca ("Sesión 2 de 3 · Pilar").
        $sessions = PlanBar::forVisit($item);

        return [
            ...self::card('next', 'Próxima cita', 'heroicon-m-calendar-days', self::day($startsAt).' · '.$startsAt->format('H:i'), 'info'),
            'bar' => $sessions['segments'] ?? null,
            // La pieza, solo para quien ve la historia clínica (Ley 29733): recepción ve el procedimiento.
            'detail' => collect([$item?->label($user->canSeeClinical()) ?? $treatment?->name, $sessions['label'] ?? null, $sessions['step'] ?? null, self::later($upcoming->count() - 1)])->filter()->implode(' · '),
            'link' => self::link('Ver cita', AppointmentResource::getUrl('view', ['record' => $next])),
        ];
    }

    /**
     * "En sala" o "En atención" desde qué hora, a qué vino y si tiene más citas después.
     *
     * @return Card
     */
    private static function visitInCourse(Appointment $visit, User $user, int $later): array
    {
        /** @var AppointmentStatus $status */
        $status = $visit->status;
        $withDoctor = $status === AppointmentStatus::InProgress;
        /** @var CarbonInterface $since */
        $since = ($withDoctor ? $visit->started_at : $visit->checked_in_at) ?? $visit->starts_at;
        /** @var TreatmentPlanItem|null $item */
        $item = $visit->planItem;
        /** @var Treatment|null $treatment */
        $treatment = $visit->treatment;

        return [
            ...self::card('next', 'Su cita de hoy', 'heroicon-m-calendar-days', $withDoctor ? 'En atención' : 'En sala', 'success'),
            'detail' => collect([($withDoctor ? 'Desde las ' : 'Llegó a las ').$since->format('H:i'), $item?->label($user->canSeeClinical()) ?? $treatment?->name, self::later($later)])->filter()->implode(' · '),
            'link' => $user->can('view', $visit) ? self::link('Ver cita', AppointmentResource::getUrl('view', ['record' => $visit])) : null,
        ];
    }

    /**
     * Su última atención: cuándo y a qué vino; si ya le toca control, se dice y se agenda. Si es su primera vez y
     * está en el consultorio ahora, eso, en vez de "Aún no viene".
     *
     * @return Card
     */
    private static function lastVisit(Patient $patient, PatientInsights $insights, ?string $step, ?Appointment $here): array
    {
        /** @var Appointment|null $last */
        $last = $patient->appointments()->where('status', AppointmentStatus::Completed)->with('treatment')->latest('starts_at')->first();
        /** @var Treatment|null $treatment */
        $treatment = $last?->treatment;
        // La fecha es la de su ficha (la misma que dice "Última visita"); la cita dice a qué vino.
        /** @var CarbonInterface|null $date */
        $date = $patient->last_visit_at ?? $last?->starts_at;

        if ($date === null) {
            return self::card('last', 'Última atención', 'heroicon-m-clock', $here !== null ? 'Primera visita' : 'Aún no viene', 'gray');
        }

        // Si el siguiente paso ya es su control, no se repite.
        $checkup = $step === 'checkup' ? null : $insights->checkup($patient);
        $due = $checkup !== null && $checkup['due'];
        // La de hoy dice "Hoy": si se atendió antes de su hora, contar desde la hora de la cita decía "en 20 minutos".
        $today = $date->isToday();

        return [
            ...self::card('last', 'Última atención', 'heroicon-m-clock', $today ? 'Hoy' : ucfirst($date->translatedFormat('j \d\e F')), 'gray'),
            'detail' => collect([$treatment?->name, $today ? null : $date->diffForHumans()])->filter()->implode(' · '),
            'note' => $due ? 'Le toca su '.$checkup['kind']->checkupLabel() : null,
            'link' => $due ? self::link('Agendar', AppointmentResource::newUrl(['patient' => $patient->getKey()])) : null,
        ];
    }

    /** "y 2 citas más" después de la próxima: están todas en su actividad y en la pestaña Citas de su historia. */
    private static function later(int $count): ?string
    {
        return match (true) {
            $count < 1 => null,
            $count === 1 => 'y 1 cita más',
            default => 'y '.$count.' citas más',
        };
    }

    /** "Hoy", "Mañana" o "Lun. 7 dic.": el día de una cita en el panel (también en la ficha de cada pieza del odontograma). */
    public static function day(CarbonInterface $date): string
    {
        return match (true) {
            $date->isToday() => 'Hoy',
            $date->isTomorrow() => 'Mañana',
            default => ucfirst($date->translatedFormat('D j M')),
        };
    }

    /** @return Card */
    private static function card(string $key, string $title, string $icon, string $value, string $tone): array
    {
        return ['key' => $key, 'title' => $title, 'icon' => $icon, 'value' => $value, 'tone' => $tone, 'bar' => null, 'detail' => null, 'note' => null, 'link' => null];
    }

    /** @return CardLink */
    private static function link(string $label, string $url, bool $primary = false): array
    {
        return ['label' => $label, 'url' => $url, 'action' => null, 'primary' => $primary];
    }

    /** @return CardLink */
    private static function action(string $label, string $action, bool $primary = false): array
    {
        return ['label' => $label, 'url' => null, 'action' => $action, 'primary' => $primary];
    }
}
