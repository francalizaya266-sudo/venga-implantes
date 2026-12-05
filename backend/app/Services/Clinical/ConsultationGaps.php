<?php

namespace App\Services\Clinical;

use App\Enums\ConsultationGap;
use App\Enums\TreatmentKind;
use App\Enums\VisitType;
use App\Models\Appointment;
use App\Models\ConsentTemplate;
use App\Models\Consultation;
use App\Models\ConsultationDiagnosis;
use App\Models\Prescription;
use App\Models\TreatmentPlanItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Atenciones incompletas, sin IA: reglas por tipo de visita. Se avisan antes de terminar, con lo que hay en
 * pantalla, y lo que igual quedó pendiente sale en Atenciones › Incompletas para el doctor que atendió y para
 * el administrador.
 *
 * - Examen y diagnóstico: donde se diagnostica (evaluación, primera vez, urgencia). En una sesión del plan el
 *   diagnóstico ya está en la atención donde se armó el plan; en un control, en la del tratamiento.
 * - Nota de evolución: en toda visita que no sea una evaluación, salvo una urgencia en la que no se hizo nada.
 *   Vale el texto o los datos propios del tratamiento (la pieza y las caras llegan solas del plan: no cuentan).
 * - Indicaciones: después de una cirugía (extracción, implante), el texto o la receta.
 * - Consentimiento: si su tratamiento tiene texto propio (una cirugía, un implante) y no se firmó.
 */
final class ConsultationGaps
{
    /** Cuántos días atrás se revisan las atenciones terminadas. */
    public const DAYS = 30;

    /** Lo que llega solo a la evolución desde el plan: no es una nota. */
    private const PREFILLED_DETAILS = ['tooth', 'surfaces'];

    public function __construct(private readonly ConsentService $consents) {}

    /**
     * Lo que falta con lo que hay en pantalla, para avisarlo antes de terminar. El consentimiento lo revisa
     * quien llama, con el nombre del tratamiento.
     *
     * @param  array<string, mixed>  $data  Lo que hay en pantalla.
     * @return list<ConsultationGap>
     */
    public function onScreen(Consultation $consultation, array $data): array
    {
        $visit = $consultation->visitType();
        $hasDiagnosis = collect($data['diagnoses'] ?? [])->contains(fn (mixed $row) => filled($row['icd10_code_id'] ?? null))
            || ($visit === VisitType::PlanSession && self::planWasDiagnosed($consultation->plannedWork()));

        return self::missing($visit, $consultation->procedureKind(), [
            'exam' => $data['clinical_exam'] ?? null,
            'diagnosis' => $hasDiagnosis,
            'note' => $data['procedures'] ?? null,
            'details' => $data['procedure_details'] ?? null,
            'indications' => $data['indications'] ?? null,
            'medications' => collect((array) ($data['prescription_items'] ?? []))->contains(fn (mixed $item) => filled(trim((string) ($item['medication'] ?? '')))),
            'done' => filled($data['treatments'] ?? []) || filled($data['planItems'] ?? []),
        ]);
    }

