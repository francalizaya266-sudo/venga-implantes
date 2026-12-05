<?php

namespace App\Http\Controllers\Clinical;

use App\Enums\ClinicalFileType;
use App\Enums\PlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\RelationManagers\TreatmentPlansRelationManager;
use App\Filament\Support\VisitCloseOut;
use App\Http\Controllers\Controller;
use App\Livewire\OdontogramChart;
use App\Models\ClinicalFile;
use App\Models\Consent;
use App\Models\Consultation;
use App\Models\Odontogram;
use App\Models\OdontogramEntry;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Prescription;
use App\Models\Setting;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\TreatmentPlanSignature;
use App\Models\User;
use App\Services\Clinical\ConsentService;
use App\Services\Clinical\PrescriptionService;
use App\Services\Clinical\TreatmentPlanService;
use App\Support\PatientWords;
use App\Support\Phone;
use App\Support\Signatures;
use App\Support\Teeth;
use App\Support\TreatmentScenes;
use App\Support\TreatmentSteps;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\View\View;

/**
 * Receta, presupuesto, consentimiento e historia listos para imprimir o guardar en PDF desde el navegador; y lo que
 * se le muestra al paciente en la pantalla.
 */
class PrintController extends Controller
{
    /** Radiografías y fotos que se le muestran al paciente: las últimas. */
    private const PHOTOS = 12;

    public function prescription(Prescription $prescription, PrescriptionService $prescriptions): View
    {
        abort_unless(auth()->user()->can('viewClinical', $prescription->patient), 403);

        $prescription->load('patient.account', 'doctor', 'items', 'consultation.diagnoses.icd10Code');

        return view('print.prescription', [
            'prescription' => $prescription,
            'patient' => $prescription->patient,
            'doctor' => $prescription->doctor,
            'phone' => $prescription->patient->account ? Phone::display($prescription->patient->account->phone) : null,
            // En la receta de un niño va su peso: con él se calculó la dosis.
            'weight' => filled($weight = $prescription->consultation?->vital_signs['weight'] ?? null) ? $weight.' kg' : null,
            // Como en el recetario: "K02.1 Caries de la dentina (pieza 36)".
            'diagnosis' => $prescription->consultation?->diagnoses
                ->map(fn ($diagnosis) => ($diagnosis->icd10Code ? "{$diagnosis->icd10Code->code} {$diagnosis->icd10Code->description}" : $diagnosis->description).($diagnosis->tooth ? " (pieza {$diagnosis->tooth})" : ''))
                ->implode('; '),
            'slogan' => Setting::get('clinic.slogan'),
            'items' => $prescription->items->map(fn ($item) => ['medication' => $item->medication, 'instructions' => $prescriptions->instructionsOf($item)]),
        ]);
    }

    /** Un documento para el paciente (constancia, orden de imágenes, derivación o descanso), tal como se entregó. */
    public function document(PatientDocument $document): View
    {
        abort_unless(auth()->user()->can('viewClinical', $document->patient), 403);

        $document->load('patient.account', 'doctor');

        return view('print.document', [
            'document' => $document,
            'type' => $document->type,
            'data' => $document->data,
            'patient' => $document->patient,
            'doctor' => $document->doctor,
            'phone' => filled($phone = data_get($document->patient, 'account.phone')) ? Phone::display($phone) : null,
            'slogan' => Setting::get('clinic.slogan'),
        ]);
    }

    public function consent(Consent $consent, ConsentService $consents): View
    {
        abort_unless(auth()->user()->can('view', $consent), 403);

        $consent->load('patient', 'doctor');

        return view('print.consent', [
            'consent' => $consent,
            'patient' => $consent->patient,
            'doctor' => $consent->doctor,
            'signature' => $consents->signatureDataUri($consent),
        ]);
    }

