<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentStatus;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\RelationManagers\AppointmentsRelationManager;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class AppointmentsRelationManagerTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    public function test_the_history_lists_what_is_coming_first_and_then_what_passed_with_its_visit(): void
    {
        $this->freezeMonday();
        $doctor = Doctor::factory()->create();
        $patient = Patient::factory()->create();
        $crown = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'title' => 'Plan', 'status' => TreatmentPlanStatus::Accepted])
            ->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Corona', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 900]);

        $inAWeek = $this->visit($doctor, $patient, '2026-11-09 10:00', AppointmentStatus::Pending, 'Control');
        $tomorrow = $this->visit($doctor, $patient, '2026-11-03 10:00', AppointmentStatus::Confirmed, 'Corona', ['treatment_plan_item_id' => $crown->id]);
        $attended = $this->visit($doctor, $patient, '2026-10-26 10:00', AppointmentStatus::Completed, 'Endodoncia');
        $notWritten = $this->visit($doctor, $patient, '2026-10-19 10:00', AppointmentStatus::Completed, 'Limpieza');
        $missed = $this->visit($doctor, $patient, '2026-10-12 10:00', AppointmentStatus::NoShow, 'Limpieza');
        $someoneElse = $this->visit($doctor, Patient::factory()->create(), '2026-11-04 10:00', AppointmentStatus::Confirmed, 'Limpieza');
        $consultation = Consultation::factory()->for($doctor)->for($patient)->create(['appointment_id' => $attended->id, 'attended_at' => $attended->starts_at, 'closed_at' => $attended->ends_at]);
        $this->actingAs($doctor->user);

        Livewire::test(AppointmentsRelationManager::class, ['ownerRecord' => $patient, 'pageClass' => ViewClinicalRecord::class])
            ->assertCanSeeTableRecords([$tomorrow, $inAWeek, $attended, $notWritten, $missed], inOrder: true)
            ->assertCanNotSeeTableRecords([$someoneElse])
            ->assertTableColumnHasDescription('starts_at', 'Mañana', $tomorrow)
            ->assertTableColumnHasDescription('starts_at', 'En 7 días', $inAWeek)
            ->assertTableColumnDoesNotHaveDescription('starts_at', 'Mañana', $attended)
            // Lo de su plan dice qué trabajo y en qué pieza; lo demás, el tratamiento.
            ->assertTableColumnStateSet('what', 'Corona · pieza 36 (O)', $tomorrow)
            ->assertTableColumnStateSet('what', 'Control', $inAWeek)
            // Lo atendido lleva a su atención; si no se escribió, se dice.
            ->assertTableColumnStateSet('history', 'Ver atención', $attended)
            ->assertSeeHtml('href="'.e(ConsultationResource::urlFor($consultation)).'"')
            ->assertTableColumnStateSet('history', 'Sin atención escrita', $notWritten)
            ->assertTableColumnStateSet('history', null, $missed)
            ->assertTableColumnStateSet('history', null, $tomorrow)
            ->assertActionHasUrl(TestAction::make('book')->table(), AppointmentResource::newUrl(['patient' => $patient->id]));

        $this->assertSame('2 próximas', AppointmentsRelationManager::getBadge($patient, ViewClinicalRecord::class));
    }

    public function test_a_doctor_sees_every_appointment_of_the_patient_but_opens_only_the_ones_of_their_agenda(): void
    {
        $this->freezeMonday();
        $doctor = Doctor::factory()->create();
        $colleague = Doctor::factory()->create();
        $patient = Patient::factory()->create();
        $own = $this->visit($doctor, $patient, '2026-11-03 10:00', AppointmentStatus::Confirmed, 'Corona');
        $theirs = $this->visit($colleague, $patient, '2026-11-05 10:00', AppointmentStatus::Confirmed, 'Ortodoncia');
        $this->actingAs($doctor->user);

        $table = Livewire::test(AppointmentsRelationManager::class, ['ownerRecord' => $patient, 'pageClass' => ViewClinicalRecord::class])
            ->assertCanSeeTableRecords([$own, $theirs], inOrder: true)
            ->instance()
            ->getTable();

        $this->assertSame(AppointmentResource::getUrl('view', ['record' => $own]), $table->getRecordUrl($own));
        $this->assertNull($table->getRecordUrl($theirs));
    }

    public function test_without_upcoming_appointments_the_tab_has_no_number(): void
    {
        $this->freezeMonday();
        $doctor = Doctor::factory()->create();
        $patient = Patient::factory()->create();
        $this->visit($doctor, $patient, '2026-10-26 10:00', AppointmentStatus::Completed, 'Limpieza');
        $this->visit($doctor, $patient, '2026-11-03 10:00', AppointmentStatus::Cancelled, 'Limpieza');

        $this->assertNull(AppointmentsRelationManager::getBadge($patient, ViewClinicalRecord::class));
    }

    public function test_only_who_sees_the_clinical_history_gets_the_tab(): void
    {
        $patient = Patient::factory()->create();
        $this->visit(Doctor::factory()->create(), $patient, '2026-11-03 10:00', AppointmentStatus::Confirmed, 'Limpieza');

        $this->actingAs(User::factory()->reception()->create());

        $this->assertFalse(AppointmentsRelationManager::canViewForRecord($patient, ViewClinicalRecord::class));
    }

    /** @param array<string, mixed> $attributes */
    private function visit(Doctor $doctor, Patient $patient, string $at, AppointmentStatus $status, string $treatment, array $attributes = []): Appointment
    {
        return Appointment::factory()
            ->for($doctor)
            ->for($patient)
            ->for(Treatment::factory()->create(['name' => $treatment]))
            ->at($at)
            ->create(['status' => $status, ...$attributes]);
    }
}
