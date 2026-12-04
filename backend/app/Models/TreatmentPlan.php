<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Enums\PlanItemStatus;
use App\Enums\PlanPaymentMode;
use App\Enums\TreatmentPlanStatus;
use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/** Plan de tratamiento con costos (presupuesto informativo). */
#[Fillable(['patient_id', 'doctor_id', 'consultation_id', 'included_in_plan_id', 'campaign_id', 'option_group', 'title', 'duration', 'status', 'payment_mode', 'notes', 'proposed_at', 'accepted_at', 'completed_at'])]
class TreatmentPlan extends Model
{
    use Auditable, SoftDeletes;

    /** Planes que siguen vigentes: se pueden presentar, aceptar o trabajar. */
    public const OPEN_STATUSES = [TreatmentPlanStatus::Draft, TreatmentPlanStatus::Proposed, TreatmentPlanStatus::Accepted, TreatmentPlanStatus::InProgress];

    /** Planes que el paciente ya aceptó y se siguen trabajando. */
    public const ACCEPTED_STATUSES = [TreatmentPlanStatus::Accepted, TreatmentPlanStatus::InProgress];

    /** Días que se le da al paciente para pensar el presupuesto antes de volver a escribirle. */
    public const ANSWER_WAIT_DAYS = 7;

    /** El nombre con que empieza un plan: no dice cuál es cuál, así que entre opciones se nombra por lo que incluye. */
    public const DEFAULT_TITLE = 'Plan de tratamiento';

    /** Cuántas opciones puede tener un presupuesto: más no entran lado a lado en una hoja (ni el paciente las compara). */
    public const MAX_OPTIONS = 3;

    /** Las opciones entre las que el paciente todavía elige: las que aún no se aceptan ni se empiezan. */
    public const CHOOSABLE_STATUSES = [TreatmentPlanStatus::Draft, TreatmentPlanStatus::Proposed];

    protected function casts(): array
    {
        return [
            'status' => TreatmentPlanStatus::class,
            'payment_mode' => PlanPaymentMode::class,
            'proposed_at' => 'datetime',
            'viewed_at' => 'datetime',
            'last_viewed_at' => 'datetime',
            'accepted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Se presenta por varios caminos (enviarlo, imprimirlo, un 2x1): todos dejan la fecha.
        static::saving(function (TreatmentPlan $plan) {
            if ($plan->isDirty('status') && $plan->status === TreatmentPlanStatus::Proposed && $plan->proposed_at === null) {
                $plan->proposed_at = now();
            }
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    /** En un 2x1, el plan de quien paga; este plan no tiene costo. */
    public function includedIn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'included_in_plan_id')->withTrashed();
    }

    /** La campaña por la que vino, si el plan se armó con su paquete. */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class)->withTrashed();
    }

    /** En un 2x1, el plan de la otra persona, que va incluido en este. */
    public function companionPlans(): HasMany
    {
        return $this->hasMany(self::class, 'included_in_plan_id');
    }

    /**
     * Las opciones del mismo presupuesto, esta incluida, en el orden en que se armaron (implante, puente o
     * prótesis). Vacío si el presupuesto no tiene opciones.
     *
     * @return HasMany<TreatmentPlan, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(self::class, 'option_group', 'option_group')->orderBy('id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TreatmentPlanItem::class, 'treatment_plan_id')->orderBy('sort_order')->orderBy('id');
    }

    /** Cronograma de pagos: la inicial o el pago único, y las cuotas. */
    public function installments(): HasMany
    {
        return $this->hasMany(TreatmentPlanInstallment::class, 'treatment_plan_id')->orderBy('number')->chaperone('plan');
    }

    /** Cada vez que el paciente firmó: al aceptarlo y al aceptar lo que se agregó. */
    public function signatures(): HasMany
    {
        return $this->hasMany(TreatmentPlanSignature::class, 'treatment_plan_id')->orderBy('signed_at');
    }