    /** Historia clínica completa para imprimir o guardar en PDF. Queda registrado quién la sacó. */
    public function history(Patient $patient, PrescriptionService $prescriptions): View
    {
        abort_unless(auth()->user()->can('viewClinical', $patient), 403);

        $patient->load([
            'account',
            'medicalBackground',
            'latestOdontogram.entries.condition',
            'consultations' => fn ($query) => $query->oldest('attended_at')->with(['doctor', 'diagnoses.icd10Code', 'planItems', 'prescription.items', 'appointment.treatment']),
            'treatmentPlans' => fn ($query) => $query->oldest()->with(['doctor', 'items', 'signatures']),
            'consents' => fn ($query) => $query->oldest('signed_at')->with('doctor'),
            'clinicalFiles' => fn ($query) => $query->oldest('taken_at'),
        ]);

        $patient->auditEvent('printed');

        $odontogram = $patient->latestOdontogram;

        return view('print.history', [
            ...self::drawing($odontogram),
            'patient' => $patient,
            'doctor' => auth()->user()->doctor,
            'findings' => ($odontogram?->entries ?? collect())->sortBy([['tooth', 'asc'], ['id', 'asc']])->values(),
            'prescriptions' => $prescriptions,
        ]);
    }

    /**
     * El plan con su presupuesto. Quien ve la historia lo imprime completo; recepción y administración, que le
     * hacen seguimiento y lo cobran, solo el presupuesto: sin odontograma, pieza, diagnóstico ni notas (Ley 29733).
     */
    public function plan(TreatmentPlan $plan, TreatmentPlanService $plans): View
    {
        /** @var User $user */
        $user = auth()->user();
        $clinical = $user->can('viewClinical', $plan->patient);
        abort_unless($clinical || $user->managesAllAgendas(), 403);

        $plan->load('patient', 'doctor', 'items.package', 'installments', 'signatures', 'includedIn.patient', 'companionPlans.patient', 'options');
        // El odontograma de la atención donde se armó el plan o, si no hay, el último: lo rojo es lo que se va a tratar.
        $odontogram = $clinical
            ? Odontogram::query()
                ->where('patient_id', $plan->patient_id)
                ->when($plan->consultation_id, fn ($odontograms) => $odontograms->orderByRaw('consultation_id = ? desc', [$plan->consultation_id]))
                ->latest('id')
                ->with('entries.condition')
                ->first()
            : null;

        // Mientras el paciente elige entre opciones (implante, puente o prótesis), la hoja las trae todas.
        if (($options = $plan->optionsToChooseFrom())->isNotEmpty()) {
            return $this->planOptions($plan, $options, $odontogram, $clinical, $plans);
        }

        return view('print.plan', [
            ...self::drawing($odontogram),
            'clinical' => $clinical,
            'diagnoses' => $clinical ? $plan->diagnosesByTooth() : [],
            'validUntil' => $plan->validUntil(),
            'plan' => $plan,
            'patient' => $plan->patient,
            'doctor' => $plan->doctor,
            'items' => $plan->items->reject(fn (TreatmentPlanItem $item) => $item->status === PlanItemStatus::Cancelled)->values(),
            'paymentText' => $plan->accepted_at ? $plans->paymentText($plan) : null,
            'packages' => $plan->packageSummaries(),
            // Antes de firmar, las formas de pago que ofrece el paquete.
            'packageOptions' => $plans->paymentOptions($plan),
            // 2x1: a quién más se atiende con este plan, o quién paga el de este paciente.
            'companions' => $plan->companionNames(),
            'payer' => $plan->includedIn?->patient?->full_name,
            'signatures' => $plan->signatures->map(fn (TreatmentPlanSignature $signature) => ['signature' => $signature, 'image' => Signatures::dataUri($signature->signature_path)]),
            // Abrir la hoja no es entregarla: el borrador pasa a "presentado" cuando se dice que se entregó.
            'deliverUrl' => $plan->status === TreatmentPlanStatus::Draft && auth()->user()->can('update', $plan)
                ? Filament::getPanel('admin')->route('print.plan.delivered', ['plan' => $plan])
                : null,
            'delivered' => (bool) session('planDelivered'),
        ]);
    }

