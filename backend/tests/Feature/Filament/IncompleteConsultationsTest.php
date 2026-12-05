<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationGap;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Consultations\Pages\ListConsultations;
use App\Filament\Widgets\FollowUpsToday;
use App\Filament\Widgets\OpenConsultations;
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
use App\Services\Clinical\ConsultationGaps;
use Carbon\CarbonImmutable;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class IncompleteConsultationsTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        // Lunes 2 de noviembre de 2026, 8:00.
        $this->freezeMonday();
        $this->doctor = Doctor::factory()->withSchedule()->create(['name' => 'Dra. Ana Torres']);
    }

    public function test_each_kind_of_visit_asks_only_for_what_its_record_needs(): void
    {
        $evaluation = Treatment::factory()->evaluation()->create();
        $extraction = Treatment::factory()->create(['name' => 'Extracción de tercera molar']);
        $endodontics = Treatment::factory()->create(['name' => 'Endodoncia']);
        $control = Treatment::factory()->create(['name' => 'Control post extracción']);
        $implant = Treatment::factory()->create(['name' => 'Implante']);

        // La evaluación: se diagnostica aquí, así que pide examen y diagnóstico; no hay evolución que escribir.
        $blankEvaluation = $this->visit($evaluation, '2026-10-30 10:00');
        // La que se hizo bien no aparece.
        $origin = $this->visit($evaluation, '2026-10-20 10:00', ['clinical_exam' => 'Caries profunda en 46.']);
        $this->diagnose($origin, 'K02.1', '46');

        // Sesión del plan: el diagnóstico ya está donde se armó el plan. La pieza llega sola: no es una nota.
        $session = $this->visit($endodontics, '2026-10-30 11:00', ['procedure_details' => ['tooth' => '46']], patient: $origin->patient);
        $session->planItems()->attach($this->planItem($origin->patient, $endodontics, $origin));
        // Con un plan armado sin atención (sin diagnóstico en ninguna parte), lo pide.
        $undiagnosedSession = $this->visit($endodontics, '2026-10-30 12:00', ['procedures' => 'Instrumentación y medicación con hidróxido de calcio.']);
        $undiagnosedSession->planItems()->attach($this->planItem($undiagnosedSession->patient, $endodontics));

        // El control no pide diagnóstico (es el del tratamiento), pero sí cómo va.
        $this->visit($control, '2026-10-30 15:00', ['procedures' => 'Cicatrización normal. Se retiran puntos.']);

        // La extracción sin indicaciones ni receta: después de una cirugía no pueden faltar.
        $extractionWithoutCare = $this->visit($extraction, '2026-10-30 16:00', ['clinical_exam' => 'Tercera molar semierupcionada.', 'procedures' => 'Extracción sin complicaciones.'], done: [$extraction]);
        $this->diagnose($extractionWithoutCare, 'K01.1', '38');
        // Con la receta basta.
        $prescribed = $this->visit($extraction, '2026-10-30 17:00', ['clinical_exam' => 'Resto radicular.', 'procedures' => 'Extracción del resto radicular.'], done: [$extraction]);
        $this->diagnose($prescribed, 'K08.3', '28');
        $prescribed->prescriptions()->create(['patient_id' => $prescribed->patient_id, 'doctor_id' => $this->doctor->id, 'issued_at' => now()])
            ->items()->create(['medication' => 'Ibuprofeno 400 mg', 'instructions' => '1 tableta cada 8 horas por 3 días']);

        // En la sesión del implante en la que se pone la corona no hay cuidados de cirugía que dar.
        $crown = $this->visit($implant, '2026-10-31 10:00', ['procedures' => 'Corona atornillada sobre el implante.'], done: [$implant], patient: $origin->patient);
        $crown->planItems()->attach($this->planItem($origin->patient, $implant, $origin));

        // Una urgencia en la que solo se examinó y se diagnosticó: no se hizo nada que evolucionar.
        $urgency = $this->visit(null, '2026-10-31 11:00', ['clinical_exam' => 'Absceso en 36.']);
        $this->diagnose($urgency, 'K04.7', '36');

        // Lo que no se revisa: la que sigue abierta y la de hace más de un mes.
        $this->visit($evaluation, '2026-11-02 07:30', closedAt: null);
        $this->visit($evaluation, '2026-09-15 10:00');

        $gaps = collect(app(ConsultationGaps::class)->recent())->map(fn (array $entry) => $entry['gaps'])->all();

        $this->assertEqualsCanonicalizing([$blankEvaluation->id, $session->id, $undiagnosedSession->id, $extractionWithoutCare->id], array_keys($gaps));
        $this->assertSame([ConsultationGap::Exam, ConsultationGap::Diagnosis], $gaps[$blankEvaluation->id]);
        $this->assertSame([ConsultationGap::Note], $gaps[$session->id]);
        $this->assertSame([ConsultationGap::Diagnosis], $gaps[$undiagnosedSession->id]);
        $this->assertSame([ConsultationGap::Indications], $gaps[$extractionWithoutCare->id]);
    }

    public function test_a_surgery_with_its_own_consent_text_stays_incomplete_until_the_patient_signs(): void
    {
        $implant = Treatment::factory()->create(['name' => 'Implante']);
        $template = ConsentTemplate::create(['name' => 'Consentimiento para implante', 'treatment_id' => $implant->id, 'body' => 'Implante de {paciente}.']);
        $surgery = $this->visit($implant, '2026-10-20 09:00', [
            'clinical_exam' => 'Brecha en 36 con encía sana.',
            'procedures' => 'Colocación de implante en 36.',
            'procedure_details' => ['tooth' => '36', 'brand' => 'Straumann BLT', 'lot' => 'ST-2291'],
            'indications' => 'Frío las primeras horas y dieta blanda.',
        ], done: [$implant]);
        $this->diagnose($surgery, 'K08.1', '36');
        // El consentimiento general (el del catálogo) no deja una atención incompleta: se pide al terminar.
        $cleaning = $this->visit(Treatment::factory()->create(['name' => 'Limpieza dental']), '2026-10-21 09:00', ['clinical_exam' => 'Sarro supragingival.', 'procedures' => 'Profilaxis.']);
        $this->diagnose($cleaning, 'K03.6', '');

        $gaps = app(ConsultationGaps::class)->recent();
        $this->assertSame([ConsultationGap::Consent], $gaps[$surgery->id]['gaps']);
        $this->assertArrayNotHasKey($cleaning->id, $gaps);
        // Pasaron más de 24 horas, pero el consentimiento todavía se puede firmar en su ficha.
        $this->assertNull($gaps[$surgery->id]['reopens_until']);
        $this->assertTrue(ConsultationGaps::canStillBeCompleted($gaps[$surgery->id]));

        Consent::create(['patient_id' => $surgery->patient_id, 'consent_template_id' => $template->id, 'treatment_id' => $implant->id, 'title' => $template->name, 'body_snapshot' => 'Firmado.', 'signer_name' => $surgery->patient->full_name, 'signed_at' => now()]);

        $this->assertArrayNotHasKey($surgery->id, app(ConsultationGaps::class)->recent());
    }

    public function test_the_incomplete_tab_lists_what_each_one_lacks_and_counts_what_can_still_be_completed(): void
    {
        $evaluation = Treatment::factory()->evaluation()->create();
        $endodontics = Treatment::factory()->create(['name' => 'Endodoncia']);

        // Terminada ayer a las 17:40: se puede reabrir hasta hoy a las 17:40.
        $yesterday = $this->visit(null, '2026-11-01 17:00', ['clinical_exam' => 'Fractura del borde de 11.'], closedAt: '2026-11-01 17:40', patient: $this->patient('Rosa', 'Quispe'));
        // De la semana pasada: ya no se puede reabrir, pero queda a la vista.
        $lastWeek = $this->visit($endodontics, '2026-10-28 10:00', patient: $this->patient('Luis', 'Paz'));
        $lastWeek->planItems()->attach($this->planItem($lastWeek->patient, $endodontics, diagnosed: true));
        $complete = $this->visit(null, '2026-11-01 16:00', ['clinical_exam' => 'Absceso en 36.'], patient: $this->patient('Eva', 'Sol'));
        $this->diagnose($complete, 'K04.7', '36');
        // De otra doctora: no es de las que a esta le toca completar.
        $colleague = Doctor::factory()->withSchedule()->create(['name' => 'Dr. Luis Rojas']);
        $colleagues = $this->visit($evaluation, '2026-11-01 16:00', closedAt: '2026-11-01 16:40', doctor: $colleague, patient: $this->patient('Rut', 'Mar'));

        $this->actingAs($this->doctor->user);

        $list = Livewire::test(ListConsultations::class, ['activeTab' => 'incomplete'])
            // Primero la que todavía se puede completar: es la que cuenta el número de la pestaña.
            ->assertCanSeeTableRecords([$yesterday, $lastWeek], inOrder: true)
            ->assertCanNotSeeTableRecords([$complete, $colleagues])
            ->assertTableColumnVisible('gaps')
            ->assertTableColumnHidden('closed_at')
            ->assertSeeInOrder(['Rosa Quispe', 'Diagnóstico', 'Se puede reabrir hasta hoy a las 17:40.'])
            ->assertSeeInOrder(['Luis Paz', 'Nota de evolución', 'Ya no se puede reabrir: pasaron 24 horas.']);

        $this->assertSame('1', (string) $list->instance()->getTabs()['incomplete']->getBadge());

        // En las demás pestañas va el estado, como siempre.
        $list->set('activeTab', 'all')->assertTableColumnHidden('gaps')->assertTableColumnVisible('closed_at');

        // El administrador ve las de todos los doctores, y cuenta las dos que todavía se pueden reabrir.
        $this->actingAs(User::factory()->admin(isDentist: true)->create());

        $admin = Livewire::test(ListConsultations::class, ['activeTab' => 'incomplete'])
            ->assertCanSeeTableRecords([$yesterday, $colleagues, $lastWeek])
            ->assertSeeInOrder(['Rut Mar', 'Dr. Luis Rojas', 'Examen clínico', 'Diagnóstico', 'Se puede reabrir hasta hoy a las 16:40.']);

        $this->assertSame('2', (string) $admin->instance()->getTabs()['incomplete']->getBadge());
    }

    public function test_finishing_warns_what_the_record_of_this_visit_still_lacks(): void
    {
        $extraction = Treatment::factory()->create(['name' => 'Extracción de tercera molar']);
        $surgery = $this->visit($extraction, '2026-11-02 08:00', ['chief_complaint' => 'Dolor en la muela del juicio.'], done: [$extraction], closedAt: null);
        $this->actingAs($this->doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $surgery->getRouteKey()])
            ->mountAction('close')
            ->assertMountedActionModalSee([
                'Revisa antes de terminar',
                'Falta el examen clínico.',
                'Falta el diagnóstico.',
                'Falta la nota de evolución: qué se hizo y cómo fue.',
                'Faltan las indicaciones para después de la cirugía (o la receta).',
            ]);

        // En un control el diagnóstico es el del tratamiento: no se pide de nuevo.
        $checkup = $this->visit(Treatment::factory()->create(['name' => 'Control post extracción']), '2026-11-02 08:30', ['procedures' => 'Cicatrización normal.'], closedAt: null);

        Livewire::test(EditConsultation::class, ['record' => $checkup->getRouteKey()])
            ->mountAction('close')
            ->assertMountedActionModalDontSee(['Falta el diagnóstico.', 'Falta el examen clínico.', 'Falta la nota de evolución']);
    }

    public function test_the_doctor_sees_on_today_what_they_can_still_reopen_and_the_admin_what_others_left(): void
    {
        $evaluation = Treatment::factory()->evaluation()->create();
        $dentist = User::factory()->admin(isDentist: true)->create();
        $this->doctor->update(['user_id' => $dentist->id, 'name' => 'Dr. Jassmanny Vega']);
        $this->visit($evaluation, '2026-11-01 17:00', ['clinical_exam' => 'Encías inflamadas.'], closedAt: '2026-11-01 17:40', patient: $this->patient('Rosa', 'Quispe'));
        $colleague = Doctor::factory()->withSchedule()->create(['name' => 'Dra. Ana Torres']);
        $this->visit($evaluation, '2026-11-01 16:00', closedAt: '2026-11-01 16:40', doctor: $colleague, patient: $this->patient('Luis', 'Paz'));
        $this->actingAs($dentist);

        // Sin atenciones abiertas, la tarjeta aparece igual: lo que falta solo se completa hoy.
        $this->assertTrue(OpenConsultations::canView());
        Livewire::test(OpenConsultations::class)
            ->assertSee(['Atenciones por completar', 'Rosa Quispe', 'Le falta el diagnóstico · puedes reabrirla hasta hoy a las 17:40', 'Completar'])
            ->assertDontSee(['Luis Paz', 'Terminadas a las que les falta algo']);

        // Las de los demás, en "Por hacer hoy"; las suyas no se cuentan dos veces.
        Livewire::test(FollowUpsToday::class)
            ->assertSeeInOrder(['Atenciones de otros doctores con la historia incompleta', 'Luis Paz (Dra. Ana Torres, le faltan el examen clínico y el diagnóstico).'])
            ->assertSeeHtml('href="'.e(ConsultationResource::getUrl('index', ['tab' => 'incomplete'])).'"')
            ->assertDontSee('Rosa Quispe');

        // Pasadas las 24 horas ya no se pueden reabrir: dejan Hoy y quedan en la lista.
        $this->travelTo(CarbonImmutable::parse('2026-11-02 17:45'));

        $this->assertFalse(OpenConsultations::canView());
        Livewire::test(FollowUpsToday::class)->assertDontSee('historia incompleta');
    }

    /**
     * Una visita terminada (o abierta, con closedAt null): su cita si tiene tratamiento, lo escrito en la historia
     * y lo marcado como hecho.
     *
     * @param  array<string, mixed>  $written
     * @param  list<Treatment>  $done
     */
    private function visit(?Treatment $treatment, string $at, array $written = [], array $done = [], string|false|null $closedAt = false, ?Doctor $doctor = null, ?Patient $patient = null): Consultation
    {
        $doctor ??= $this->doctor;
        $patient ??= Patient::factory()->create();
        $attendedAt = CarbonImmutable::parse($at);
        $appointment = $treatment
            ? Appointment::factory()->for($doctor)->for($treatment)->for($patient)->at($at)->create(['status' => AppointmentStatus::Completed])
            : null;

        $consultation = Consultation::factory()->for($doctor)->for($patient)->create([
            'appointment_id' => $appointment?->id,
            'attended_at' => $attendedAt,
            'chief_complaint' => 'Motivo de la visita.',
            'clinical_exam' => null,
            'procedures' => null,
            ...$written,
            'closed_at' => $closedAt === false ? $attendedAt->addMinutes(40) : $closedAt,
        ]);
        $consultation->treatments()->attach(collect($done)->pluck('id'));

        return $consultation;
    }

    private function diagnose(Consultation $consultation, string $code, string $tooth): void
    {
        $consultation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', $code)->value('id'), 'tooth' => $tooth]);
    }

    /** Un procedimiento de un plan aceptado; armado en una atención (con su diagnóstico) o sin ella. */
    private function planItem(Patient $patient, Treatment $treatment, ?Consultation $madeIn = null, bool $diagnosed = false): TreatmentPlanItem
    {
        if ($diagnosed && $madeIn === null) {
            $madeIn = $this->visit(Treatment::factory()->evaluation()->create(), '2026-09-01 10:00', ['clinical_exam' => 'Caries profunda.'], patient: $patient);
            $this->diagnose($madeIn, 'K02.1', '46');
        }

        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $this->doctor->id, 'consultation_id' => $madeIn?->id, 'title' => 'Plan', 'status' => TreatmentPlanStatus::InProgress, 'accepted_at' => now()->subMonth()]);

        return $plan->items()->create(['treatment_id' => $treatment->id, 'description' => $treatment->name, 'tooth' => '46', 'unit_price' => 400, 'sessions_planned' => 2, 'accepted_at' => now()->subMonth()]);
    }

    /** Paciente con fecha de nacimiento fija: uno al azar podría cumplir años hoy. */
    private function patient(string $firstName, string $lastName): Patient
    {
        return Patient::factory()->create(['first_name' => $firstName, 'last_name' => $lastName, 'birth_date' => '1980-05-15']);
    }
}