    /**
     * Las atenciones terminadas en los últimos 30 días a las que les falta algo, la más reciente primero, con lo
     * que les falta y hasta cuándo se pueden reabrir para completarlo (null: ya no se puede). Pocas consultas
     * para todas juntas: se calcula cada vez que se abre la lista.
     *
     * @param  int|null  $doctorId  Solo las de este doctor.
     * @param  bool  $reopenable  Solo las que todavía se pueden reabrir (terminadas hace menos de 24 horas).
     * @return array<int, array{doctor_id: int, gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}>
     */
    public function recent(?int $doctorId = null, bool $reopenable = false): array
    {
        $consultations = Consultation::query()
            ->whereNotNull('closed_at')
            ->where('attended_at', '>=', today()->subDays(self::DAYS))
            ->when($reopenable, fn (Builder $query) => $query->where('closed_at', '>', now()->subHours(ConsultationService::REOPEN_HOURS)))
            ->when($doctorId !== null, fn (Builder $query) => $query->where('doctor_id', $doctorId))
            ->with(['appointment.treatment', 'treatments', 'planItems.treatment', 'planItems.plan'])
            ->latest('attended_at')
            ->get();
        $ids = $consultations->pluck('id')->all();

        // Con diagnóstico: ellas y las atenciones donde se armaron los planes de sus sesiones.
        $origins = $consultations
            ->flatMap(fn (Consultation $consultation) => $consultation->planItems->map(fn (Model $item) => data_get($item, 'plan.consultation_id')))
            ->filter()
            ->all();
        $diagnosed = self::keySet(ConsultationDiagnosis::query()->whereIn('consultation_id', [...$ids, ...$origins])->distinct()->pluck('consultation_id'));
        $prescribed = self::keySet(Prescription::query()->whereIn('consultation_id', $ids)->whereHas('items', fn (Builder $items) => $items->where('medication', '!=', ''))->pluck('consultation_id'));

        // Como "Consentimientos por firmar hoy": los tratamientos con texto propio (una cirugía, un implante). El
        // general se pide al terminar, pero no deja la atención incompleta.
        $visits = Appointment::query()
            ->whereKey($consultations->pluck('appointment_id')->filter()->all())
            ->whereIn('treatment_id', ConsentTemplate::query()->where('is_active', true)->whereNotNull('treatment_id')->select('treatment_id'))
            ->get();
        $signed = $visits->isEmpty() ? [] : $this->consents->signedForVisits($visits);

        return $consultations
            ->mapWithKeys(function (Consultation $consultation) use ($diagnosed, $prescribed, $signed): array {
                $gaps = $this->stored($consultation, $diagnosed, $prescribed->has($consultation->getKey()));

                if (($signed[$consultation->appointment_id] ?? null) === false) {
                    $gaps[] = ConsultationGap::Consent;
                }

                return $gaps === [] ? [] : [$consultation->getKey() => [
                    'doctor_id' => (int) $consultation->doctor_id,
                    'gaps' => $gaps,
                    'reopens_until' => self::reopensUntil($consultation),
                ]];
            })
            ->all();
    }

    /**
     * Todavía se puede completar: se puede reabrir (las primeras 24 horas) o falta un consentimiento, que se
     * firma en su ficha cuando vuelva.
     *
     * @param  array{gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}  $entry
     */
    public static function canStillBeCompleted(array $entry): bool
    {
        return $entry['reopens_until'] !== null || in_array(ConsultationGap::Consent, $entry['gaps'], true);
    }

    /** Hasta cuándo quien la atendió puede reabrirla para corregirla. Null si ya no se puede. */
    public static function reopensUntil(Consultation $consultation): ?CarbonImmutable
    {
        if ($consultation->closed_at === null) {
            return null;
        }

        $until = CarbonImmutable::parse($consultation->closed_at)->addHours(ConsultationService::REOPEN_HOURS);

        return $until->isFuture() ? $until : null;
    }

    /**
     * Lo que le falta a una atención guardada, con sus relaciones cargadas como en recent() (sin consultas
     * por cada una).
     *
     * @param  SupportCollection<int, int>  $diagnosed  Las atenciones con diagnóstico, por id.
     * @return list<ConsultationGap>
     */
    private function stored(Consultation $consultation, SupportCollection $diagnosed, bool $prescribed): array
    {
        $treatment = data_get($consultation, 'appointment.treatment');
        // Lo de un plan armado en otra atención, como plannedWork(), pero con lo ya cargado.
        $earlierPlan = $consultation->planItems->filter(fn (Model $item) => (int) data_get($item, 'plan.consultation_id') !== $consultation->getKey());
        $visit = VisitType::of($treatment, $consultation->appointment_id !== null, fn () => $earlierPlan->isNotEmpty());
        $main = $treatment ?? data_get($consultation->planItems->first(), 'treatment') ?? $consultation->treatments->first();

        return self::missing($visit, TreatmentKind::forVisit($main, $visit), [
            'exam' => $consultation->clinical_exam,
            'diagnosis' => $diagnosed->has($consultation->getKey())
                || ($visit === VisitType::PlanSession && $earlierPlan->contains(fn (Model $item) => $diagnosed->has((int) data_get($item, 'plan.consultation_id')))),
            'note' => $consultation->procedures,
            'details' => $consultation->procedure_details,
            'indications' => $consultation->indications,
            'medications' => $prescribed,
            'done' => $consultation->planItems->isNotEmpty() || $consultation->treatments->isNotEmpty(),
        ]);
    }

