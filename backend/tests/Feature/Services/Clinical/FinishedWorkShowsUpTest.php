<?php

namespace Tests\Feature\Services\Clinical;

use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\OdontogramCondition;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\OdontogramService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Al terminar la atención, lo hecho se ve en todos lados: el odontograma muestra tratado lo que se terminó, la cita
 * que quedaba para eso pasa a lo que sigue y la ficha dice que vino, aunque fuera sin cita o antes de su hora.
 */
class FinishedWorkShowsUpTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    private TreatmentPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();

        $this->doctor = $this->doctorOffering(...Treatment::query()->whereIn('slug', ['curacion-con-resina', 'endodoncia', 'extraccion-simple'])->get());
        $this->patient = Patient::factory()->create(['first_visit_at' => null, 'last_visit_at' => null]);
        $this->plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => now()->subWeek()]);
    }

    public function test_a_finished_filling_shows_its_face_restored_and_leaves_the_rest_of_the_mouth_as_it_was(): void
    {
        $visit = $this->walkIn();
        $this->mark($visit, 'caries', 16, 'O');
        $this->mark($visit, 'caries', 26, 'M');
        $visit->planItems()->attach($this->item('curacion-con-resina', '16', 'O'));
        $this->item('curacion-con-resina', '26', 'M');

        $settled = $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame(['16 (O)'], $settled['treated']);
        $this->assertSame(['16 O restauracion good', '26 M caries bad'], $this->marks($visit));
    }

    public function test_a_deep_caries_waits_for_its_root_canal_before_showing_as_treated(): void
    {
        $first = $this->walkIn();
        $this->mark($first, 'caries', 36, 'O', 'CDP');
        $filling = $this->item('curacion-con-resina', '36', 'O');
        $rootCanal = $this->item('endodoncia', '36');
        $first->planItems()->attach($filling);

        $this->assertSame([], $this->consultations()->close($first, $this->doctor->user)['treated'], 'Falta la endodoncia que también pide.');
        $this->assertSame(['36 O caries bad'], $this->marks($first));

        $second = $this->walkIn();
        $second->planItems()->attach($rootCanal);

        $this->assertSame(['36 (O)'], $this->consultations()->close($second, $this->doctor->user)['treated']);
        $this->assertSame(['36 O restauracion good'], $this->marks($second));
    }

    public function test_a_finished_extraction_leaves_the_tooth_missing(): void
    {
        $visit = $this->walkIn();
        $this->mark($visit, 'extraccion_indicada', 48);
        $visit->planItems()->attach($this->item('extraccion-simple', '48'));

        $settled = $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame(['48'], $settled['treated']);
        $this->assertSame(['48 - ausente good'], $this->marks($visit));
    }

    public function test_work_outside_a_single_tooth_leaves_the_odontogram_as_the_doctor_left_it(): void
    {
        $visit = $this->walkIn();
        $this->mark($visit, 'caries', 11, 'V');
        $visit->planItems()->attach($this->item('curacion-con-resina', '11-21'));

        $this->assertSame([], $this->consultations()->close($visit, $this->doctor->user)['treated']);
        $this->assertSame(['11 V caries bad'], $this->marks($visit));
    }

    public function test_an_appointment_left_for_work_done_early_moves_to_the_next_one_of_the_same_treatment(): void
    {
        $upper = $this->item('curacion-con-resina', '16', 'O');
        $lower = $this->item('curacion-con-resina', '26', 'MO');
        $wednesday = $this->bookedFor($upper, '2026-11-04 10:00');
        $visit = $this->walkIn();
        $visit->planItems()->attach($upper);

        $settled = $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame($lower->id, $wednesday->fresh()->treatment_plan_item_id);
        $this->assertSame([[$wednesday->id, $lower->id]], array_map(fn (array $moved) => [$moved['appointment']->id, $moved['to']?->id], $settled['moved']));
    }

    public function test_an_appointment_left_for_work_done_early_keeps_its_time_without_a_procedure_when_nothing_like_it_is_left(): void
    {
        $filling = $this->item('curacion-con-resina', '16', 'O');
        $wednesday = $this->bookedFor($filling, '2026-11-04 10:00');
        $visit = $this->walkIn();
        $visit->planItems()->attach($filling);

        $settled = $this->consultations()->close($visit, $this->doctor->user);

        $this->assertNull($wednesday->fresh()->treatment_plan_item_id);
        $this->assertSame('2026-11-04 10:00', $wednesday->fresh()->starts_at->format('Y-m-d H:i'));
        $this->assertSame([[$wednesday->id, null]], array_map(fn (array $moved) => [$moved['appointment']->id, $moved['to']?->id], $settled['moved']));
    }

    public function test_a_procedure_with_sessions_left_keeps_its_appointments(): void
    {
        $rootCanal = $this->item('endodoncia', '36', sessions: 2);
        $wednesday = $this->bookedFor($rootCanal, '2026-11-04 10:00');
        $visit = $this->walkIn();
        $visit->planItems()->attach($rootCanal);

        $this->assertSame([], $this->consultations()->close($visit, $this->doctor->user)['moved']);
        $this->assertSame($rootCanal->id, $wednesday->fresh()->treatment_plan_item_id);
    }

    public function test_a_visit_without_appointment_counts_as_the_patients_visit(): void
    {
        $visit = $this->walkIn();

        $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame([now()->toDateTimeString(), now()->toDateTimeString()], [
            $this->patient->fresh()->first_visit_at?->toDateTimeString(),
            $this->patient->fresh()->last_visit_at?->toDateTimeString(),
        ]);
    }

    public function test_a_visit_from_an_earlier_day_closed_late_does_not_move_the_last_visit_back(): void
    {
        $this->patient->update(['first_visit_at' => '2026-01-10 09:00', 'last_visit_at' => '2026-10-30 09:00']);
        $visit = $this->walkIn();
        $visit->update(['attended_at' => '2026-10-20 09:00']);

        $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame(['2026-01-10 09:00', '2026-10-30 09:00'], [
            $this->patient->fresh()->first_visit_at?->format('Y-m-d H:i'),
            $this->patient->fresh()->last_visit_at?->format('Y-m-d H:i'),
        ]);
    }

    public function test_a_visit_attended_before_its_time_counts_from_when_it_happened(): void
    {
        $appointment = Appointment::factory()->for($this->doctor)->for($this->patient)->for(Treatment::where('slug', 'curacion-con-resina')->sole())
            ->at('2026-11-02 10:00')->confirmed()->create();
        $visit = $this->consultations()->startFromAppointment($appointment, $this->doctor->user);

        $this->consultations()->close($visit, $this->doctor->user);

        $this->assertSame('2026-11-02 08:00', $this->patient->fresh()->last_visit_at?->format('Y-m-d H:i'));
    }

    public function test_a_visit_without_appointment_and_without_reason_is_flagged_before_finishing(): void
    {
        $visit = $this->walkIn();

        $this->assertStringStartsWith('Falta el motivo', $this->consultations()->closingChecks($visit, ['chief_complaint' => ''])[0]);
        $this->assertNotContains('Falta el motivo', array_map(fn (string $check) => mb_substr($check, 0, 15), $this->consultations()->closingChecks($visit, ['chief_complaint' => 'Dolor en la 36'])));
    }

    private function walkIn(): Consultation
    {
        return $this->consultations()->startWithoutAppointment($this->patient, $this->doctor->user);
    }

    private function item(string $slug, string $tooth, ?string $surfaces = null, int $sessions = 1): TreatmentPlanItem
    {
        $treatment = Treatment::where('slug', $slug)->sole();

        return $this->plan->items()->create([
            'treatment_id' => $treatment->id,
            'description' => $treatment->name,
            'tooth' => $tooth,
            'surfaces' => $surfaces,
            'unit_price' => 150,
            'sessions_planned' => $sessions,
            'accepted_at' => now()->subWeek(),
        ]);
    }

    private function bookedFor(TreatmentPlanItem $item, string $at): Appointment
    {
        return Appointment::factory()->for($this->doctor)->for($this->patient)->for($item->treatment)->at($at)->confirmed()
            ->create(['treatment_plan_item_id' => $item->id]);
    }

    private function mark(Consultation $visit, string $code, int $tooth, ?string $surface = null, ?string $abbreviation = null): void
    {
        app(OdontogramService::class)->toggle($visit->odontogram, OdontogramCondition::where('code', $code)->sole(), ToothState::Bad, $tooth, $surface, abbreviation: $abbreviation);
    }

    /** @return list<string> "16 O restauracion good": las marcas del odontograma de la atención. */
    private function marks(Consultation $visit): array
    {
        return $visit->fresh()->odontogram->entries()->with('condition')->orderBy('tooth')->orderBy('surface')->get()
            ->map(fn ($entry) => "{$entry->tooth} ".($entry->surface ?? '-')." {$entry->condition->code} {$entry->state->value}")
            ->all();
    }

    private function consultations(): ConsultationService
    {
        return app(ConsultationService::class);
    }
}
