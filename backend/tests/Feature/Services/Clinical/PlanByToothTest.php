<?php

namespace Tests\Feature\Services\Clinical;

use App\Enums\AppointmentStatus;
use App\Enums\PlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Services\Clinical\PlanByTooth;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class PlanByToothTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    public function test_each_tooth_lists_the_open_work_of_its_plan_with_its_next_appointment(): void
    {
        $this->freezeMonday();
        $doctor = Doctor::factory()->create(['name' => 'Dra. Paredes']);
        $patient = Patient::factory()->create();
        $plan = $this->plan($patient, $doctor, TreatmentPlanStatus::Accepted);
        $endodontics = $this->item($plan, 'Endodoncia', '36', sessions: 2);
        $this->item($plan, 'Curación con resina', '36', surfaces: 'O');
        $this->item($plan, 'Puente', '34-36');
        $this->item($plan, 'Profilaxis', null);
        $this->item($plan, 'Extracción', '38', status: PlanItemStatus::Done);
        $this->item($this->plan($patient, $doctor, TreatmentPlanStatus::Cancelled), 'Corona', '11');
        $this->item($this->plan(Patient::factory()->create(), $doctor, TreatmentPlanStatus::Accepted), 'Corona', '26');

        // Solo cuenta lo que viene: ni lo que ya pasó ni lo cancelado.
        $next = $this->visit($endodontics, '2026-11-03 10:00', AppointmentStatus::Confirmed);
        $this->visit($endodontics, '2026-10-26 10:00', AppointmentStatus::Completed);
        $this->visit($endodontics, '2026-11-02 16:00', AppointmentStatus::Cancelled);
        $this->visit($endodontics, '2026-11-10 10:00', AppointmentStatus::Pending);

        $work = app(PlanByTooth::class)->for($patient->id);

        // El puente cuenta en las tres piezas; lo hecho, lo de un plan cancelado, lo de otra persona y lo sin pieza, en ninguna.
        $this->assertSame([34, 35, 36], collect($work)->keys()->sort()->values()->all());
        $this->assertSame(['Endodoncia', 'Curación con resina', 'Puente'], array_column($work[36], 'name'));
        $this->assertSame(['Endodoncia', 'Curación con resina (O)', 'Puente'], array_column($work[36], 'text'));
        $this->assertSame(['Por hacer', 'sesión 1 de 2'], [$work[36][0]['status'], $work[36][0]['session']]);
        $this->assertTrue($next->is($work[36][0]['appointment']['model']));
        $this->assertSame(['2026-11-03 10:00', 'Dra. Paredes'], [$work[36][0]['appointment']['at']->format('Y-m-d H:i'), $work[36][0]['appointment']['doctor']]);
        $this->assertNull($work[36][1]['appointment']);
        $this->assertNull($work[36][1]['session']);
    }

    public function test_of_a_budget_with_options_only_the_first_one_counts(): void
    {
        $doctor = Doctor::factory()->create();
        $patient = Patient::factory()->create();
        $crown = $this->plan($patient, $doctor, TreatmentPlanStatus::Proposed, ['option_group' => 'opciones-46']);
        $implant = $this->plan($patient, $doctor, TreatmentPlanStatus::Proposed, ['option_group' => 'opciones-46']);
        $this->item($crown, 'Corona', '46');
        $this->item($implant, 'Implante', '46');

        $this->assertSame(['Corona'], array_column(app(PlanByTooth::class)->for($patient->id)[46], 'name'));
    }

    /** @param list<int> $teeth */
    #[TestWith(['36', [36]])]
    #[TestWith(['11, 21', [11, 21]])]
    #[TestWith(['34-36', [34, 35, 36]])]
    #[TestWith(['13 al 23', [13, 12, 11, 21, 22, 23]])]
    #[TestWith(['85 a 83', [85, 84, 83]])]
    #[TestWith(['16 y 46', [16, 46]])]
    #[TestWith(['15-45', [15, 45]])]
    #[TestWith(['arcada superior', []])]
    #[TestWith(['136', []])]
    public function test_the_teeth_written_in_the_plan_include_every_tooth_of_a_span(string $written, array $teeth): void
    {
        $this->assertSame($teeth, PlanByTooth::teethOf($written));
    }

    /** @param array<string, mixed> $attributes */
    private function plan(Patient $patient, Doctor $doctor, TreatmentPlanStatus $status, array $attributes = []): TreatmentPlan
    {
        return TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'title' => 'Plan', 'status' => $status, ...$attributes]);
    }

    private function item(TreatmentPlan $plan, string $description, ?string $tooth, ?string $surfaces = null, int $sessions = 1, PlanItemStatus $status = PlanItemStatus::Pending): TreatmentPlanItem
    {
        return $plan->items()->create([
            'treatment_id' => Treatment::factory()->create()->id,
            'description' => $description,
            'tooth' => $tooth,
            'surfaces' => $surfaces,
            'unit_price' => 100,
            'sessions_planned' => $sessions,
            'status' => $status,
        ]);
    }

    private function visit(TreatmentPlanItem $item, string $at, AppointmentStatus $status): Appointment
    {
        return Appointment::factory()
            ->for($item->plan->patient)
            ->for($item->plan->doctor)
            ->at($at)
            ->create(['treatment_plan_item_id' => $item->id, 'status' => $status]);
    }
}
