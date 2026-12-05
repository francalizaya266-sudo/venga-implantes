<?php

namespace App\Services\Web;

use App\Enums\PlanPaymentMode;
use App\Enums\TreatmentPlanStatus;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\TreatmentPlan;
use App\Services\Clinical\TreatmentPlanService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * El presupuesto que abre su enlace de WhatsApp, como lo lee el paciente: sus opciones (o la única), lo que incluye
 * cada una con su precio, cuánto dura, sus sesiones, cómo se puede pagar y hasta cuándo vale. Desde aquí no se
 * acepta ni se firma: eso se hace en el consultorio. Que lo abrió queda anotado para el seguimiento.
 */
class PlanLink
{
    public function __construct(private readonly TreatmentPlanService $plans) {}

    /**
     * Lo que muestra la página del enlace.
     *
     * @return array{title: string, plan: array{who: string, doctor: string|null, date: string, state: string, state_text: string, options: list<array<string, mixed>>}}
     */
    public function page(TreatmentPlan $plan): array
    {
        $plan->loadMissing(['patient', 'doctor', 'options']);
        /** @var Patient $patient */
        $patient = $plan->patient;
        /** @var Doctor|null $doctor */
        $doctor = $plan->doctor;
        $shown = $this->shown($plan);
        [$state, $text] = $this->state($shown);

        return [
            'title' => 'Hola, '.$patient->first_name,
            'plan' => [
                'who' => $patient->full_name,
                'doctor' => $doctor?->name,
                'date' => ($plan->proposed_at ?? $plan->created_at)->translatedFormat('j \d\e F \d\e Y'),
                'state' => $state,
                'state_text' => $text,
                'options' => $shown->map(fn (TreatmentPlan $option) => $this->option($option, $shown->count() > 1))->values()->all(),
            ],
        ];
    }

    /**
     * El paciente abrió el enlace: queda la primera y la última vez en el presupuesto y en sus otras opciones (las
     * vio juntas). No pasa por el historial de cambios ni cambia la fecha de modificación: no es un cambio.
     */
    public function markViewed(TreatmentPlan $plan): void
    {
        $now = now();
        $ids = $plan->option_group !== null ? $plan->options()->pluck('id')->all() : [$plan->getKey()];

        TreatmentPlan::query()->whereKey($ids)->whereNull('viewed_at')->toBase()->update(['viewed_at' => $now]);
        TreatmentPlan::query()->whereKey($ids)->toBase()->update(['last_viewed_at' => $now]);
    }

    /**
     * Lo que se le muestra: sus opciones mientras elige; si ya eligió una, esa; si no tiene opciones, el presupuesto
     * (o, si se cerró la opción del enlace, la que sigue en pie).
     *
     * @return Collection<int, TreatmentPlan>
     */
    private function shown(TreatmentPlan $plan): Collection
    {
        $options = $plan->optionsToChooseFrom();
        $chosen = $plan->options->first(fn (TreatmentPlan $option) => $option->isChosen());
        $standing = $plan->hasStatus(TreatmentPlanStatus::Cancelled)
            ? $plan->options->first(fn (TreatmentPlan $option) => $option->hasStatus(...TreatmentPlan::CHOOSABLE_STATUSES))
            : null;
        $shown = $options->isNotEmpty() ? $options : collect([$chosen ?? $standing ?? $plan]);
        EloquentCollection::make($shown->all())->loadMissing(['options', 'items.package', 'items.treatment', 'installments']);

        return $shown;
    }

    /**
     * Cómo está: "open" (vale hasta tal día), "expired" (su precio venció), "accepted" (ya lo aceptó) o "closed".
     *
     * @param  Collection<int, TreatmentPlan>  $shown
     * @return array{0: string, 1: string}
     */
    private function state(Collection $shown): array
    {
        /** @var TreatmentPlan $first */
        $first = $shown->first();
        $chosen = $shown->first(fn (TreatmentPlan $option) => $option->isChosen());
        $until = $first->validUntil();

        return match (true) {
            $chosen !== null => ['accepted', $chosen->accepted_at ? 'Lo aceptaste el '.CarbonImmutable::parse($chosen->accepted_at)->translatedFormat('j \d\e F').'.' : 'Tu tratamiento ya está en marcha.'],
            $first->hasStatus(TreatmentPlanStatus::Cancelled) => ['closed', 'Este presupuesto se cerró. Si quieres retomarlo, escríbenos y lo vemos.'],
            $until !== null && $until->copy()->endOfDay()->isPast() => ['expired', 'Su precio venció el '.$until->translatedFormat('j \d\e F').'. Escríbenos y te lo actualizamos.'],
            default => ['open', $until ? 'Vale hasta el '.$until->translatedFormat('j \d\e F').'.' : 'Es un presupuesto referencial.'],
        };
    }

    /**
     * Una opción: su nombre, su total, cuánto dura y sus sesiones, lo que incluye con su precio, cómo se paga y si ya
     * la firmó (entonces la forma de pago es la que eligió). Un presupuesto sin otras opciones se llama como se le
     * puso (o "Plan de tratamiento"), no como su procedimiento más caro.
     *
     * @return array{name: string, total: string, facts: string, lines: list<array{label: string, price: string, includes: list<string>}>, payment: list<string>, signed: bool}
     */
    private function option(TreatmentPlan $option, bool $several): array
    {
        $sessions = $option->sessionsCount();

        return [
            'name' => $several ? $option->optionName() : ($option->title ?: TreatmentPlan::DEFAULT_TITLE),
            'total' => Money::format($option->total()),
            'facts' => collect([$option->duration, $sessions === 1 ? '1 sesión' : $sessions.' sesiones'])->filter()->implode(' · '),
            'lines' => $this->plans->patientLines($option)
                ->map(fn (array $line) => ['label' => $line['label'], 'price' => Money::format($line['price']), 'includes' => $line['includes']])
                ->values()
                ->all(),
            'payment' => $this->payment($option),
            'signed' => $option->accepted_at !== null,
        ];
    }

    /**
     * Cómo se paga: la forma que firmó; si no firma todavía, las del paquete (con su inicial y sus cuotas) o, sin
     * paquete, las que puede elegir al firmar.
     *
     * @return list<string>
     */
    private function payment(TreatmentPlan $option): array
    {
        if ($option->accepted_at !== null) {
            return [$this->plans->paymentText($option)];
        }

        $package = $this->plans->paymentOptions($option);

        return $package !== []
            ? $package
            : array_map(fn (PlanPaymentMode $mode) => $mode->forPatient(), TreatmentPlanService::paymentModes($option));
    }
}
