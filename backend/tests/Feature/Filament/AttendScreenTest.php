<?php

namespace Tests\Feature\Filament;

use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Consultations\Schemas\ConsultationForm;
use App\Models\Appointment;
use App\Models\Consent;
use App\Models\ConsentTemplate;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Icd10Code;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Services\Clinical\ConsultationService;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/** La pantalla de Atender: la barra que hace de encabezado, los antecedentes sin salir y la receta segura. */
class AttendScreenTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();
    }

    public function test_the_bar_is_the_header_and_has_the_only_finish_button(): void
    {
        [$doctor, $consultation] = $this->consultation(['first_name' => 'Laura', 'last_name' => 'Zayas', 'birth_date' => now()->subYears(46)]);
        $this->actingAs($doctor->user);

        $page = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSeeHtml('<h1 class="cb-name">Laura Zayas</h1>')
            ->assertSee(['46 años', $consultation->appointment->treatment->name, 'Se guarda solo'])
            ->assertSeeInOrder(['Antes de empezar', 'Motivo y examen', 'Radiografías y fotos', 'Lo que hiciste', 'Odontograma', 'Diagnóstico', 'Lo que se hizo', 'Nota de evolución', 'Para el paciente', 'Indicaciones y receta'])
            // Cada nota se puede dictar, y el aviso dice que el navegador pasa la voz a texto por internet.
            ->assertSeeHtml('x-on:click="toggleVoice()"')
            ->assertSee('Tu navegador pasa la voz a texto por internet');

        $this->assertSame(1, substr_count($page->html(), 'Terminar atención'));
        // Motivo, examen, enfermedad actual, evolución, próximos pasos, indicaciones (las notas del diagnóstico están
        // plegadas) y el buscador del odontograma.
        $this->assertSame(7, substr_count($page->html(), 'x-on:click="toggleVoice()"'));

        // Lo que estaba arriba ahora se abre desde la barra.
        $page->mountAction('template')->assertActionMounted('template')->call('unmountAction')
            ->mountAction('signConsent')->assertActionMounted('signConsent')->call('unmountAction')
            ->mountAction('editBackground')->assertActionMounted('editBackground');
    }

    public function test_the_background_is_registered_without_leaving_and_the_prescription_warns_until_then(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $page = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Antecedentes sin registrar')
            ->assertDontSee(['Faltan los antecedentes médicos', 'No sabemos si tiene alergias'])
            ->fillForm(['prescription_items' => [['medication' => 'Ibuprofeno 400 mg', 'instructions' => '1 cada 8 horas']]])
            ->assertSee('No sabemos si tiene alergias')
            ->mountAction(TestAction::make('printPrescription')->schemaComponent('prescription'))
            ->assertMountedActionModalSee('¿Imprimir sin antecedentes?')
            ->call('unmountAction');

        $page->callAction('editBackground', data: ['allergies' => 'Ninguna', 'medications' => 'Ninguna'])
            ->assertHasNoActionErrors()
            ->assertNotified('Antecedentes guardados')
            ->assertSee('Sin alergias ni enfermedades')
            ->assertDontSee(['Antecedentes sin registrar', 'No sabemos si tiene alergias']);

        $this->assertSame('Ninguna', $consultation->patient->fresh()->medicalBackground->allergies);
    }

    public function test_nothing_relevant_takes_one_touch_from_the_bar(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee(['Antecedentes sin registrar', 'Registrar', 'Nada relevante'])
            ->callAction('nothingRelevant')
            ->assertNotified('Antecedentes guardados: sin nada relevante')
            ->assertSee('Sin alergias ni enfermedades')
            ->assertDontSee('Antecedentes sin registrar');

        $background = $consultation->patient->medicalBackground()->sole();
        $this->assertSame(['Ninguna', 'Ninguna', $doctor->user->id], [$background->allergies, $background->medications, $background->updated_by_user_id]);
    }

    public function test_the_alerts_in_the_bar_open_the_background_to_correct_it_without_leaving(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $consultation->patient->medicalBackground()->create(['allergies' => 'Penicilina', 'medications' => 'Ninguna', 'conditions' => ['diabetes']]);
        $this->actingAs($doctor->user);

        $page = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSeeHtml([
                '<button type="button" wire:click="mountAction(\'editBackground\')" title="Ver o corregir sus antecedentes" class="cb-flag is-danger">⚠ Alergia: Penicilina</button>',
                '<button type="button" wire:click="mountAction(\'editBackground\')" title="Ver o corregir sus antecedentes" class="cb-flag is-caution">Diabetes</button>',
            ])
            ->assertSeeInOrder(['Usar plantilla', 'Antecedentes médicos', 'Firmar consentimiento']);

        // Las dos alertas y el menú ⋮.
        $this->assertSame(3, substr_count($page->html(), 'wire:click="mountAction(\'editBackground\')"'));

        $page->callAction('editBackground', data: ['allergies' => 'Penicilina y látex', 'conditions' => []])
            ->assertHasNoActionErrors()
            ->assertSee('Alergia: Penicilina y látex')
            ->assertDontSee('Diabetes');

        // Sin nada que advertir, el "Sin alergias ni enfermedades" también se toca para corregirlo.
        $page->callAction('editBackground', data: ['allergies' => 'Ninguna', 'conditions' => []])
            ->assertSeeHtml('<button type="button" wire:click="mountAction(\'editBackground\')" title="Ver o corregir sus antecedentes" class="cb-flag is-ok">Sin alergias ni enfermedades</button>');
    }

    public function test_the_odontogram_says_whether_it_starts_blank_or_from_the_last_visit(): void
    {
        [$doctor, $first] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $first->getRouteKey()])
            ->assertSee('Es su primer odontograma: empieza en blanco, marca lo que encuentres.')
            ->assertDontSee('Parte del odontograma de su atención anterior.');

        app(ConsultationService::class)->close($first, $doctor->user);
        $second = app(ConsultationService::class)->startWithoutAppointment($first->patient, $doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $second->getRouteKey()])
            ->assertSee('Parte del odontograma de su atención anterior.')
            ->assertDontSee('Es su primer odontograma');
    }

    public function test_the_bar_jumps_to_the_three_steps_and_counts_the_time(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $consultation->update(['attended_at' => now()]);
        $this->actingAs($doctor->user);
        $this->travel(25)->minutes();

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSeeHtml(['href="#paso-1"', 'href="#paso-2"', 'href="#paso-3"', 'id="paso-1"', 'id="paso-2"', 'id="paso-3"'])
            ->assertSeeInOrder(['Antes de empezar', 'Lo que hiciste', 'Para el paciente', 'En atención · 25 min'])
            ->assertDontSeeHtml('href="#odontograma"');

        // Una atención que quedó abierta de otro día dice desde cuándo, no cuántas horas lleva.
        $this->travel(1)->days();
        $clock = ConsultationForm::clock($consultation->fresh());
        $this->assertNull($clock['seconds']);
        $this->assertStringStartsWith('Abierta desde el ', $clock['label']);
        $this->assertStringEndsWith('02/11 · 08:00', $clock['label']);
    }

    public function test_the_attend_screen_folds_the_menu_and_the_rest_opens_it_again(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $this->get(ConsultationResource::getUrl('edit', ['record' => $consultation]))->assertOk()->assertSee('})(true);', false);
        $this->get(ConsultationResource::getUrl('index'))->assertOk()->assertSee('})(false);', false);
    }

    public function test_what_the_patient_wrote_when_booking_can_become_the_reason(): void
    {
        [$doctor, $consultation] = $this->consultation(appointment: ['patient_note' => 'Me duele una muela al masticar']);
        $consultation->update(['chief_complaint' => null]);
        $this->actingAs($doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee(['Al reservar escribió', '«Me duele una muela al masticar»'])
            ->callAction(TestAction::make('usePatientNote')->schemaComponent('patientNote'))
            ->assertSchemaStateSet(['chief_complaint' => 'Me duele una muela al masticar'])
            ->assertDontSee('Al reservar escribió');
    }

    public function test_the_general_consent_is_signed_once_per_treatment(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $treatment = $consultation->appointment->treatment;
        $general = ConsentTemplate::query()->whereNull('treatment_id')->sole();
        $this->actingAs($doctor->user);

        $this->assertFalse(ConsultationForm::consentStatus($consultation));
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])->assertSee('Falta firmar el consentimiento');

        // Firmado para otro tratamiento no cubre este.
        $this->signedConsent($consultation->patient, $general, now()->subMonths(3), Treatment::factory()->create());
        $this->assertFalse(ConsultationForm::consentStatus($consultation));

        // Firmado meses atrás para este mismo tratamiento, sí: no se vuelve a pedir en cada cita.
        $this->signedConsent($consultation->patient, $general, now()->subMonths(3), $treatment);
        $this->assertTrue(ConsultationForm::consentStatus($consultation));
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Consentimiento firmado')
            ->assertDontSee('Falta firmar el consentimiento');

        // Sin ningún texto de consentimiento en uso, no se dice nada.
        $general->update(['is_active' => false]);
        $this->assertNull(ConsultationForm::consentStatus($consultation));
    }

    public function test_a_treatment_with_its_own_consent_signs_it_for_each_visit(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $treatment = $consultation->appointment->treatment;
        $this->actingAs($doctor->user);

        $template = ConsentTemplate::create(['name' => 'Consentimiento de extracción', 'treatment_id' => $treatment->id, 'body' => 'Extracción de {paciente}.']);
        $this->assertFalse(ConsultationForm::consentStatus($consultation));
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])->assertSee('Falta firmar el consentimiento');

        // Uno firmado antes de esta cita no vale para esta.
        $old = $this->signedConsent($consultation->patient, $template, now()->subMonths(3));
        $this->assertFalse(ConsultationForm::consentStatus($consultation));

        $this->signedConsent($consultation->patient, $template, now());
        $this->assertTrue(ConsultationForm::consentStatus($consultation));
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Consentimiento firmado')
            ->assertDontSee('Falta firmar el consentimiento');

        $old->delete();
        Consent::query()->update(['revoked_at' => now()]);
        $this->assertFalse(ConsultationForm::consentStatus($consultation));
    }

    public function test_the_bar_shrinks_when_going_down_the_page_and_keeps_the_alerts_and_the_finish_button(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        // La barra sabe si está encogida y guarda como margen el alto que suelta, para que lo de abajo no salte. Cada
        // paso lleva su nombre aparte de su número: encogida, solo el actual lo muestra.
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSeeHtml([
                'x-bind:class="{ \'is-compact\': compact }"',
                'x-bind:style="{ marginBottom: compact && slack ? slack + \'px\' : null }"',
                '<span class="cb-step-label">Antes de empezar</span>',
                '<span class="cb-step-label">Para el paciente</span>',
            ]);

        $css = (string) file_get_contents(public_path('css/panel.css'));
        $hidden = explode(', ', Str::betweenFirst($css, '.consultation-bar.is-compact :is(', ') { display: none; }'));

        // Encogida esconde lo que se puede leer arriba: la edad y el tratamiento, lo que está en orden, la hora y los
        // nombres de las herramientas. El nombre, las alertas, lo que falta, los pasos y los botones no se esconden.
        $this->assertSame([], array_values(array_diff(['.cb-meta', '.cb-flag.is-ok', '.cb-clock', '.cb-tool-label'], $hidden)));
        $this->assertSame([], array_values(array_intersect(['.cb-name', '.cb-flags', '.cb-flag', '.cb-flag.is-danger', '.cb-flag.is-caution', '.cb-flag.is-warning', '.cb-sections', '.cb-actions', '.cb-finish', '.cb-unsaved'], $hidden)));

        // Por el hueco que queda debajo de la barra encogida se puede tocar lo que pasa por ahí.
        $this->assertStringContainsString('.fi-grid-col:has(> .fi-sc-component > .consultation-bar.is-compact) { pointer-events: none; }', $css);
    }

    public function test_the_bar_marks_the_sections_that_already_have_something(): void
    {
        [, $consultation] = $this->consultation();

        $this->assertSame([], ConsultationForm::filledSections($consultation, [
            'chief_complaint' => ' ', 'vital_signs' => ['blood_pressure' => null], 'diagnoses' => [], 'treatments' => [], 'planItems' => [], 'prescription_items' => [['medication' => '']],
        ]));

        $this->assertSame(['motivo', 'diagnostico', 'plan', 'indicaciones'], ConsultationForm::filledSections($consultation, [
            'vital_signs' => ['blood_pressure' => '120/80'],
            'diagnoses' => ['record-1' => ['icd10_code_id' => 1]],
            'planItems' => ['3'],
            'prescription_items' => [['medication' => 'Paracetamol 500 mg']],
        ]));

        // En la barra se marca el paso: el primero con el motivo, el segundo con lo que se hizo.
        $this->assertSame(['paso-1', 'paso-2'], ConsultationForm::filledSteps($consultation, ['chief_complaint' => 'Dolor', 'procedures' => 'Profilaxis.']));
    }

    public function test_vitals_and_diagnosis_notes_stay_folded_until_needed(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $treatment = $consultation->appointment->treatment;
        $treatment->update(['name' => 'Limpieza dental']);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Para cirugías, urgencias o pacientes con presión alta')
            ->assertDontSee('Notas del diagnóstico')
            ->callAction(TestAction::make('addDiagnosisNotes')->schemaComponent('diagnosis'))
            ->assertSee('Notas del diagnóstico');

        // Una extracción o un implante los abre: la presión, antes de anestesiar.
        $treatment->update(['name' => 'Extracción simple']);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Es una cirugía: toma la presión antes de anestesiar.')
            ->assertDontSee('Para cirugías, urgencias o pacientes con presión alta');

        $consultation->patient->medicalBackground()->create(['conditions' => ['hypertension'], 'allergies' => 'Ninguna']);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('Tómalos antes de empezar: tiene hipertensión.');
    }

    public function test_a_session_of_the_plan_folds_the_reason_and_says_what_it_comes_to_do(): void
    {
        $resin = Treatment::factory()->create(['name' => 'Curación con resina']);
        $doctor = $this->doctorOffering($resin);
        $patient = Patient::factory()->create();
        $origin = Consultation::factory()->for($doctor)->for($patient)->create(['attended_at' => '2026-10-26 10:00', 'closed_at' => '2026-10-26 10:40']);
        $origin->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']);
        $origin->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '11']);
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'consultation_id' => $origin->id, 'title' => 'Plan', 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => '2026-10-26 10:30']);
        $item = $plan->items()->create(['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150, 'accepted_at' => '2026-10-26 10:30']);
        $booked = Appointment::factory()->for($doctor)->for($resin)->for($patient)->at('2026-11-02 10:00')->confirmed()->create(['treatment_plan_item_id' => $item->id]);

        $consultation = app(ConsultationService::class)->startFromAppointment($booked, $doctor->user);
        $this->actingAs($doctor->user);

        // El motivo se escribe solo y lo que ya está en la atención del diagnóstico no se repite.
        $this->assertSame('Continúa su plan de tratamiento: Curación con resina · pieza 36 (O).', $consultation->chief_complaint);
        $this->assertSame(['tooth' => '36', 'surfaces' => 'O'], $consultation->procedure_details);
        $this->assertTrue(ConsultationForm::foldsReason($consultation));
        $this->assertSame(['Caries de la dentina · 36'], ConsultationForm::plannedDiagnoses($consultation));

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee([
                'Es una sesión de su plan',
                'Sesión de su plan del 26/10: Curación con resina · pieza 36 (O). Anota aquí solo si cuenta algo nuevo.',
                'Del plan: Caries de la dentina · 36.',
            ]);

        // Si se anota algo del examen, o si hay que tomarle la presión (va dentro), ya no se pliega.
        $consultation->update(['clinical_exam' => 'Fractura de la cúspide']);
        $this->assertFalse(ConsultationForm::foldsReason($consultation->fresh()));

        $consultation->update(['clinical_exam' => null]);
        $patient->medicalBackground()->create(['conditions' => ['hypertension'], 'allergies' => 'Ninguna']);
        $this->assertFalse(ConsultationForm::foldsReason($consultation->fresh()));
    }

    public function test_an_evaluation_or_a_first_visit_keeps_the_reason_open_and_empty(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $consultation->update(['chief_complaint' => null]);
        $this->actingAs($doctor->user);

        $this->assertFalse(ConsultationForm::foldsReason($consultation));
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('No viene de un plan: lo que siente y lo que encuentras es lo que respalda en su historia el tratamiento de hoy.')
            ->assertSee('Lo que cuenta el paciente y lo que encuentras al examinarlo.')
            ->assertDontSee('Sesión de su plan');

        $consultation->appointment->treatment->update(['is_evaluation' => true]);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertDontSee(['No viene de un plan', 'Sesión de su plan']);
    }

    /**
     * @param  array<string, mixed>  $patient
     * @param  array<string, mixed>  $appointment
     * @return array{0: Doctor, 1: Consultation}
     */
    private function consultation(array $patient = [], array $appointment = []): array
    {
        $treatment = Treatment::factory()->create(['name' => 'Extracción simple']);
        $doctor = $this->doctorOffering($treatment);
        $booked = Appointment::factory()
            ->for($doctor)
            ->for($treatment)
            ->for(Patient::factory()->create($patient))
            ->at('2026-11-02 10:00')
            ->confirmed()
            ->create(['created_at' => now()->subWeek(), ...$appointment]);

        return [$doctor, app(ConsultationService::class)->startFromAppointment($booked, $doctor->user)];
    }

    private function signedConsent(Patient $patient, ConsentTemplate $template, mixed $at, ?Treatment $treatment = null): Consent
    {
        return Consent::create([
            'patient_id' => $patient->id,
            'consent_template_id' => $template->id,
            'treatment_id' => $treatment->id ?? $template->treatment_id,
            'title' => $template->name,
            'body_snapshot' => 'Firmado.',
            'signer_name' => $patient->full_name,
            'signed_at' => $at,
        ]);
    }
}
