<?php

namespace Tests\Feature\Filament;

use App\Enums\TreatmentKind;
use App\Enums\TreatmentPlanStatus;
use App\Exceptions\ClinicalException;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Consultations\Pages\ViewConsultation;
use App\Models\Appointment;
use App\Models\Consent;
use App\Models\ConsentTemplate;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Icd10Code;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\Clinical\ClinicalFileService;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\ImplantSurgery;
use App\Services\Clinical\PrescriptionService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * La cirugía del implante: su lista en Atender (consentimiento, tomografía, medicación previa e implante a usar) y su
 * informe en una hoja, con los mismos datos del implante que su carné.
 */
class ImplantSurgeryTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    public function test_the_list_shows_in_the_implant_surgery_and_not_in_the_abutment_session(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->actingAs($case['doctor']->user);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSee('Lista de la cirugía')
            ->assertSeeInOrder(['Consentimiento firmado', 'Tomografía revisada', 'Medicación previa', 'Implante a usar', 'Van 0 de 4.']);

        app(ConsultationService::class)->close($surgery, $case['doctor']->user, []);
        $abutment = $this->attend($case, '2026-12-14 09:00');

        Livewire::test(EditConsultation::class, ['record' => $abutment->getRouteKey()])
            ->assertDontSee('Lista de la cirugía');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function visitsWithoutAPlan(): array
    {
        return [
            'un implante sin plan' => [['name' => 'Implante'], true],
            'la corona sobre implante, que en su ficha es "Otro"' => [['name' => 'Corona sobre implante', 'kind' => TreatmentKind::Other], false],
            'una limpieza' => [['name' => 'Profilaxis'], false],
        ];
    }

    /** @param  array<string, mixed>  $treatment */
    #[DataProvider('visitsWithoutAPlan')]
    public function test_without_a_plan_the_list_shows_only_when_the_visit_is_an_implant(array $treatment, bool $shows): void
    {
        $treatment = Treatment::factory()->create($treatment);
        $doctor = $this->doctorOffering($treatment);
        $appointment = Appointment::factory()->for($doctor)->for($treatment)->for(Patient::factory()->create())->at('2026-11-02 09:00', 60)->confirmed()->create();
        $consultation = app(ConsultationService::class)->startFromAppointment($appointment, $doctor->user);
        $this->actingAs($doctor->user);

        $screen = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()]);

        $this->assertSame($shows, str_contains($screen->html(), 'Lista de la cirugía'));
    }

    public function test_each_tap_is_saved_at_once_and_tapping_the_same_answer_again_clears_it(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->actingAs($case['doctor']->user);

        $screen = Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->call('markSurgeryCheck', 'tomography', 'reviewed')
            ->call('markSurgeryCheck', 'premedication', 'taken');

        $this->assertEquals(['tomography' => 'reviewed', 'premedication' => 'taken'], $surgery->fresh()->surgery_checklist);
        $screen->assertSee('La tomó.')->assertSee('Van 2 de 4.');

        // La otra respuesta la cambia; la misma, la quita.
        $screen->call('markSurgeryCheck', 'premedication', 'none')
            ->call('markSurgeryCheck', 'tomography', 'reviewed');

        $this->assertEquals(['premedication' => 'none'], $surgery->fresh()->surgery_checklist);
        $screen->assertSee('No lleva.')->assertSee('Van 1 de 4.');

        // Cada toque queda en la auditoría con quién lo dio.
        $this->assertSame(4, $surgery->audits()->where('event', 'updated')->where('user_id', $case['doctor']->user_id)->count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function notAnswersOfTheList(): array
    {
        return [
            'el implante, que se anota en la evolución' => ['implant', 'reviewed'],
            'la respuesta de otro punto' => ['tomography', 'taken'],
            'un punto que no está en la lista' => ['xray', 'reviewed'],
            'el consentimiento que se firma en la pantalla' => ['consent', 'signed'],
        ];
    }

    #[DataProvider('notAnswersOfTheList')]
    public function test_what_is_not_an_answer_of_the_list_is_not_saved(string $check, string $value): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->actingAs($case['doctor']->user);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->call('markSurgeryCheck', $check, $value);

        $this->assertNull($surgery->fresh()->surgery_checklist);
    }

    public function test_only_the_doctor_attending_marks_it_and_only_while_the_visit_is_open(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');

        $this->assertThrows(
            fn () => ImplantSurgery::mark($surgery, 'tomography', 'reviewed', Doctor::factory()->create()->user),
            ClinicalException::class,
        );

        app(ConsultationService::class)->close($surgery, $case['doctor']->user, []);
        ImplantSurgery::mark($surgery->fresh(), 'tomography', 'reviewed', $case['doctor']->user);

        $this->assertNull($surgery->fresh()->surgery_checklist);
    }

    public function test_the_tomography_row_opens_the_latest_link_and_without_one_it_is_added_right_there(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->actingAs($case['doctor']->user);
        $files = app(ClinicalFileService::class);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSee('Agregar su enlace')
            ->assertDontSee('Abrir la tomografía')
            ->callAction('tomographyLink', data: ['link' => 'https://visor.imagenes.example/estudio/nueva', 'taken_at' => '2026-10-28'])
            ->assertHasNoActionErrors()
            ->assertSee('Abrir la tomografía del 28/10/2026')
            ->assertSeeHtml('href="https://visor.imagenes.example/estudio/nueva"');

        // La de hace un año queda en la historia, pero la que se abre es la última.
        $files->storeLink($case['patient'], 'https://visor.imagenes.example/estudio/vieja', $case['doctor']->user, takenAt: now()->subYear());

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSeeHtml('href="https://visor.imagenes.example/estudio/nueva"')
            ->assertDontSeeHtml('href="https://visor.imagenes.example/estudio/vieja"');
        $this->assertSame($surgery->id, $files->latestTomography($case['patient']->id)?->consultation_id);
    }

    public function test_the_consent_comes_from_its_signature_and_without_a_consent_text_it_is_marked_by_hand(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->actingAs($case['doctor']->user);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSee('Falta que lo firme.')
            ->assertSee('Firmar ahora');

        $this->signedConsent($case, '2026-11-02 08:50');

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSee('El 02/11/2026 a las 08:50.')
            ->assertDontSee('Firmar ahora')
            ->assertSee('Van 1 de 4.');

        // Sin ningún texto de consentimiento en uso, se firma en papel y se marca aquí.
        ConsentTemplate::query()->update(['is_active' => false]);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertSee('Van 0 de 4.')
            ->call('markSurgeryCheck', 'consent', 'signed')
            ->assertSee('En papel.')
            ->assertSee('Van 1 de 4.');
        $this->assertEquals(['consent' => 'signed'], $surgery->fresh()->surgery_checklist);
    }

    public function test_the_implant_to_use_is_the_one_written_in_the_evolution_note_as_it_is_on_screen(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->signedConsent($case, '2026-11-02 08:50');
        $this->actingAs($case['doctor']->user);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            // La pieza llega del plan; la marca y la medida se anotan en la evolución.
            ->assertSee('Pieza 36. Falta anotar la marca, el diámetro y el largo.')
            ->assertSee('Anotarlo en la evolución')
            ->set('data.procedure_details.brand', 'Straumann BLT')
            ->set('data.procedure_details.diameter', '4.10')
            ->set('data.procedure_details.length', '10')
            ->call('markSurgeryCheck', 'tomography', 'reviewed')
            ->call('markSurgeryCheck', 'premedication', 'taken')
            ->assertSee('Pieza 36 · Straumann BLT · Ø 4.1 × 10 mm.')
            ->assertDontSee('Anotarlo en la evolución')
            ->assertSee('Todo listo para empezar.');
    }

    public function test_before_finishing_it_warns_what_is_left_in_the_list_and_the_implant_to_write_down(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $consultations = app(ConsultationService::class);
        $ofTheSurgery = fn (array $checks): array => array_values(array_filter($checks, fn (string $check) => str_starts_with($check, 'En la lista de la cirugía') || str_starts_with($check, 'Falta anotar el implante')));

        $checks = $consultations->closingChecks($surgery, ['procedure_details' => ['tooth' => '36', 'brand' => 'Straumann BLT']]);

        $this->assertSame([
            'En la lista de la cirugía falta marcar la tomografía revisada y la medicación previa.',
            'Falta anotar el implante que se colocó: el diámetro y el largo. Van en su carné y en el informe de la cirugía.',
        ], $ofTheSurgery($checks));
        // El consentimiento por firmar se avisa una sola vez, con su tratamiento.
        $this->assertContains('Falta firmar el consentimiento de implante.', $checks);

        $surgery->update(['surgery_checklist' => ['tomography' => 'reviewed', 'premedication' => 'none']]);
        $this->assertSame([], $ofTheSurgery($consultations->closingChecks($surgery->fresh(), ['procedure_details' => ['tooth' => '36', 'brand' => 'Straumann BLT', 'diameter' => '4.1', 'length' => '10']])));

        // En la sesión del pilar no se coloca otro implante: no hay lista que avisar.
        $consultations->close($surgery, $case['doctor']->user, []);
        $this->assertSame([], $ofTheSurgery($consultations->closingChecks($this->attend($case, '2026-12-14 09:00'), ['procedure_details' => []])));
    }

    public function test_the_report_puts_the_implant_the_list_and_what_follows_on_one_sheet(): void
    {
        $case = $this->implantCase();
        $case['doctor']->update(['name' => 'Dra. Lucía Ramos', 'cop_number' => '12345']);
        $surgery = $this->attend($case, '2026-11-02 09:00');
        $this->signedConsent($case, '2026-11-02 08:50');
        $surgery->update([
            'vital_signs' => ['blood_pressure' => '120/80', 'heart_rate' => '72'],
            'procedures' => 'Anestesia local. Implante en 36 con buena estabilidad primaria. Sutura.',
            'procedure_details' => ['tooth' => '36', 'brand' => 'Straumann BLT', 'lot' => 'ST-2291', 'diameter' => '4.1', 'length' => '10', 'torque' => '35'],
            'surgery_checklist' => ['tomography' => 'reviewed', 'premedication' => 'taken'],
            'indications' => 'Frío las primeras horas y dieta blanda.',
            'next_steps' => 'Retirar puntos en 7 días.',
        ]);
        $code = Icd10Code::query()->firstOrCreate(['code' => 'K08.1'], ['description' => 'Pérdida de dientes por accidente, extracción o enfermedad periodontal local', 'is_dental' => true]);
        $surgery->diagnoses()->create(['icd10_code_id' => $code->id, 'tooth' => '36']);
        app(PrescriptionService::class)->syncForConsultation($surgery, [['medication' => 'Amoxicilina 500 mg', 'instructions' => '1 cápsula cada 8 horas por 7 días']]);
        app(ConsultationService::class)->close($surgery, $case['doctor']->user, []);
        Appointment::factory()->for($case['doctor'])->for($case['treatment'])->for($case['patient'])->at('2026-11-09 10:00')->confirmed()->create();

        $this->actingAs($case['doctor']->user)
            ->get(ImplantSurgery::reportUrl($surgery))
            ->assertOk()
            ->assertSeeInOrder([
                'Informe de la cirugía de implante', 'Dra. Lucía Ramos', 'Víctor Condori', '36 · Primer molar inferior izquierdo', '09:00',
                'Implante colocado', 'Straumann BLT', 'Ø 4.1 × 10 mm', '35 Ncm', 'Lote', 'ST-2291',
                'Antes de empezar', 'Consentimiento firmado', 'El 02/11/2026 a las 08:50.', 'Tomografía revisada', 'Medicación previa', 'La tomó.', 'Implante a usar', 'Pieza 36 · Straumann BLT · Ø 4.1 × 10 mm.',
                'PA 120/80 · Pulso 72 lpm', 'Sin registrar.',
                'La cirugía', 'K08.1', '(pieza 36)', 'Anestesia local. Implante en 36 con buena estabilidad primaria. Sutura.',
                'Para la casa', 'Frío las primeras horas y dieta blanda.', 'Amoxicilina 500 mg', '1 cápsula cada 8 horas por 7 días',
                'Lo que sigue', 'Retirar puntos en 7 días.', 'Lunes 09/11/2026 a las 10:00 · Implante',
                'C.O.P. 12345',
            ])
            ->assertDontSee('Antes de entregarlo, complétalo');
    }

    public function test_the_report_says_what_to_complete_before_handing_it_and_only_who_sees_the_clinical_record_opens_it(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        app(ConsultationService::class)->close($surgery, $case['doctor']->user, []);
        $abutment = $this->attend($case, '2026-12-14 09:00');
        app(ConsultationService::class)->close($abutment, $case['doctor']->user, []);

        $this->actingAs($case['doctor']->user)
            ->get(ImplantSurgery::reportUrl($surgery))
            ->assertOk()
            ->assertSee('Antes de entregarlo, complétalo')
            ->assertSee('Falta anotar la marca, el diámetro, el largo y el lote o la serie del implante.')
            ->assertSee(ConsultationResource::getUrl('view', ['record' => $surgery]))
            ->assertSeeInOrder(['Tomografía revisada', 'No se marcó.', 'Medicación previa', 'No se marcó.']);

        // En la sesión del pilar no se colocó ningún implante: no tiene informe de cirugía.
        $this->get(ImplantSurgery::reportUrl($abutment))->assertNotFound();
        $this->actingAs(User::factory()->reception()->create())->get(ImplantSurgery::reportUrl($surgery))->assertForbidden();
    }

    public function test_the_finished_surgery_shows_its_list_and_its_report_and_the_abutment_session_does_not(): void
    {
        $case = $this->implantCase();
        $surgery = $this->attend($case, '2026-11-02 09:00');
        ImplantSurgery::mark($surgery, 'tomography', 'reviewed', $case['doctor']->user);
        app(ConsultationService::class)->close($surgery, $case['doctor']->user, []);
        $abutment = $this->attend($case, '2026-12-14 09:00');
        app(ConsultationService::class)->close($abutment, $case['doctor']->user, []);
        $this->actingAs($case['doctor']->user);

        Livewire::test(ViewConsultation::class, ['record' => $surgery->getRouteKey()])
            ->assertActionVisible('surgeryReport')
            ->assertActionHasUrl('surgeryReport', ImplantSurgery::reportUrl($surgery))
            ->assertSee('Lista de la cirugía')
            ->assertSee('✓ Tomografía revisada.')
            ->assertSee('✗ Medicación previa. No se marcó.');

        Livewire::test(ViewConsultation::class, ['record' => $abutment->getRouteKey()])
            ->assertActionHidden('surgeryReport')
            ->assertDontSee('Lista de la cirugía');
    }

    /**
     * Un implante del plan en la pieza 36, en tres sesiones: cirugía, pilar y corona. El consultorio usa el
     * consentimiento general, como viene: se firma una vez para el implante.
     *
     * @return array{doctor: Doctor, patient: Patient, treatment: Treatment, item: TreatmentPlanItem}
     */
    private function implantCase(): array
    {
        ConsentTemplate::create(['name' => 'Consentimiento informado general', 'body' => 'Tratamiento de {paciente}.']);
        $treatment = Treatment::factory()->create(['name' => 'Implante']);
        $doctor = $this->doctorOffering($treatment);
        $patient = Patient::factory()->create(['first_name' => 'Víctor', 'last_name' => 'Condori']);
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'title' => 'Implante en 36', 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => '2026-10-01 10:00']);
        $item = $plan->items()->create(['treatment_id' => $treatment->id, 'description' => 'Implante', 'tooth' => '36', 'unit_price' => 3600, 'sessions_planned' => 3, 'accepted_at' => '2026-10-01 10:00']);

        return ['doctor' => $doctor, 'patient' => $patient, 'treatment' => $treatment, 'item' => $item];
    }

    /**
     * Una sesión del implante, abierta desde su cita.
     *
     * @param  array{doctor: Doctor, patient: Patient, treatment: Treatment, item: TreatmentPlanItem}  $case
     */
    private function attend(array $case, string $at): Consultation
    {
        $this->travelTo($at);
        $appointment = Appointment::factory()->for($case['doctor'])->for($case['treatment'])->for($case['patient'])->at($at, 60)->confirmed()->create(['treatment_plan_item_id' => $case['item']->id]);

        return app(ConsultationService::class)->startFromAppointment($appointment, $case['doctor']->user);
    }

    /** @param  array{doctor: Doctor, patient: Patient, treatment: Treatment, item: TreatmentPlanItem}  $case */
    private function signedConsent(array $case, string $at): void
    {
        Consent::create([
            'patient_id' => $case['patient']->id,
            'consent_template_id' => ConsentTemplate::query()->whereNull('treatment_id')->value('id'),
            'treatment_id' => $case['treatment']->id,
            'title' => 'Consentimiento informado',
            'body_snapshot' => 'Firmado.',
            'signer_name' => $case['patient']->full_name,
            'signed_at' => $at,
        ]);
    }
}