    #[Scope]
    protected function open(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /**
     * Presupuestos presentados hace una semana o más sin que el paciente diga nada.
     * El de la otra persona de un 2x1 no cuenta: se le escribe a quien paga.
     * Un presupuesto con opciones cuenta una vez, con la primera: el paciente tiene que elegir una, no responder tres.
     *
     * @param  Builder<TreatmentPlan>  $query
     * @return Builder<TreatmentPlan>
     */
    #[Scope]
    protected function awaitingAnswer(Builder $query): Builder
    {
        return $query
            ->where('status', TreatmentPlanStatus::Proposed)
            ->whereNull('included_in_plan_id')
            ->where('proposed_at', '<=', now()->subDays(self::ANSWER_WAIT_DAYS))
            ->firstOfItsOptions();
    }

    /**
     * De un presupuesto con opciones, solo la primera de las que siguen presentadas.
     *
     * @param  Builder<TreatmentPlan>  $query
     * @return Builder<TreatmentPlan>
     */
    #[Scope]
    protected function firstOfItsOptions(Builder $query): Builder
    {
        $id = $query->qualifyColumn('id');

        return $query->whereDoesntHave('options', fn (Builder $earlier) => $earlier
            ->where('status', TreatmentPlanStatus::Proposed)
            ->whereColumn($earlier->qualifyColumn('id'), '<', $id));
    }

    /**
     * Planes aceptados con procedimientos por hacer y sin ninguna cita de hoy en adelante:
     * el paciente se quedó a medias. Quien vino hoy no cuenta, aunque su cita ya haya pasado.
     */
    #[Scope]
    protected function unscheduled(Builder $query): Builder
    {
        return $query
            ->whereIn('status', self::ACCEPTED_STATUSES)
            ->whereHas('items', fn (Builder $items) => $items->whereIn('status', TreatmentPlanItem::OPEN_STATUSES))
            ->whereDoesntHave('patient.appointments', fn (Builder $appointments) => $appointments
                ->where('starts_at', '>=', today())
                ->whereIn('status', AppointmentStatus::occupying()));
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /** Si está en alguno de estos estados. */
    public function hasStatus(TreatmentPlanStatus ...$statuses): bool
    {
        // La columna llega convertida a su caso; data_get lo lee sin suponer que es texto.
        $status = data_get($this, 'status');

        return $status instanceof TreatmentPlanStatus && in_array($status, $statuses, true);
    }

    /**
     * Lo que sigue en pie del plan: sin lo cancelado, en su orden.
     *
     * @return Collection<int, TreatmentPlanItem>
     */
    public function activeItems(): Collection
    {
        /** @var Collection<int, TreatmentPlanItem> $items */
        $items = $this->items;

        return $items->filter(fn (TreatmentPlanItem $item) => data_get($item, 'status') !== PlanItemStatus::Cancelled)->values();
    }

    /** El paciente ya lo eligió: lo aceptó, lo firmó o se empezó a trabajar. */
    public function isChosen(): bool
    {
        return $this->accepted_at !== null || $this->hasStatus(TreatmentPlanStatus::Accepted, TreatmentPlanStatus::InProgress, TreatmentPlanStatus::Completed);
    }

    /**
     * Las opciones entre las que el paciente todavía elige, esta incluida, en orden. Vacío si no tiene otra opción
     * vigente o si ya eligió una.
     *
     * @return Collection<int, TreatmentPlan>
     */
    public function pendingOptions(): Collection
    {
        if ($this->option_group === null) {
            return collect();
        }

        $options = $this->options;

        if ($options->contains(fn (TreatmentPlan $option) => $option->isChosen())) {
            return collect();
        }

        $pending = $options->filter(fn (TreatmentPlan $option) => $option->hasStatus(...self::CHOOSABLE_STATUSES))->values();

        return $pending->count() > 1 ? $pending : collect();
    }

    /** Vuelve a leer sus opciones: otra pudo cambiar (presentarse, firmarse) desde que se cargaron. */
    public function freshOptions(): static
    {
        return $this->setRelation('options', $this->option_group === null ? $this->newCollection() : $this->options()->get());
    }

    /**
     * Las opciones por elegir, listas para mostrarlas lado a lado: cada una con lo que incluye y sabiendo qué
     * número de opción es.
     *
     * @return Collection<int, TreatmentPlan>
     */
    public function optionsToChooseFrom(): Collection
    {
        $options = $this->pendingOptions();
        EloquentCollection::make($options->all())->loadMissing(['options', 'items.package', 'items.treatment', 'patient.account', 'doctor']);

        return $options;
    }

    /** Qué opción es (desde 1, en el orden en que se armaron), si el presupuesto tiene más de una. */
    public function optionNumber(): ?int
    {
        if ($this->option_group === null || $this->options->count() < 2) {
            return null;
        }

        $index = $this->options->search(fn (TreatmentPlan $option) => $option->is($this));

        return $index === false ? null : $index + 1;
    }

    /** "Opción 2 de 3", si el presupuesto tiene más de una. */
    public function optionLabel(): ?string
    {
        return ($number = $this->optionNumber()) ? 'Opción '.$number.' de '.$this->options->count() : null;
    }

    /** "Opción 2: Puente fijo", como se le nombra al paciente; sin opciones, solo su nombre. */
    public function optionName(): string
    {
        return ($number = $this->optionNumber()) ? 'Opción '.$number.': '.$this->optionTitle() : $this->optionTitle();
    }

    /**
     * El nombre de la opción para el paciente: el que se le puso o, si quedó el de siempre, lo que más pesa en su
     * precio ("Implante dental"), para que tres opciones no se llamen igual.
     */
    public function optionTitle(): string
    {
        if (filled($this->title) && $this->title !== self::DEFAULT_TITLE) {
            return $this->title;
        }

        $main = self::lines($this->activeItems(), withTooth: false)
            ->sortByDesc('price')
            ->first();

        return $main['label'] ?? self::DEFAULT_TITLE;
    }

    /**
     * Se le puede sumar otra opción: un presupuesto que el paciente todavía no acepta (no el de la otra persona
     * de un 2x1) y con menos de tres opciones por elegir.
     */
    public function takesAnotherOption(): bool
    {
        if ($this->included_in_plan_id !== null || $this->accepted_at !== null || ! $this->hasStatus(...self::CHOOSABLE_STATUSES)) {
            return false;
        }

        if ($this->option_group === null) {
            return true;
        }

        return ! $this->options->contains(fn (TreatmentPlan $option) => $option->isChosen())
            && $this->options->filter(fn (TreatmentPlan $option) => $option->hasStatus(...self::CHOOSABLE_STATUSES))->count() < self::MAX_OPTIONS;
    }

    /** Cuántas sesiones lleva lo que sigue en pie del plan. */
    public function sessionsCount(): int
    {
        return (int) $this->activeItems()->sum(fn (TreatmentPlanItem $item) => max(1, (int) $item->sessions_planned));
    }

    /**
     * Un presupuesto con opciones cuenta una vez: con la opción que eligió o, mientras no elige, con la primera.
     *
     * @param  Collection<int, TreatmentPlan>  $plans
     * @return Collection<int, TreatmentPlan>
     */
    public static function onePerChoice(Collection $plans): Collection
    {
        return $plans
            ->groupBy(fn (TreatmentPlan $plan) => $plan->option_group ?? 'plan-'.$plan->getKey())
            ->map(fn (Collection $options) => $options->first(fn (TreatmentPlan $option) => $option->isChosen()) ?? $options->sortBy(fn (TreatmentPlan $option) => $option->getKey())->first())
            ->values();
    }

    /**
     * Hasta cuándo vale el precio de un presupuesto que todavía no se acepta: los días de Ajustes desde que se
     * presentó (o desde hoy, si aún es borrador). Null una vez aceptado o cerrado: su precio ya quedó.
     */
    public function validUntil(): ?CarbonInterface
    {
        if (! in_array($this->status, [TreatmentPlanStatus::Draft, TreatmentPlanStatus::Proposed], true)) {
            return null;
        }

        return ($this->proposed_at ?? now())->copy()->addDays((int) Setting::get('plans.valid_days', 30))->startOfDay();
    }

    /**
     * Los diagnósticos de la atención donde se armó el plan, por pieza: lo que justifica cada procedimiento.
     *
     * @return array<string, list<string>> Pieza => diagnósticos
     */
    public function diagnosesByTooth(): array
    {
        $this->loadMissing('consultation.diagnoses.icd10Code');

        return ($this->consultation?->diagnoses ?? collect())
            ->filter(fn (ConsultationDiagnosis $diagnosis) => filled($diagnosis->tooth))
            ->groupBy(fn (ConsultationDiagnosis $diagnosis) => (string) $diagnosis->tooth)
            ->map(fn ($diagnoses) => $diagnoses->map(fn (ConsultationDiagnosis $diagnosis) => $diagnosis->icd10Code?->description ?? $diagnosis->description)->filter()->unique()->values()->all())
            ->all();
    }

    /** Total del presupuesto sin los procedimientos cancelados. */
    public function total(): float
    {
        return round($this->items
            ->reject(fn (TreatmentPlanItem $item) => $item->status === PlanItemStatus::Cancelled)
            ->sum(fn (TreatmentPlanItem $item) => $item->subtotal()), 2);
    }

    /**
     * "1 de 3 hechos · 1 en curso": cuántos procedimientos están terminados y cuántos ya se empezaron. Uno de varias
     * sesiones no cuenta como hecho hasta la última, pero se ve que ya se está trabajando. Con $items, solo de esos
     * (Mi cuenta cuenta lo que el paciente ya aceptó).
     *
     * @param  Collection<int, TreatmentPlanItem>|null  $items
     */
    public function progressText(?Collection $items = null): string
    {
        $items = ($items ?? $this->items)->where('status', '!=', PlanItemStatus::Cancelled);
        $started = $items->where('status', PlanItemStatus::InProgress)->count();

        return $items->where('status', PlanItemStatus::Done)->count().' de '.$items->count().' hechos'.($started > 0 ? " · {$started} en curso" : '');
    }

    /** Lo aceptado se paga con cronograma (pago único o cuotas), no sesión por sesión. */
    public function hasSchedule(): bool
    {
        return $this->payment_mode?->hasSchedule() ?? false;
    }

    /** Procedimientos agregados después de aceptar el plan, que el paciente todavía no firmó. */
    public function itemsToAccept(): Collection
    {
        return $this->items->filter(fn (TreatmentPlanItem $item) => $item->accepted_at === null && $item->status !== PlanItemStatus::Cancelled)->values();
    }

    /** El paquete con que se armó el plan: de él sale la forma de pago que se ofrece al firmar. */
    public function offeredPackage(): ?TreatmentPackage
    {
        if ($this->included_in_plan_id !== null) {
            return null;
        }

        $this->loadMissing('items.package');

        return $this->items->first(fn (TreatmentPlanItem $item) => $item->treatment_package_id !== null && $item->status !== PlanItemStatus::Cancelled)?->package;
    }

    /**
     * Cada paquete del plan con su precio normal, lo que cuesta en el paquete y lo que ahorra.
     *
     * @return list<array{name: string, normal: float, price: float, savings: float}>
     */
    public function packageSummaries(): array
    {
        // En el plan que va incluido en un 2x1 no hay precio de paquete que mostrar.
        if ($this->included_in_plan_id !== null) {
            return [];
        }

        $this->loadMissing('items.package');

        return $this->items
            ->filter(fn (TreatmentPlanItem $item) => $item->treatment_package_id !== null && $item->status !== PlanItemStatus::Cancelled)
            ->groupBy('treatment_package_id')
            ->map(fn (Collection $items) => [
                'name' => $items->first()->package->name,
                'normal' => round($items->sum(fn (TreatmentPlanItem $item) => $item->quantity * (float) $item->unit_price), 2),
                'price' => round($items->sum(fn (TreatmentPlanItem $item) => $item->subtotal()), 2),
                'savings' => round($items->sum(fn (TreatmentPlanItem $item) => (float) $item->discount), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Lo del plan como se le muestra al paciente: cada paquete en una sola línea, con su precio y lo que
     * incluye (su precio no se reparte a la vista), y lo demás, cada procedimiento con el suyo.
     *
     * @param  Collection<int, TreatmentPlanItem>  $items
     * @param  bool  $withTooth  Recepción ve el procedimiento, no la pieza.
     * @return Collection<int, array{label: string, price: float, package: bool, contents: list<string>, items: Collection<int, TreatmentPlanItem>}>
     */
    public static function lines(Collection $items, bool $withTooth = true): Collection
    {
        EloquentCollection::make($items->all())->loadMissing('package');

        return $items
            ->groupBy(fn (TreatmentPlanItem $item) => $item->treatment_package_id !== null ? 'package-'.$item->treatment_package_id : 'item-'.$item->getKey())
            ->map(function (Collection $group) use ($withTooth) {
                $first = $group->first();
                $package = $first->treatment_package_id !== null;

                return [
                    'label' => $package
                        ? 'Paquete '.$first->package->name.(($duration = $first->package->durationText()) ? " ({$duration})" : '')
                        : $first->label($withTooth).($first->quantity > 1 ? ' × '.$first->quantity : ''),
                    'price' => round($group->sum(fn (TreatmentPlanItem $item) => $item->subtotal()), 2),
                    'package' => $package,
                    'contents' => $package
                        ? $group->groupBy(fn (TreatmentPlanItem $item) => $item->label($withTooth))
                            ->map(fn (Collection $same, string $label) => $label.(($quantity = $same->sum('quantity')) > 1 ? ' × '.$quantity : '')
                                .(($every = $same->first()->session_interval_days) ? ', '.TreatmentPlanItem::everyText($every) : ''))
                            ->values()
                            ->all()
                        : [],
                    'items' => $group->values(),
                ];
            })
            ->values();
    }

    /** El paquete 2x1 del plan, si tiene uno: con el mismo pago se atiende también a otra persona. */
    public function twoForOnePackage(): ?TreatmentPackage
    {
        if ($this->included_in_plan_id !== null) {
            return null;
        }

        $this->loadMissing('items.package');

        return $this->items->first(fn (TreatmentPlanItem $item) => $item->package?->for_two && $item->status !== PlanItemStatus::Cancelled)?->package;
    }

    /** En un 2x1, a quién más se atiende con este plan: "Ana Pérez". Null si no tiene. */
    public function companionNames(): ?string
    {
        $this->loadMissing('companionPlans.patient');

        $names = $this->companionPlans
            ->reject(fn (TreatmentPlan $plan) => $plan->status === TreatmentPlanStatus::Cancelled)
            ->map(fn (TreatmentPlan $plan) => $plan->patient->full_name);

        return $names->isEmpty() ? null : $names->join(', ', ' y ');
    }
}
