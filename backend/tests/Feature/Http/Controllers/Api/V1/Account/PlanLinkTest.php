<?php

namespace Tests\Feature\Http\Controllers\Api\V1\Account;

use App\Enums\MagicLinkPurpose;
use App\Enums\TreatmentPlanStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RememberedDevice;
use App\Models\TreatmentPlan;
use App\Services\Access\MagicLinkService;
use App\Services\Clinical\TreatmentPlanService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/** El enlace del presupuesto que llega por WhatsApp: lo muestra en el celular y, al verse, lo anota para el seguimiento. */
class PlanLinkTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Patient $patient;

    private Doctor $doctor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        $this->withCredentials();
        $this->patient = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Quispe']);
        $this->doctor = Doctor::factory()->create(['name' => 'Dra. Ana Torres']);
    }

    public function test_opening_the_link_shows_what_the_budget_includes_how_to_pay_and_until_when_without_noting_it(): void
    {
        $plan = $this->budget();
        $token = $this->linkTo($plan);

        $this->getJson(route('api.v1.links.show', $token))
            ->assertOk()
            ->assertJsonPath('data.kind', 'plan')
            ->assertJsonPath('data.title', 'Hola, Rosa')
            ->assertJsonPath('data.plan.who', 'Rosa Quispe')
            ->assertJsonPath('data.plan.doctor', 'Dra. Ana Torres')
            ->assertJsonPath('data.plan.date', '2 de noviembre de 2026')
            ->assertJsonPath('data.plan.state', 'open')
            ->assertJsonPath('data.plan.state_text', 'Vale hasta el 2 de diciembre.')
            ->assertJsonPath('data.plan.options', [[
                'name' => 'Plan de tratamiento',
                'total' => 'S/ 800.00',
                'facts' => '3 semanas · 3 sesiones',
                'lines' => [
                    ['label' => 'Curación con resina en el primer molar inferior izquierdo (pieza 36), cara oclusal', 'price' => 'S/ 150.00', 'includes' => []],
                    ['label' => 'Endodoncia en el primer molar inferior derecho (pieza 46) · 2 sesiones', 'price' => 'S/ 650.00', 'includes' => []],
                ],
                // Sin paquete, puede elegir cualquiera al firmar.
                'payment' => [
                    'Por sesión: pagas lo de cada sesión al terminarla.',
                    'Pago único: pagas todo al empezar y las sesiones ya quedan pagadas.',
                    'En cuotas: una inicial y una cuota al mes, sin pagar cada sesión aparte.',
                ],
                'signed' => false,
            ]])
            ->assertJsonPath('meta.title', fn (string $title) => str_starts_with($title, 'Tu presupuesto'))
            ->assertJsonPath('meta.noindex', true);

        // La vista previa de WhatsApp también lo abre: abrirlo no cuenta como visto ni recuerda el celular.
        $this->assertNull($plan->fresh()->viewed_at);
        $this->assertNull($this->patient->account->fresh()->phone_verified_at);
        $this->assertSame(0, RememberedDevice::count());
    }

    public function test_the_page_notes_the_first_and_the_last_time_the_patient_saw_it_without_changing_the_budget(): void
    {
        $plan = $this->budget();
        $token = $this->linkTo($plan);
        $updatedAt = $plan->fresh()->updated_at;
        $changes = AuditLog::count();

        $this->travelTo(now()->setTime(20, 15));
        $this->postJson(route('api.v1.links.seen', $token))->assertNoContent();

        $this->travelTo(now()->addDays(2)->setTime(9, 5));
        $this->postJson(route('api.v1.links.seen', $token))->assertNoContent();

        $plan->refresh();
        $this->assertSame(['2026-11-02 20:15', '2026-11-04 09:05'], [$plan->viewed_at->format('Y-m-d H:i'), $plan->last_viewed_at->format('Y-m-d H:i')]);
        // Verlo no es un cambio del presupuesto: no pasa por su historial.
        $this->assertTrue($plan->updated_at->equalTo($updatedAt));
        $this->assertSame($changes, AuditLog::count());
    }

    public function test_the_link_of_a_budget_with_options_shows_all_of_them_and_seeing_it_counts_for_each(): void
    {
        [$implant, $bridge] = $this->implantOrBridge();
        $token = $this->linkTo($implant);

        $this->getJson(route('api.v1.links.show', $token))
            ->assertOk()
            ->assertJsonPath('data.plan.options.*.name', ['Opción 1: Implante', 'Opción 2: Puente fijo'])
            ->assertJsonPath('data.plan.options.*.total', ['S/ 4,700.00', 'S/ 2,400.00'])
            ->assertJsonPath('data.plan.options.*.facts', ['4 a 6 meses · 4 sesiones', '3 semanas · 3 sesiones']);

        $this->postJson(route('api.v1.links.seen', $token))->assertNoContent();

        $this->assertNotNull($implant->fresh()->viewed_at);
        $this->assertNotNull($bridge->fresh()->viewed_at);
    }

    public function test_once_the_patient_chooses_an_option_the_link_shows_that_one_and_how_it_is_paid(): void
    {
        [$implant, $bridge] = $this->implantOrBridge();
        $token = $this->linkTo($implant);
        app(TreatmentPlanService::class)->accept($bridge);

        $this->getJson(route('api.v1.links.show', $token))
            ->assertOk()
            ->assertJsonPath('data.plan.state', 'accepted')
            ->assertJsonPath('data.plan.state_text', 'Lo aceptaste el 2 de noviembre.')
            ->assertJsonCount(1, 'data.plan.options')
            ->assertJsonPath('data.plan.options.0.name', 'Puente fijo')
            ->assertJsonPath('data.plan.options.0.payment', ['Por sesión. Paga lo de cada sesión al terminarla.'])
            ->assertJsonPath('data.plan.options.0.signed', true);
    }

    public function test_a_closed_budget_and_one_whose_price_expired_say_so_and_the_link_ends_after_sixty_days(): void
    {
        $declined = $this->budget();
        $closedToken = $this->linkTo($declined);
        app(TreatmentPlanService::class)->decline($declined, 'el paciente no lo aceptó');
        $token = $this->linkTo($this->budget());

        $this->getJson(route('api.v1.links.show', $closedToken))
            ->assertJsonPath('data.plan.state', 'closed')
            ->assertJsonPath('data.plan.state_text', 'Este presupuesto se cerró. Si quieres retomarlo, escríbenos y lo vemos.');

        $this->travelTo('2026-12-03 09:00');
        $this->getJson(route('api.v1.links.show', $token))
            ->assertJsonPath('data.plan.state', 'expired')
            ->assertJsonPath('data.plan.state_text', 'Su precio venció el 2 de diciembre. Escríbenos y te lo actualizamos.');

        $this->travelTo('2027-01-01 09:00');
        $this->getJson(route('api.v1.links.show', $token))->assertOk()->assertJsonPath('data', ['kind' => 'expired']);
        $this->postJson(route('api.v1.links.seen', $token))->assertNotFound();
    }

    public function test_the_link_of_a_budget_only_shows_it_it_does_not_open_my_account_or_touch_appointments(): void
    {
        $token = $this->linkTo($this->budget());
        $appointment = Appointment::factory()->for($this->patient)->at('2026-11-04 10:00')->create();
        $appointmentToken = basename(app(MagicLinkService::class)->issue($this->patient->account, MagicLinkPurpose::Appointment, $appointment));

        $this->postJson(route('api.v1.links.enter', $token))->assertNotFound();
        $this->postJson(route('api.v1.links.confirm', $token))->assertNotFound();
        $this->getJson(route('api.v1.links.change', $token))->assertNotFound();
        $this->assertSame(0, RememberedDevice::count());

        // Y el de una cita no anota nada como visto.
        $this->postJson(route('api.v1.links.seen', $appointmentToken))->assertNotFound();
        $this->postJson(route('api.v1.links.seen', str_repeat('x', 32)))->assertNotFound();
    }

    /** Una curación en la 36 y una endodoncia en la 46, presentado hoy. */
    private function budget(): TreatmentPlan
    {
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'duration' => '3 semanas', 'status' => TreatmentPlanStatus::Proposed]);
        $plan->items()->create(['description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150, 'sort_order' => 1]);
        $plan->items()->create(['description' => 'Endodoncia', 'tooth' => '46', 'unit_price' => 650, 'sessions_planned' => 2, 'sort_order' => 2]);

        return $plan;
    }

    /** @return array{0: TreatmentPlan, 1: TreatmentPlan} Opción 1, un implante en la 36; opción 2, un puente del 35 al 37. */
    private function implantOrBridge(): array
    {
        $implant = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'title' => 'Implante', 'duration' => '4 a 6 meses', 'status' => TreatmentPlanStatus::Proposed]);
        $implant->items()->create(['description' => 'Implante dental', 'tooth' => '36', 'unit_price' => 3500, 'sessions_planned' => 2, 'sort_order' => 1]);
        $implant->items()->create(['description' => 'Corona sobre implante', 'tooth' => '36', 'unit_price' => 1200, 'sessions_planned' => 2, 'sort_order' => 2]);

        $bridge = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'option_group' => app(TreatmentPlanService::class)->optionGroup($implant), 'title' => 'Puente fijo', 'duration' => '3 semanas', 'status' => TreatmentPlanStatus::Proposed]);
        $bridge->items()->create(['description' => 'Puente fijo de 3 piezas', 'tooth' => '35', 'unit_price' => 2400, 'sessions_planned' => 3]);

        return [$implant, $bridge];
    }

    private function linkTo(TreatmentPlan $plan): string
    {
        return basename(app(MagicLinkService::class)->issueForPlan($this->patient->account, $plan));
    }
}