    /**
     * "Mostrar al paciente": su odontograma, lo que encontramos y el paso a paso de su tratamiento en sus palabras,
     * sus radiografías y fotos y su plan con precios, en una pantalla limpia para girarla hacia él y explicarle.
     * Sin antecedentes, notas internas ni menús.
     */
    public function present(Consultation $consultation, TreatmentPlanService $plans): View
    {
        abort_unless(auth()->user()->can('viewClinical', $consultation->patient), 403);

        $patientId = $consultation->patient_id;
        // El odontograma de esta atención o, si no tiene, el último del paciente.
        $odontogram = Odontogram::query()
            ->where('patient_id', $patientId)
            ->orderByRaw('consultation_id = ? desc', [$consultation->getKey()])
            ->latest('id')
            ->with('entries.condition')
            ->first();
        $drawing = self::drawing($odontogram);
        $plan = VisitCloseOut::planToAccept($consultation) ?? TreatmentPlan::query()
            ->open()
            ->where('patient_id', $patientId)
            ->whereNull('included_in_plan_id')
            ->with('items')
            ->latest('id')
            ->first();
        // Si todavía elige entre opciones, se le muestran todas, cada una con su paso a paso.
        $options = $plan?->optionsToChooseFrom() ?? collect();
        $items = $plan ? TreatmentPlanItem::query()
            ->whereIn('treatment_plan_id', $options->isNotEmpty() ? $options->map(fn (TreatmentPlan $option) => $option->getKey())->all() : [$plan->getKey()])
            ->whereNot('status', PlanItemStatus::Cancelled)
            ->with('treatment')
            ->orderBy('treatment_plan_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get() : collect();

        return view('filament.consultations.present', [
            ...$drawing,
            'patient' => $consultation->patient,
            'backUrl' => ConsultationResource::urlFor($consultation),
            'findings' => self::findings($odontogram),
            'counts' => collect(['bad', 'good', 'missing'])->mapWithKeys(fn (string $flag) => [$flag => collect($drawing['teeth'])->filter(fn (array $tooth) => $tooth['flags'][$flag])->count()])->all(),
            'photos' => ClinicalFile::query()
                ->where('patient_id', $patientId)
                ->whereIn('type', [ClinicalFileType::Xray, ClinicalFileType::Photo])
                ->where('mime_type', 'like', 'image/%')
                ->latest('taken_at')
                ->latest('id')
                ->limit(self::PHOTOS)
                ->get(),
            'plan' => $plan,
            'options' => self::optionCards($options, true, $plans),
            'journeys' => TreatmentSteps::journeys($items, $consultation),
            'lines' => TreatmentPlan::lines($items),
            'paymentOptions' => $plan && $plan->accepted_at === null ? $plans->paymentOptions($plan) : [],
        ]);
    }

    /**
     * Lo que hay que tratar, cada hallazgo con dónde está y qué es en palabras del paciente.
     *
     * @return Collection<int, array{ids: list<int>, tooth: int, where: string, surfaces: string|null, name: string, meaning: string|null, state: string, code: string, abbreviation: string|null, treatable: bool, new: bool, what: string, risk: string|null, fix: string, place: string|null}>
     */
    private static function findings(?Odontogram $odontogram): Collection
    {
        return collect(OdontogramChart::groups($odontogram->entries ?? collect()))
            ->where('state', 'bad')
            ->map(fn (array $finding) => [
                ...$finding,
                ...PatientWords::finding($finding['code'], $finding['abbreviation'], $finding['name']),
                // En un puente ("13 a 23") el lugar de la primera pieza no dice dónde está.
                'place' => $finding['where'] === (string) $finding['tooth'] ? PatientWords::place($finding['tooth']) : null,
            ])
            ->values();
    }

    /**
     * Lo que necesita el dibujo del odontograma (x-odontogram-drawing), con sus hallazgos ya cargados.
     *
     * @return array{odontogram: Odontogram|null, rows: array<int, list<int>>, teeth: array<int, array<string, mixed>>, spans: Collection<int, OdontogramEntry>}
     */
    private static function drawing(?Odontogram $odontogram): array
    {
        $entries = $odontogram?->entries ?? collect();

        return [
            'odontogram' => $odontogram,
            'rows' => $odontogram ? Teeth::rows($odontogram->dentition) : [],
            'teeth' => OdontogramChart::teethData($entries),
            'spans' => $entries->filter(fn (OdontogramEntry $entry) => $entry->to_tooth !== null)->values(),
        ];
    }

    /**
     * Las opciones del presupuesto en una sola hoja, lado a lado: cada una con su dibujo, su precio, sus sesiones,
     * cuánto dura y lo que incluye. El paciente elige una; esa se firma y las demás quedan guardadas.
     *
     * @param  Collection<int, TreatmentPlan>  $options
     */
    private function planOptions(TreatmentPlan $plan, Collection $options, ?Odontogram $odontogram, bool $clinical, TreatmentPlanService $plans): View
    {
        /** @var User $user */
        $user = auth()->user();

        return view('print.plan-options', [
            ...self::drawing($odontogram),
            'clinical' => $clinical,
            'plan' => $plan,
            'patient' => $plan->patient,
            'doctor' => $plan->doctor,
            'diagnoses' => $clinical ? $plan->diagnosesByTooth() : [],
            'options' => self::optionCards($options, $clinical, $plans),
            'validUntil' => $options->map(fn (TreatmentPlan $option) => $option->validUntil())->filter()->sort()->first(),
            // Como la hoja de un solo presupuesto: abrirla no es entregarla.
            'deliverUrl' => $options->contains(fn (TreatmentPlan $option) => $option->hasStatus(TreatmentPlanStatus::Draft)) && $user->can('update', $plan)
                ? Filament::getPanel('admin')->route('print.plan.delivered', ['plan' => $plan])
                : null,
            'delivered' => (bool) session('planDelivered'),
        ]);
    }

    /**
     * Cada opción como se le muestra al paciente para compararlas: su número y su nombre, el dibujo de cómo
     * queda, su precio, cuánto dura, sus sesiones, lo que incluye y cómo se puede pagar.
     *
     * @param  Collection<int, TreatmentPlan>  $options
     * @return Collection<int, array{number: int, title: string, lines: Collection<int, array{label: string, price: float, package: bool, contents: list<string>, items: Collection<int, TreatmentPlanItem>}>, total: float, sessions: int, duration: string|null, payment: list<string>, scene: HtmlString|null, notes: string|null}>
     */
    private static function optionCards(Collection $options, bool $clinical, TreatmentPlanService $plans): Collection
    {
        return $options->map(function (TreatmentPlan $option) use ($clinical, $plans): array {
            $items = $option->activeItems();

            return [
                'number' => (int) $option->optionNumber(),
                'title' => $option->optionTitle(),
                'lines' => TreatmentPlan::lines($items, withTooth: $clinical),
                'total' => $option->total(),
                'sessions' => $option->sessionsCount(),
                'duration' => $option->duration,
                'payment' => $plans->paymentOptions($option),
                'scene' => self::finishedScene($items),
                'notes' => $clinical && filled($option->notes) ? $option->notes : null,
            ];
        })->values();
    }

    /**
     * Cómo queda lo principal de una opción (lo de más precio): el implante con su corona, el puente, la prótesis.
     * Null si lo principal no tiene dibujo: el de algo menor que incluya (la limpieza) confundiría al paciente.
     *
     * @param  Collection<int, TreatmentPlanItem>  $items
     */
    private static function finishedScene(Collection $items): ?HtmlString
    {
        $main = $items->sortByDesc(fn (TreatmentPlanItem $item) => $item->subtotal())->first();

        return $main === null ? null : TreatmentScenes::finished($main);
    }

    /** Se le entregó el presupuesto al paciente: el borrador pasa a "presentado al paciente". */
    public function planDelivered(TreatmentPlan $plan, TreatmentPlanService $plans): RedirectResponse
    {
        abort_unless(auth()->user()->can('update', $plan), 403);

        $plans->markProposed($plan);

        return redirect()->to(TreatmentPlansRelationManager::printUrl($plan))->with('planDelivered', true);
    }
}
