<?php

namespace Tests\Feature\Filament;

use App\Enums\ClinicalFileType;
use App\Enums\DiagnosisType;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Enums\PlanPaymentMode;
use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Pages\Agenda;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\RelationManagers\TreatmentPlansRelationManager;
use App\Filament\Resources\TreatmentPlans\Pages\ListTreatmentPlans;
use App\Filament\Support\VisitCloseOut;
use App\Livewire\OdontogramChart;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Icd10Code;
use App\Models\OdontogramCondition;
use App\Models\Patient;
use App\Models\TextSnippet;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Clinical\ClinicalFileService;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\OdontogramService;
use App\Services\Clinical\OdontogramSuggestions;
use App\Services\Clinical\TreatmentPlanService;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Phone;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\AnswersWhatsAppQuestion;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class TreatmentPlanPanelTest extends TestCase
{
    use AnswersWhatsAppQuestion, CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();

        Treatment::where('slug', 'curacion-con-resina')->update(['price_from' => 150]);
        Storage::fake(ClinicalFileService::DISK);
    }

    public function test_a_new_plan_comes_filled_from_the_odontogram_and_is_accepted_printed_and_sent(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $this->actingAs($doctor->user);

        $component = Livewire::test(TreatmentPlansRelationManager::class, ['ownerRecord' => $patient, 'pageClass' => ViewClinicalRecord::class])
            ->callAction(TestAction::make('create')->table(), data: ['title' => 'Plan inicial'])
            ->assertHasNoActionErrors();

        $plan = TreatmentPlan::sole();
        $this->assertSame([TreatmentPlanStatus::Draft, $doctor->id], [$plan->status, $plan->doctor_id]);
        $this->assertSame([['Curación con resina', '36', 'O', '150.00']], $plan->items->map(fn ($item) => [$item->description, $item->tooth, $item->surfaces, $item->unit_price])->all());

        // Abrir la hoja no es entregarla: sigue en borrador hasta que se dice que se entregó.
        $this->get(TreatmentPlansRelationManager::printUrl($plan))
            ->assertOk()
            ->assertSee(['Plan de tratamiento y presupuesto', 'Curación con resina', 'S/ 150.00', 'Ya se lo entregué al paciente']);
        $this->assertSame(TreatmentPlanStatus::Draft, $plan->fresh()->status);

        $this->post(Filament::getPanel('admin')->route('print.plan.delivered', ['plan' => $plan]))
            ->assertRedirect(TreatmentPlansRelationManager::printUrl($plan));
        $this->assertSame(TreatmentPlanStatus::Proposed, $plan->fresh()->status);
        $this->withSession(['planDelivered' => true])->get(TreatmentPlansRelationManager::printUrl($plan))
            ->assertSee('Listo: quedó como presentado al paciente.')
            ->assertDontSee('Ya se lo entregué al paciente')
            ->assertDontSee('window.print(), 300', false);

        // El paciente lo acepta en dos cuotas y firma en la tablet: falta la firma, y luego queda.
        $component
            ->mountAction(TestAction::make('accept')->table($plan))
            ->assertSchemaStateSet(['payment_mode' => PlanPaymentMode::PerSession, 'signer_name' => $patient->full_name])
            ->fillForm(['payment_mode' => PlanPaymentMode::Installments->value, 'down_payment' => 50, 'installments' => 2, 'first_due_on' => '2026-12-02'])
            ->assertMountedActionModalSee('Inicial de S/ 50.00 el 02/11/2026 y 2 cuotas de S/ 50.00, del 02/12/2026 al 02/01/2027.')
            ->callMountedAction()
            ->assertHasActionErrors(['signature' => 'required'])
            ->fillForm(['signature' => $this->signature()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertTableColumnStateSet('payment', 'En cuotas · por pagar S/ 50.00', $plan)
            ->mountAction(TestAction::make('sendWhatsApp')->table($plan))
            ->assertSchemaStateSet(fn (array $state) => $this->assertStringContainsString('Total: S/ 150.00', $state['body']) ?? [])
            ->callMountedAction();
        $this->answerWhatsApp($component);

        $plan->refresh();
        $this->assertSame([TreatmentPlanStatus::Accepted, PlanPaymentMode::Installments], [$plan->status, $plan->payment_mode]);
        $this->assertSame(['Inicial', 'Cuota 1 de 2', 'Cuota 2 de 2'], $plan->installments->map->label()->all());
        $this->assertSame(['Plan inicial · inicial'], $patient->charges()->pluck('description')->all());
        $message = WhatsappMessage::sole();
        $this->assertSame([MessageTemplateKey::TreatmentPlan, MessageStatus::Sent, $patient->id], [$message->template_key, $message->status, $message->patient_id]);

        $this->get(TreatmentPlansRelationManager::printUrl($plan))
            ->assertOk()
            ->assertSee(['Forma de pago', 'Cuota 2 de 2', '02/01/2027', 'Aceptó el plan', 'Precio acordado el 02/11/2026']);

        // Recepción imprime solo el presupuesto: sin odontograma, pieza, diagnóstico ni el título clínico.
        $this->actingAs(User::factory()->reception()->create());
        $this->get(TreatmentPlansRelationManager::printUrl($plan))
            ->assertOk()
            ->assertSee(['Presupuesto', 'Curación con resina', 'S/ 150.00', 'Forma de pago', 'Cuota 2 de 2', 'Aceptó el plan'])
            ->assertDontSee(['Plan de tratamiento y presupuesto', 'Plan inicial', 'Pieza', 'Su odontograma', 'Por: ']);
        Livewire::test(ListTreatmentPlans::class)
            ->assertActionHasUrl(TestAction::make('print')->table($plan), TreatmentPlansRelationManager::printUrl($plan));
    }

    public function test_reception_books_a_plan_session_and_attending_it_marks_it(): void
    {
        $resin = Treatment::where('slug', 'curacion-con-resina')->firstOrFail();
        $doctor = $this->doctorOffering($resin);
        $patient = Patient::factory()->create();
        app(ConsultationService::class)->startWithoutAppointment($patient, $doctor->user);
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'status' => TreatmentPlanStatus::Proposed]);
        $item = $plan->items()->create(['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '36', 'unit_price' => 150]);

        $this->actingAs(User::factory()->reception()->create());

        // Al elegir la sesión del plan, el doctor y el tratamiento se completan solos.
        Livewire::test(Agenda::class)
            ->mountAction('createAppointment', ['patient' => $patient->id])
            ->setActionData(['treatment_plan_item_id' => $item->id])
            ->assertActionDataSet(['doctor_id' => $doctor->id, 'treatment_id' => $resin->id]);

        Livewire::test(Agenda::class)
            ->mountAction('createAppointment', ['patient' => $patient->id, 'doctor' => $doctor->id, 'treatment' => $resin->id, 'plan_item' => $item->id])
            ->assertActionDataSet(['patient_id' => $patient->id, 'treatment_plan_item_id' => $item->id, 'treatment_id' => $resin->id])
            ->assertMountedActionModalSee('Curación con resina')
            ->assertMountedActionModalDontSee('pieza 36')
            ->setActionData(['date' => '2026-11-03', 'slot' => '10:00'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // Agendar una sesión no es aceptar el plan: sigue esperando su firma.
        $appointment = Appointment::sole();
        $this->assertTrue($appointment->planItem->is($item));
        $this->assertSame([TreatmentPlanStatus::Proposed, null], [$plan->fresh()->status, $plan->fresh()->accepted_at]);

        $this->travelTo('2026-11-03 10:00');
        $consultation = app(ConsultationService::class)->startFromAppointment($appointment, $doctor->user);
        $this->actingAs($doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSchemaStateSet(['planItems' => [(string) $item->id]])
            ->assertSee('Curación con resina · pieza 36')
            ->callAction('close');

        $this->assertSame(1, $item->fresh()->sessions_done);
        $this->assertSame(TreatmentPlanStatus::Completed, $plan->fresh()->status);
    }

    public function test_booking_a_session_accepts_the_plan_only_when_reception_says_so(): void
    {
        $resin = Treatment::where('slug', 'curacion-con-resina')->firstOrFail();
        $doctor = $this->doctorOffering($resin);
        $patient = Patient::factory()->create();
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'status' => TreatmentPlanStatus::Draft]);
        $item = $plan->items()->create(['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '36', 'unit_price' => 150]);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(Agenda::class)
            ->mountAction('createAppointment', ['patient' => $patient->id, 'doctor' => $doctor->id, 'treatment' => $resin->id, 'plan_item' => $item->id])
            ->assertMountedActionModalSee('El paciente ya aceptó el plan')
            ->setActionData(['date' => '2026-11-03', 'slot' => '10:00', 'plan_accepted' => true])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $plan->refresh();
        $this->assertSame(TreatmentPlanStatus::Accepted, $plan->status);
        $this->assertNotNull($item->fresh()->accepted_at);

        // Con el plan ya aceptado, ya no se pregunta.
        Livewire::test(Agenda::class)
            ->mountAction('createAppointment', ['patient' => $patient->id, 'plan_item' => $item->id])
            ->assertMountedActionModalDontSee('El paciente ya aceptó el plan');
    }

    public function test_the_doctor_adds_the_odontogram_suggestions_to_the_diagnosis_and_the_plan(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $this->actingAs($doctor->user);

        $chart = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSee(['Para el diagnóstico y el plan', 'Curación con resina', 'K02.1 Caries de la dentina', 'S/ 150.00']);

        $key = app(OdontogramSuggestions::class)->rows($consultation->odontogram, $consultation)[0]['key'];
        $chart->call('applySuggestions', [$key])
            ->assertDispatched('odontogram-suggestions-applied', diagnoses: [['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']], planned: 1, plannedTotal: 'S/ 150.00')
            ->assertSee('Ya agregado');

        $this->assertSame([['Curación con resina', '36', 'O']], TreatmentPlan::sole()->items->map(fn ($item) => [$item->description, $item->tooth, $item->surfaces])->all());

        // La atención guarda el diagnóstico y lo suma a su lista; guardar después no lo duplica.
        $page = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->dispatch('odontogram-suggestions-applied', diagnoses: [['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']], planned: 1, plannedTotal: 'S/ 150.00')
            ->assertNotified('Se agregaron 1 procedimiento al plan (S/ 150.00) y 1 diagnóstico.')
            ->assertSee('Curación con resina · pieza 36 (O)')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['K02.1'], $consultation->diagnoses()->with('icd10Code')->get()->pluck('icd10Code.code')->all());

        $page->dispatch('odontogram-suggestions-applied', diagnoses: [['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']])
            ->assertNotified('Eso ya estaba agregado.');
        $this->assertSame(1, $consultation->diagnoses()->count());
    }

    public function test_the_tooth_card_adds_its_own_suggestion_without_scrolling_down(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $this->actingAs($doctor->user);
        $key = app(OdontogramSuggestions::class)->rows($consultation->odontogram, $consultation)[0]['key'];

        $chart = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true]);

        // La ficha de la 36 trae su sugerencia; la de una pieza sin marcas, nada.
        $this->assertSame(
            [['key' => $key, 'text' => 'O · Curación con resina', 'detail' => 'K02.1 Caries de la dentina · S/ 150.00', 'button' => '+ Diagnóstico y plan']],
            $chart->viewData('state')['teeth'][36]['plan'],
        );
        $this->assertSame([], $chart->viewData('state')['teeth'][11]['plan']);

        // Agregada desde la ficha, queda como en la lista de abajo: hecha.
        $chart->call('applySuggestions', [$key])
            ->assertDispatched('odontogram-suggestions-applied', planned: 1, plannedTotal: 'S/ 150.00');

        $this->assertSame(
            [['key' => $key, 'text' => 'O · Curación con resina', 'detail' => 'K02.1 Caries de la dentina · Ya está en el plan', 'button' => null]],
            $chart->viewData('state')['teeth'][36]['plan'],
        );

        // Sin poder editar, la ficha no ofrece nada.
        $this->assertSame([], Livewire::test(OdontogramChart::class, ['record' => $consultation])->viewData('state')['teeth'][36]['plan']);
    }

    public function test_the_doctor_shows_the_patient_the_odontogram_the_photos_and_the_plan(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $consultation->update(['chief_complaint' => 'Nota interna del doctor']);
        $suggestions = app(OdontogramSuggestions::class);
        $suggestions->apply($consultation, $doctor->user, [$suggestions->rows($consultation->odontogram, $consultation)[0]['key']]);
        app(ClinicalFileService::class)->store($patient, UploadedFile::fake()->image('bite.jpg', 400, 300), ClinicalFileType::Xray, $doctor->user, $consultation, 'Aleta de mordida');
        $url = ConsultationResource::presentUrl($consultation);
        $this->actingAs($doctor->user);

        // Desde la barra de Atender, en otra pestaña.
        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSeeHtml('href="'.e($url).'"');

        // Su odontograma, lo que encontramos y el paso a paso en sus palabras, sus radiografías y su plan con
        // precios; nada de lo interno ni de siglas.
        $this->get($url)
            ->assertOk()
            ->assertSee('class="odv-svg', false)
            ->assertSeeInOrder([$patient->short_name, 'Su boca hoy', '1', 'pieza por tratar'])
            ->assertSeeInOrder(['Lo que encontramos', '36', 'Muela de abajo, lado izquierdo', 'Una caries en este diente.', 'Si no se trata', 'Avanza hacia adentro', 'Qué haremos', 'Limpiamos la caries'])
            ->assertSeeInOrder(['Su tratamiento, paso a paso', 'Curación con resina', 'Pieza 36: muela de abajo, lado izquierdo', 'Paso 1 de 3', 'Lo que sigue', 'Retirar la caries', 'Rellenar', 'Pulir'])
            ->assertSeeInOrder(['Radiografías y fotos', 'Aleta de mordida'])
            ->assertSeeInOrder(['Su plan de tratamiento', 'Curación con resina', 'S/ 150.00', 'Total', 'S/ 150.00'])
            ->assertSee(ConsultationResource::getUrl('edit', ['record' => $consultation]), false)
            ->assertDontSee(['Nota interna del doctor', 'Antecedentes']);

        // Terminada la atención, también desde lo que sigue, junto al presupuesto por aceptar.
        $consultation->update(['closed_at' => now()]);
        $this->assertSame(['label' => 'Mostrar al paciente', 'url' => $url], VisitCloseOut::viewData($consultation->fresh(), $doctor->user)['plan']['links'][0]);

        // Solo quien ve la historia: recepción y otro doctor no.
        $this->actingAs(User::factory()->reception()->create())->get($url)->assertForbidden();
        $this->actingAs($this->doctorOffering(Treatment::factory()->create())->user)->get($url)->assertForbidden();
    }

    public function test_the_patient_sees_the_implant_step_by_step_and_which_step_is_done_today(): void
    {
        $implant = Treatment::factory()->create(['name' => 'Implante']);
        $doctor = $this->doctorOffering($implant);
        $patient = Patient::factory()->create();
        $surgery = Consultation::factory()->for($doctor)->for($patient)->create(['attended_at' => '2026-08-03 09:00', 'closed_at' => '2026-08-03 10:30']);
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'consultation_id' => $surgery->id, 'title' => 'Implante en la pieza 36', 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => '2026-08-03 09:00']);
        $item = $plan->items()->create(['treatment_id' => $implant->id, 'description' => 'Implante', 'tooth' => '36', 'unit_price' => 3600, 'sessions_planned' => 3, 'accepted_at' => '2026-08-03 09:00']);
        $surgery->planItems()->attach($item);
        app(TreatmentPlanService::class)->syncItems([$item]);
        $booked = Appointment::factory()->for($doctor)->for($implant)->for($patient)->at('2026-11-02 10:00')->confirmed()->create(['treatment_plan_item_id' => $item->id]);
        $today = app(ConsultationService::class)->startFromAppointment($booked, $doctor->user);
        $url = ConsultationResource::presentUrl($today);
        $this->actingAs($doctor->user);

        // Ya se colocó el implante y el hueso lo abrazó: hoy toca el pilar.
        $this->get($url)
            ->assertOk()
            ->assertSeeInOrder(['Su tratamiento, paso a paso', 'Implante', 'Pieza 36: muela de abajo, lado izquierdo', 'Paso 4 de 6'])
            ->assertSeeInOrder(['Evaluación', 'Colocación del implante', 'El hueso lo abraza', 'Hoy', 'Pilar', 'Corona', 'Controles'])
            ->assertSee('aria-current="step"', false);

        // Terminada la atención, el pilar queda hecho y lo que sigue es la corona.
        $today->update(['closed_at' => now()]);
        app(TreatmentPlanService::class)->syncItems([$item->fresh()]);

        $this->get($url)
            ->assertOk()
            ->assertSeeInOrder(['Paso 5 de 6', 'Pilar', 'Lo que sigue', 'Corona', 'Controles'])
            ->assertDontSee('Hoy');
    }

    public function test_what_the_patient_gets_leaves_out_the_empty_abbreviation_boxes_and_the_printed_history_keeps_them(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $suggestions = app(OdontogramSuggestions::class);
        $plan = $suggestions->apply($consultation, $doctor->user, [$suggestions->rows($consultation->odontogram, $consultation)[0]['key']])['plan'];
        $this->actingAs($doctor->user);
        $hidden = '.odv-box.is-empty { display: none; }';

        // En "Mostrar al paciente" y en el plan que se le entrega, el recuadro de siglas sin sigla no se dibuja.
        $this->get(ConsultationResource::presentUrl($consultation))->assertOk()->assertSee(['class="odv-box is-empty"', $hidden], false);
        $this->get(TreatmentPlansRelationManager::printUrl($plan))->assertOk()->assertSee(['class="odv-box is-empty"', $hidden], false);

        // La historia impresa sigue el formato de la norma: van todos.
        $this->get(Filament::getPanel('admin')->route('print.history', ['patient' => $patient]))
            ->assertOk()
            ->assertSee('class="odv-box is-empty"', false)
            ->assertDontSee('.odv-box.is-empty', false);
    }

    public function test_the_budget_names_each_tooth_says_why_and_until_when_it_is_valid(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $consultation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36', 'type' => DiagnosisType::Definitive]);
        $suggestions = app(OdontogramSuggestions::class);
        $plan = $suggestions->apply($consultation, $doctor->user, [$suggestions->rows($consultation->odontogram, $consultation)[0]['key']])['plan'];
        $plan->items()->create(['description' => 'Limpieza dental', 'unit_price' => 80, 'sort_order' => 2]);
        $plan->items()->create(['description' => 'Endodoncia', 'tooth' => '46', 'unit_price' => 650, 'sessions_planned' => 2, 'sort_order' => 3]);
        $this->actingAs($doctor->user);

        // La hoja: el odontograma en chico, la pieza por su nombre, por qué se hace y hasta cuándo vale.
        $this->get(TreatmentPlansRelationManager::printUrl($plan))
            ->assertOk()
            ->assertSee(['En rojo, lo que hay que tratar', 'Los procedimientos van en el orden en que se harán.'])
            ->assertSeeInOrder(['Curación con resina', 'Por: Caries de la dentina', 'Primer molar inferior izquierdo · cara oclusal', 'Limpieza dental', 'Endodoncia', '2 sesiones', 'Primer molar inferior derecho'])
            ->assertSee('Presupuesto referencial, válido hasta el 2 de diciembre de 2026.');

        // El WhatsApp lleva el total y hasta cuándo vale, con el enlace; lo que incluye dice lo mismo, en el mismo orden
        // (en la página del enlace y en {plan}, para quien prefiera el presupuesto entero en el mensaje).
        $message = app(TreatmentPlanService::class)->whatsappDraft($plan->fresh());
        $this->assertStringContainsString("Total: S/ 880.00 (vale hasta el 2 de diciembre)\n\nMíralo completo aquí, con lo que incluye y las formas de pago:\n{enlace}", app(WhatsAppOutbox::class)->draft($message));
        $this->assertSame(implode("\n", [
            '1. Curación con resina en el primer molar inferior izquierdo (pieza 36), cara oclusal, por caries de la dentina: S/ 150.00',
            '2. Limpieza dental: S/ 80.00',
            '3. Endodoncia en el primer molar inferior derecho (pieza 46) · 2 sesiones: S/ 650.00',
        ]), $message->params['plan']);
    }

    public function test_marking_a_planned_finding_treated_marks_it_worked_today(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $this->actingAs($doctor->user);
        app(OdontogramSuggestions::class)->apply($consultation, $doctor->user, array_column(app(OdontogramSuggestions::class)->rows($consultation->odontogram), 'key'));
        $item = TreatmentPlan::sole()->items()->sole();

        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->call('markTreated', $consultation->odontogram->entries()->sole()->id, 'R')
            ->assertDispatched('odontogram-plan-items-worked', items: [$item->id]);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSchemaStateSet(['planItems' => []])
            ->dispatch('odontogram-plan-items-worked', items: [$item->id])
            ->assertSchemaStateSet(['planItems' => [(string) $item->id]])
            ->assertNotified('Marcado como trabajado hoy: Curación con resina · pieza 36 (O).')
            // Sin cita, la atención no se termina sin motivo.
            ->fillForm(['chief_complaint' => 'Dolor al masticar'])
            ->callAction('close');

        $this->assertSame(1, $item->fresh()->sessions_done);
    }

    public function test_the_doctor_writes_a_prescription_prints_it_and_sends_it(): void
    {
        [$doctor, $patient] = $this->patientWithCariesIn36();
        $consultation = $patient->consultations()->sole();
        $ibuprofen = TextSnippet::where('shortcut', 'ibu')->firstOrFail();
        $this->actingAs($doctor->user);

        $component = Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->fillForm([
                'indications' => 'Dieta blanda por 2 días.',
                'prescription_items' => [['medication' => 'Amoxicilina 500 mg', 'instructions' => '1 cápsula cada 8 horas por 7 días']],
            ])
            ->callAction(TestAction::make('addMedication'.$ibuprofen->id)->schemaComponent('prescription'))
            ->call('save')
            ->assertHasNoFormErrors();

        $prescription = $consultation->fresh()->prescription;
        $this->assertSame(['Amoxicilina 500 mg', 'Ibuprofeno 400 mg'], $prescription->items->pluck('medication')->all());
        $this->assertSame('Dieta blanda por 2 días.', $prescription->indications);
        $this->assertSame(1, $ibuprofen->usages()->where('user_id', $doctor->user->id)->value('count'));

        $component
            ->mountAction(TestAction::make('sendPrescription')->schemaComponent('prescription'))
            ->assertSchemaStateSet(fn (array $state) => $this->assertStringContainsString("• Amoxicilina 500 mg: 1 cápsula cada 8 horas por 7 días\n• Ibuprofeno 400 mg", $state['body']) ?? [])
            ->callMountedAction();
        $this->answerWhatsApp($component);

        $this->assertSame([MessageTemplateKey::Prescription, MessageStatus::Sent], [WhatsappMessage::sole()->template_key, WhatsappMessage::sole()->status]);

        $consultation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']);

        // Con los datos del recetario de la clínica: teléfono del paciente, diagnóstico y lema al pie.
        $this->get(ConsultationResource::prescriptionPrintUrl($prescription))
            ->assertOk()
            ->assertSee(['Rp.', 'Amoxicilina 500 mg', 'Dieta blanda por 2 días.', $patient->full_name])
            ->assertSee(['Clínica Vega Implant', 'Jr. Apurímac 648, Juliaca', 'WhatsApp 918 874 568', 'C.O.P. '.$doctor->cop_number])
            ->assertSee(['Teléfono', Phone::display($patient->account->phone), 'K02.1 Caries de la dentina (pieza 36)', 'Tu sonrisa, nuestra pasión']);

        $this->actingAs(User::factory()->reception()->create());
        $this->get(ConsultationResource::prescriptionPrintUrl($prescription))->assertForbidden();
    }

    public function test_a_signed_price_stays_as_agreed_and_what_is_added_later_is_signed_apart(): void
    {
        $resin = Treatment::where('slug', 'curacion-con-resina')->firstOrFail();
        $doctor = $this->doctorOffering($resin);
        $patient = Patient::factory()->create();
        app(ConsultationService::class)->startWithoutAppointment($patient, $doctor->user);
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'status' => TreatmentPlanStatus::Proposed]);
        $item = $plan->items()->create(['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '36', 'unit_price' => 150]);
        $this->actingAs($doctor->user);
        Repeater::fake();

        $component = Livewire::test(TreatmentPlansRelationManager::class, ['ownerRecord' => $patient, 'pageClass' => ViewClinicalRecord::class])
            ->callAction(TestAction::make('accept')->table($plan), data: ['signature' => $this->signature()])
            ->assertHasNoActionErrors()
            ->assertTableColumnStateSet('payment', 'Por sesión', $plan)
            ->assertActionHidden(TestAction::make('accept')->table($plan));

        // En el plan ya firmado, el precio no se cambia aunque se intente; la pieza sí. Lo nuevo queda por firmar.
        $component
            ->mountAction(TestAction::make('edit')->table($plan))
            ->assertFormFieldDisabled("items.record-{$item->id}.unit_price")
            ->assertFormFieldEnabled("items.record-{$item->id}.tooth")
            ->fillForm(['items' => [
                "record-{$item->id}" => ['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '46', 'surfaces' => 'O', 'quantity' => 1, 'unit_price' => 99, 'discount' => 0, 'sessions_planned' => 1, 'status' => 'pending'],
                'nuevo' => ['treatment_id' => $resin->id, 'description' => 'Curación con resina', 'tooth' => '47', 'surfaces' => 'O', 'quantity' => 1, 'unit_price' => 150, 'discount' => 0, 'sessions_planned' => 1, 'status' => 'pending'],
            ]])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertTableColumnStateSet('payment', 'Por sesión', $plan)
            ->assertTableColumnHasDescription('payment', '1 agregado por firmar', $plan);

        $this->assertSame(['46', '150.00'], [$item->fresh()->tooth, $item->fresh()->unit_price]);

        $component
            ->mountAction(TestAction::make('accept')->table($plan))
            ->assertMountedActionModalSee(['Aceptar lo agregado al plan', 'Curación con resina · pieza 47 (O): S/ 150.00'])
            ->assertMountedActionModalDontSee('Forma de pago')
            ->fillForm(['signature' => $this->signature()])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame([], $plan->fresh('items')->itemsToAccept()->all());
        $this->assertCount(2, $plan->signatures()->get());
    }

    private function signature(): string
    {
        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 20, 80, 280, 40, imagecolorallocate($image, 15, 23, 42));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** @return array{0: Doctor, 1: Patient} Paciente con una atención abierta y caries en la oclusal de 36. */
    private function patientWithCariesIn36(): array
    {
        $doctor = $this->doctorOffering(Treatment::factory()->create());
        $patient = Patient::factory()->create();
        $consultation = app(ConsultationService::class)->startWithoutAppointment($patient, $doctor->user);
        app(OdontogramService::class)->toggle($consultation->odontogram, OdontogramCondition::where('code', 'caries')->firstOrFail(), ToothState::Bad, 36, 'O');

        return [$doctor, $patient];
    }
}
