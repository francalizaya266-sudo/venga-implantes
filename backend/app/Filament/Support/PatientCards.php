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

        return array_values(array_filter([
            self::plan($patient, $user, $step),
            $user->can('viewAny', Charge::class) ? self::balance($patient, $insights, $withActions && $user->can('create', Payment::class)) : null,
            self::nextVisit($patient),
            self::lastVisit($patient, $insights, $step),
        ]));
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

    /** @return Card */
    private static function nextVisit(Patient $patient): array
    {
        $upcoming = AppointmentResource::getEloquentQuery()
            ->whereBelongsTo($patient)
            ->where('ends_at', '>', now())
            ->whereIn('status', AppointmentStatus::changeable());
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
            'detail' => collect([$item?->label() ?? $treatment?->name, $sessions['label'] ?? null, $sessions['step'] ?? null, self::later($upcoming->count() - 1)])->filter()->implode(' · '),
            'link' => self::link('Ver cita', AppointmentResource::getUrl('view', ['record' => $next])),
        ];
    }

    /**
     * Su última atención: cuándo y a qué vino; si ya le toca control, se dice y se agenda.
     *
     * @return Card
     */
    private static function lastVisit(Patient $patient, PatientInsights $insights, ?string $step): array
    {
        /** @var Appointment|null $last */
        $last = $patient->appointments()->where('status', AppointmentStatus::Completed)->with('treatment')->latest('starts_at')->first();
        /** @var Treatment|null $treatment */
        $treatment = $last?->treatment;
        // La fecha es la de su ficha (la misma que dice "Última visita"); la cita dice a qué vino.
        /** @var CarbonInterface|null $date */
        $date = $patient->last_visit_at ?? $last?->starts_at;

        if ($date === null) {
            return self::card('last', 'Última atención', 'heroicon-m-clock', 'Aún no viene', 'gray');
        }

        // Si el siguiente paso ya es su control, no se repite.
        $checkup = $step === 'checkup' ? null : $insights->checkup($patient);
        $due = $checkup !== null && $checkup['due'];

        return [
            ...self::card('last', 'Última atención', 'heroicon-m-clock', ucfirst($date->translatedFormat('j \d\e F')), 'gray'),
            'detail' => collect([$treatment?->name, $date->diffForHumans()])->filter()->implode(' · '),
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