    /**
     * Si el plan de lo que se trabaja hoy se armó en una atención con diagnóstico.
     *
     * @param  Collection<int, TreatmentPlanItem>  $work
     */
    private static function planWasDiagnosed(Collection $work): bool
    {
        $origins = $work->map(fn (TreatmentPlanItem $item) => data_get($item, 'plan.consultation_id'))->filter()->values()->all();

        return $origins !== [] && ConsultationDiagnosis::query()->whereIn('consultation_id', $origins)->exists();
    }

    /**
     * Los ids como claves, para preguntar con has().
     *
     * @param  SupportCollection<array-key, mixed>  $ids
     * @return SupportCollection<int, int>
     */
    private static function keySet(SupportCollection $ids): SupportCollection
    {
        return $ids->mapWithKeys(fn (mixed $id) => [(int) $id => (int) $id]);
    }

    /**
     * Las reglas, iguales en pantalla y en lo guardado.
     *
     * @param  array{exam: mixed, diagnosis: bool, note: mixed, details: mixed, indications: mixed, medications: bool, done: bool}  $record
     * @return list<ConsultationGap>
     */
    private static function missing(VisitType $visit, TreatmentKind $kind, array $record): array
    {
        $missing = array_filter([
            ConsultationGap::Exam->value => self::diagnosesHere($visit) && blank(trim((string) $record['exam'])),
            // En la sesión de un plan vale el diagnóstico de la atención donde se armó.
            ConsultationGap::Diagnosis->value => (self::diagnosesHere($visit) || $visit === VisitType::PlanSession) && ! $record['diagnosis'],
            ConsultationGap::Note->value => self::evolves($visit, $record['done']) && ! self::hasNote($record['note'], $record['details']),
            ConsultationGap::Indications->value => self::lacksAftercare($kind, $record),
        ]);

        return array_map(fn (string $gap) => ConsultationGap::from($gap), array_keys($missing));
    }

    /** Donde se diagnostica: la evaluación, la primera vez por algo y la urgencia. */
    private static function diagnosesHere(VisitType $visit): bool
    {
        return in_array($visit, [VisitType::Evaluation, VisitType::FirstVisit, VisitType::Urgent], true);
    }

    /** Lleva evolución toda visita que no sea una evaluación, salvo una urgencia en la que no se hizo nada. */
    private static function evolves(VisitType $visit, bool $done): bool
    {
        return $visit !== VisitType::Evaluation && ($visit !== VisitType::Urgent || $done);
    }

    /**
     * Una cirugía sin los cuidados para la casa: ni el texto ni la receta.
     *
     * @param  array{details: mixed, indications: mixed, medications: bool, done: bool}  $record
     */
    private static function lacksAftercare(TreatmentKind $kind, array $record): bool
    {
        return $record['done'] && self::isSurgery($kind, $record['details'])
            && blank(trim((string) $record['indications'])) && ! $record['medications'];
    }

    /**
     * Una cirugía: la extracción, o la sesión del implante en la que se colocó (con su marca, lote o medida). El
     * pilar y la corona son sesiones del mismo implante y no llevan cuidados de cirugía.
     */
    private static function isSurgery(TreatmentKind $kind, mixed $details): bool
    {
        return match ($kind) {
            TreatmentKind::Extraction => true,
            TreatmentKind::Implant => collect(is_array($details) ? $details : [])->only(['brand', 'lot', 'diameter', 'length'])->filter(fn (mixed $value) => filled($value))->isNotEmpty(),
            default => false,
        };
    }

    /** Hay nota: el texto, o algún dato propio del tratamiento que alguien anotó (un interruptor apagado no cuenta). */
    private static function hasNote(mixed $text, mixed $details): bool
    {
        if (filled(trim((string) $text))) {
            return true;
        }

        return collect(is_array($details) ? $details : [])
            ->except(self::PREFILLED_DETAILS)
            ->contains(fn (mixed $value) => $value !== false && filled(is_string($value) ? trim($value) : $value));
    }
}
