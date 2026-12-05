<?php

namespace Tests\Feature\Filament;

use App\Enums\DiagnosisType;
use App\Enums\PatientDocumentType;
use App\Enums\Sex;
use App\Filament\Actions\PatientDocumentAction;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Consultations\Pages\ViewConsultation;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Icd10Code;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Treatment;
use App\Models\User;
use App\Services\Clinical\ConsultationService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class PatientDocumentTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    private Consultation $consultation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();
        $this->doctor = $this->doctorOffering(Treatment::factory()->create());
        $this->doctor->update(['name' => 'Dra. Lucía Ramos', 'cop_number' => '12345']);
        $this->patient = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Huamán', 'sex' => Sex::Female, 'document_number' => '45678912']);
        $this->consultation = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctor->user);
        $this->consultation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36', 'type' => DiagnosisType::Definitive]);
        $this->actingAs($this->doctor->user);
    }

    public function test_the_doctor_orders_a_tomography_from_the_visit_and_it_comes_out_filled_in(): void
    {
        Livewire::test(EditConsultation::class, ['record' => $this->consultation->getRouteKey()])
            ->callAction('patientDocument', data: [
                'type' => PatientDocumentType::Imaging->value,
                'imaging' => ['exam' => 'Tomografía (cone beam)', 'area' => 'Pieza 36', 'reason' => 'Evaluación para implante', 'notes' => ''],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Orden de radiografía o tomografía lista');

        // Queda en su historia, con el doctor y la atención, y sin lo que se dejó vacío. MySQL guarda el JSON con sus
        // claves en otro orden: se compara lo que dice, no el orden.
        $document = PatientDocument::sole();
        $this->assertSame([PatientDocumentType::Imaging, $this->doctor->id, $this->consultation->id], [$document->type, $document->doctor_id, $document->consultation_id]);
        $this->assertEquals(['exam' => 'Tomografía (cone beam)', 'area' => 'Pieza 36', 'reason' => 'Evaluación para implante'], $document->data);

        $this->get(PatientDocumentAction::printUrl($document))
            ->assertOk()
            ->assertSeeInOrder(['Dra. Lucía Ramos', 'C.O.P. 12345', 'Orden de examen radiográfico', 'Rosa Huamán', '45678912'])
            ->assertSeeInOrder(['Examen', 'Tomografía (cone beam)', 'Zona o piezas', 'Pieza 36', 'Motivo', 'Evaluación para implante']);

        // Lo ve quien ve lo clínico: recepción no.
        $this->actingAs(User::factory()->reception()->create())->get(PatientDocumentAction::printUrl($document))->assertForbidden();
    }

    public function test_the_attendance_certificate_comes_with_the_hours_of_the_visit(): void
    {
        $this->travelTo(now()->addMinutes(40));

        // Llegó cuando empezó la atención y sale ahora; dice "atendida" porque es una paciente.
        Livewire::test(EditConsultation::class, ['record' => $this->consultation->getRouteKey()])
            ->mountAction('patientDocument')
            ->assertSchemaStateSet(['type' => PatientDocumentType::Attendance, 'attendance.from' => '08:00', 'attendance.to' => '08:40'], 'mountedActionSchema0')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->get(PatientDocumentAction::printUrl(PatientDocument::sole()))
            ->assertOk()
            ->assertSeeInOrder(['Constancia de atención', 'Se deja constancia de que la paciente', 'Rosa Huamán', 'identificada con', '45678912', 'fue atendida en este consultorio el', 'de 08:00 a 08:40 horas'])
            ->assertSee('Se expide a solicitud de la interesada para los fines que estime conveniente.');
    }

    public function test_the_rest_note_counts_its_days_and_brings_the_diagnosis_of_the_visit(): void
    {
        $this->consultation->update(['closed_at' => now()]);

        Livewire::test(ViewConsultation::class, ['record' => $this->consultation->getRouteKey()])
            ->mountAction('patientDocument')
            ->assertSchemaStateSet(['rest.diagnosis' => 'K02.1 Caries de la dentina (pieza 36)'], 'mountedActionSchema0')
            ->setActionData(['type' => PatientDocumentType::RestNote->value, 'rest' => ['days' => 2, 'from' => '2026-11-02', 'diagnosis' => 'K02.1 Caries de la dentina (pieza 36)']])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->get(PatientDocumentAction::printUrl(PatientDocument::sole()))
            ->assertOk()
            ->assertSeeInOrder(['Certificado de descanso médico', 'requiere descanso médico de', '2 días', 'desde el 2 de noviembre de 2026 hasta el 3 de noviembre de 2026, inclusive', 'K02.1 Caries de la dentina (pieza 36)']);
    }

    public function test_a_referral_says_to_whom_and_why(): void
    {
        Livewire::test(EditConsultation::class, ['record' => $this->consultation->getRouteKey()])
            ->callAction('patientDocument', data: [
                'type' => PatientDocumentType::Referral->value,
                'referral' => ['specialty' => 'Periodoncia', 'to' => 'Dr. Mario Quispe', 'reason' => 'Evaluar encías antes del implante', 'summary' => ''],
            ])
            ->assertHasNoActionErrors();

        $this->get(PatientDocumentAction::printUrl(PatientDocument::sole()))
            ->assertOk()
            ->assertSeeInOrder(['Hoja de derivación', 'Derivo a la paciente', 'Rosa Huamán', 'Periodoncia', '(Dr. Mario Quispe)', 'Motivo', 'Evaluar encías antes del implante']);
    }
}
