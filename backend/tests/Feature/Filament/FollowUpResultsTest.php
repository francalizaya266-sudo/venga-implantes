<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentStatus;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Support\PatientSummary;
use App\Filament\Widgets\FollowUpsToday;
use App\Filament\Widgets\Reports\FollowUpRecovered;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\FollowUpContact;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Models\WhatsappMessage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\Concerns\ReadsNotifications;
use Tests\TestCase;

/**
 * Cada contacto de "Por hacer hoy" se cierra con lo que pasó: sale de la lista hasta su fecha, el presupuesto que no
 * interesa se cierra con el motivo, y en Dinero en espera se ve a quién se contactó, quién volvió y cuánto pagó.
 */
class FollowUpResultsTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase, ReadsNotifications;

    private Treatment $cleaning;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        $this->cleaning = Treatment::factory()->create(['name' => 'Limpieza dental']);
        $this->doctor = $this->doctorOffering($this->cleaning);
    }

    public function test_reception_writes_down_what_happened_and_the_patient_comes_back_on_the_agreed_date(): void
    {
        $rosa = $this->patient('Rosa', 'Quispe');
        $this->visit($rosa, '2026-10-27 10:00', AppointmentStatus::NoShow);
        $luis = $this->patient('Luis', 'Mamani');
        $this->visit($luis, '2026-10-29 10:00', AppointmentStatus::Cancelled);
        $this->actingAs($reception = User::factory()->reception()->create());

        Livewire::test(FollowUpsToday::class)
            ->assertSeeInOrder(['Faltaron o cancelaron', 'Luis Mamani', 'Rosa Quispe'])
            ->mountAction('result', ['topic' => FollowUpTopic::Missed->value, 'patient' => $rosa->id])
            ->assertMountedActionModalSee(['¿Qué pasó con Rosa?', 'Faltó o canceló'])
            ->setActionData(['result' => FollowUpResult::Later->value, 'later_days' => 15, 'note' => 'Cobra a fin de mes'])
            ->callMountedAction()
            ->assertHasNoErrors()
            ->assertNotified('Anotado: más adelante');

        $contact = FollowUpContact::query()->sole();
        $this->assertSame([$rosa->id, FollowUpTopic::Missed, FollowUpResult::Later, '2026-11-17', $this->doctor->id, 'Cobra a fin de mes', $reception->id], [
            $contact->patient_id, $contact->topic, $contact->result, $contact->next_contact_on->toDateString(), $contact->doctor_id, $contact->note, $contact->created_by_user_id,
        ]);

        // Hasta su fecha no sale, pero se dice que sigue ahí; la lista completa la muestra igual.
        Livewire::test(FollowUpsToday::class)
            ->assertSee('Luis Mamani')
            ->assertDontSee('Rosa Quispe')
            ->assertSee(['1 ya contactado vuelve a salir en la fecha acordada.', 'Ver los 2']);

        // El día acordado vuelve, con lo que se habló.
        $this->travelTo(now()->addDays(15));
        Livewire::test(FollowUpsToday::class)->assertSeeInOrder(['Rosa Quispe', 'Pidió que le escribamos más adelante, el lun. 2 nov.']);
    }

    public function test_the_modal_says_what_happens_before_writing_it_down(): void
    {
        $rosa = $this->patient('Rosa', 'Quispe');
        $this->visit($rosa, '2026-10-27 10:00', AppointmentStatus::NoShow);
        $this->actingAs(User::factory()->reception()->create());

        $modal = Livewire::test(FollowUpsToday::class)->mountAction('result', ['topic' => FollowUpTopic::Missed->value, 'patient' => $rosa->id]);

        $modal->set('mountedActions.0.data.result', FollowUpResult::NoAnswer->value)
            ->assertMountedActionModalSee('Vuelve a salir aquí el jueves 5 de noviembre.');
        $modal->set('mountedActions.0.data.result', FollowUpResult::Booked->value)
            ->assertMountedActionModalSee('Si para el lunes 16 de noviembre todavía no tiene cita, vuelve a salir aquí.');
        $modal->set('mountedActions.0.data.result', FollowUpResult::Declined->value)
            ->assertMountedActionModalSee(['¿Por qué?', 'El precio', 'Deja de salir aquí por 6 meses'])
            ->callMountedAction()
            ->assertHasActionErrors(['reason' => 'required']);
    }

    public function test_a_budget_the_patient_does_not_want_is_closed_with_the_reason(): void
    {
        $ana = $this->patient('Ana', 'Flores');
        $budget = TreatmentPlan::create(['patient_id' => $ana->id, 'doctor_id' => $this->doctor->id, 'status' => TreatmentPlanStatus::Proposed, 'proposed_at' => now()->subDays(10)]);
        $budget->items()->create(['description' => 'Implante dental', 'unit_price' => 3500]);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(FollowUpsToday::class)
            ->assertSeeInOrder(['Presupuestos sin respuesta', 'Ana Flores'])
            ->callAction('result', ['result' => FollowUpResult::Declined->value, 'reason' => FollowUpReason::Price->value], ['topic' => FollowUpTopic::Proposed->value, 'patient' => $ana->id])
            ->assertHasNoErrors()
            ->assertNotified('Anotado: no le interesa')
            ->assertDontSee('Presupuestos sin respuesta');

        $this->assertSame(TreatmentPlanStatus::Cancelled, $budget->refresh()->status);
        $this->assertStringContainsString('Cancelado: el paciente no lo aceptó (el precio)', (string) $budget->notes);

        // El presupuesto ya se cerró: si el doctor le presenta otro, se le vuelve a escribir sin esperar seis meses.
        $contact = FollowUpContact::query()->sole();
        $this->assertSame([$budget->id, $this->doctor->id, FollowUpReason::Price, '2026-11-02'], [$contact->treatment_plan_id, $contact->doctor_id, $contact->reason, $contact->next_contact_on->toDateString()]);
    }

    public function test_who_said_they_would_book_and_has_no_visit_yet_is_offered_to_book_now(): void
    {
        $jose = $this->patient('José', 'Condori', ['last_visit_at' => now()->subMonths(7)]);
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(FollowUpsToday::class)
            ->assertSeeInOrder(['Para su control', 'José Condori'])
            ->callAction('result', ['result' => FollowUpResult::Booked->value], ['topic' => FollowUpTopic::Checkup->value, 'patient' => $jose->id])
            ->assertHasNoErrors()
            ->assertDontSee('José Condori');

        $this->assertSame('2026-11-16', FollowUpContact::query()->sole()->next_contact_on->toDateString());
        $notice = $this->lastNotification();
        $this->assertSame(['Anotado: agendó', 'José todavía no tiene cita: créala ahora para que no se pierda.'], [$notice['title'], $notice['body']]);
        $this->assertSame([['Crear su cita', AppointmentResource::newUrl(['patient' => $jose->id])]], array_map(fn (array $action) => [$action['label'], $action['url']], $notice['actions']));
    }

    public function test_the_month_shows_who_was_contacted_who_came_back_and_what_they_paid(): void
    {
        $this->actingAs($admin = User::factory()->admin()->create());

        // Rosa faltó; se le llamó, dijo que más adelante, pero a los tres días pidió cita, vino y pagó.
        $rosa = $this->patient('Rosa', 'Quispe');
        $this->visit($rosa, '2026-10-27 10:00', AppointmentStatus::NoShow);
        $this->contact($rosa, FollowUpTopic::Missed, FollowUpResult::Later, '2026-11-02 09:00', $admin);
        $this->travelTo('2026-11-05 10:00');
        $this->visit($rosa, '2026-11-10 10:00', AppointmentStatus::Completed);
        Payment::factory()->for($rosa)->create(['amount' => 120, 'paid_at' => '2026-11-10 10:40']);
        // Lo que pagó antes del contacto no cuenta.
        Payment::factory()->for($rosa)->create(['amount' => 50, 'paid_at' => '2026-10-27 09:00']);

        // A Luis solo se le escribió por WhatsApp: cuenta como contacto, aunque nadie anotó qué pasó.
        $luis = $this->patient('Luis', 'Mamani');
        $this->visit($luis, '2026-10-29 10:00', AppointmentStatus::Cancelled);
        WhatsappMessage::create(['account_id' => $luis->account_id, 'patient_id' => $luis->id, 'template_key' => MessageTemplateKey::MissedVisit, 'phone' => '+51987654321', 'status' => MessageStatus::Sent, 'sent_at' => '2026-11-03 11:00']);

        // A Ana no le interesa el implante por el precio.
        $ana = $this->patient('Ana', 'Flores');
        $this->contact($ana, FollowUpTopic::Proposed, FollowUpResult::Declined, '2026-11-04 16:00', $admin, FollowUpReason::Price);

        // Del mes pasado: no es de este período.
        $this->contact($this->patient('Pedro', 'Huamán'), FollowUpTopic::Checkup, FollowUpResult::NoAnswer, '2026-10-20 10:00', $admin);

        $this->travelTo('2026-11-20 10:00');

        Livewire::test(FollowUpRecovered::class, ['pageFilters' => ['period' => 'month']])
            ->assertSeeInOrder(['Seguimiento', 'Del 1 al 20 de noviembre de 2026', 'Contactos', '3', 'Volvieron', '1', 'Pagaron desde el contacto', 'S/ 120.00'])
            ->assertSee('Qué pasó: más adelante (1), no le interesa (1) y sin resultado anotado (1).')
            ->assertSee('Por qué no les interesa: el precio (1).')
            ->assertSeeInOrder(['04/11', 'Ana Flores', 'Presupuesto sin respuesta', 'No le interesa: el precio', 'Todavía no', '—'])
            ->assertSeeInOrder(['03/11', 'Luis Mamani', 'Faltó o canceló', 'Se le escribió por WhatsApp', 'Todavía no'])
            ->assertSeeInOrder(['02/11', 'Rosa Quispe', 'Faltó o canceló', 'Más adelante', 'Vino el 10 nov.', 'S/ 120.00'])
            ->assertDontSee('Pedro Huamán');

        // Es de todo el consultorio: con un doctor elegido no se muestra.
        Livewire::test(FollowUpRecovered::class, ['pageFilters' => ['period' => 'month', 'doctor' => $this->doctor->id]])
            ->assertDontSee('Pagaron desde el contacto');
    }

    public function test_only_the_administration_sees_the_month_and_doctors_do_not_write_results(): void
    {
        $this->actingAs(User::factory()->reception()->create());
        $this->assertFalse(FollowUpRecovered::canView());
        $this->assertTrue(auth()->user()->can('create', FollowUpContact::class));

        $this->actingAs($this->doctor->user ?? User::factory()->doctor()->create());
        $this->assertFalse(FollowUpRecovered::canView());
        $this->assertFalse(auth()->user()->can('create', FollowUpContact::class));

        $this->actingAs(User::factory()->admin()->create());
        $this->assertTrue(FollowUpRecovered::canView());
    }

    public function test_the_patient_file_says_what_was_said_last_time(): void
    {
        $rosa = $this->patient('Rosa', 'Quispe');
        $this->visit($rosa, '2026-10-27 10:00', AppointmentStatus::NoShow);
        $this->actingAs($reception = User::factory()->reception()->create());
        $this->contact($rosa, FollowUpTopic::Missed, FollowUpResult::NoAnswer, '2026-11-02 08:00', $reception);

        $this->assertStringContainsString('sigue sin otra cita · no contestó el lun. 2 nov.', (string) PatientSummary::nextStep($rosa, $reception)['detail']);
    }

    private function contact(Patient $patient, FollowUpTopic $topic, FollowUpResult $result, string $at, User $by, ?FollowUpReason $reason = null): FollowUpContact
    {
        return FollowUpContact::factory()->for($patient)->create([
            'topic' => $topic,
            'result' => $result,
            'reason' => $reason,
            'contacted_at' => $at,
            'next_contact_on' => now()->addDays(15)->toDateString(),
            'created_by_user_id' => $by->id,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function patient(string $firstName, string $lastName, array $attributes = []): Patient
    {
        // Con fecha fija: si a alguno le toca cumplir años ese lunes, sale en "Cumpleaños de hoy".
        return Patient::factory()->create(['first_name' => $firstName, 'last_name' => $lastName, 'birth_date' => '1990-05-15', ...$attributes]);
    }

    private function visit(Patient $patient, string $when, AppointmentStatus $status): Appointment
    {
        return Appointment::factory()->for($this->doctor)->for($this->cleaning)->for($patient)->at($when)->create(['status' => $status]);
    }
}
