<?php

namespace App\Http\Controllers\Clinical;

use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Support\ClinicalAlerts;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\ConsultationDiagnosis;
use App\Models\Icd10Code;
use App\Models\Patient;
use App\Models\PrescriptionItem;
use App\Services\Clinical\ImplantCard;
use App\Services\Clinical\ImplantSurgery;
use App\Services\Clinical\PrescriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;

/**
 * El informe de la cirugía del implante, en una hoja: el implante que se colocó (los mismos datos de su carné), la
 * lista de lo que se revisó antes de empezar, lo que se hizo, lo que se lleva a casa y lo que sigue. Lleva datos de
 * su historia: lo ve quien ve lo clínico.
 */
class SurgeryReportController extends Controller
{
    public function show(Consultation $consultation, ImplantCard $cards, PrescriptionService $prescriptions): View
    {
        /** @var Patient $patient */
        $patient = $consultation->patient;
        abort_unless(auth()->user()->can('viewClinical', $patient), 403);

        $implant = collect($cards->implants($patient))->first(fn (array $implant) => $implant['consultation']->is($consultation));
        abort_if($implant === null, 404);

        $consultation->load(['diagnoses.icd10Code', 'prescription.items']);
        $patient->loadMissing('medicalBackground');
        /** @var CarbonImmutable $date */
        $date = $implant['date'];
        /** @var Collection<int, ConsultationDiagnosis> $diagnoses */
        $diagnoses = $consultation->diagnoses;

        return view('print.surgery', [
            'consultation' => $consultation,
            'patient' => $patient,
            'doctor' => $implant['doctor'],
            'implant' => $implant,
            'date' => $date,
            'checks' => ImplantSurgery::checklist($consultation),
            'background' => match (true) {
                $patient->medicalBackground === null => 'Sin registrar.',
                ($alerts = ClinicalAlerts::withSeverity($patient)) === [] => 'Sin alergias ni enfermedades.',
                default => collect($alerts)->pluck('text')->implode(' · ').'.',
            },
            'diagnoses' => $diagnoses->map(fn (ConsultationDiagnosis $diagnosis) => self::diagnosisLine($diagnosis))->all(),
            'medications' => ($consultation->prescription->items ?? collect())
                ->map(fn (PrescriptionItem $item) => ['medication' => $item->medication, 'instructions' => $prescriptions->instructionsOf($item)])
                ->all(),
            'nextVisit' => Appointment::query()
                ->where('patient_id', $patient->getKey())
                ->upcoming()
                ->with('treatment')
                ->oldest('starts_at')
                ->first(),
            // Lo que falta anotar del implante, con el enlace a la atención: se ve en la pantalla y no sale impreso.
            'missing' => $implant['missing'] === [] ? null : ImplantCard::missingText($implant['missing']),
            'consultationUrl' => ConsultationResource::getUrl('view', ['record' => $consultation]),
            'cardUrl' => ImplantCard::printUrl($patient),
        ]);
    }

    /** Como en la receta: "K08.1 Pérdida de dientes por accidente… (pieza 36)". */
    private static function diagnosisLine(ConsultationDiagnosis $diagnosis): string
    {
        /** @var Icd10Code|null $code */
        $code = $diagnosis->icd10Code;

        return ($code ? "{$code->code} {$code->description}" : $diagnosis->description).($diagnosis->tooth ? " (pieza {$diagnosis->tooth})" : '');
    }
}
