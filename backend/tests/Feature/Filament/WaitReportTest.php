<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingChannel;
use App\Filament\Pages\WaitReport;
use App\Filament\Widgets\Reports\WaitTimesOverview;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Setting;
use App\Models\Treatment;
use App\Models\User;
use App\Services\Booking\AppointmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WaitReportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Doctor $torres;

    private Doctor $ramos;

    private Treatment $cleaning;

    private User $reception;

    /**
     * Noviembre, al viernes 20 a las 10:00. Siete atenciones, cuatro con la espera medida: en promedio 16 min de
     * demora y 21 min en sala.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->torres = Doctor::factory()->create(['name' => 'Dra. Ana Torres', 'sort_order' => 1]);
        $this->ramos = Doctor::factory()->create(['name' => 'Dr. Luis Ramos', 'sort_order' => 2]);
        $this->cleaning = Treatment::factory()->create(['name' => 'Limpieza dental']);
        $this->reception = User::factory()->reception()->create();

        // Llegó temprano: la demora cuenta desde su hora (10 min), el rato en sala desde que llegó (20 min).
        $this->attended($this->torres, '2026-11-02 09:00', arrived: '2026-11-02 08:50', passed: '2026-11-02 09:10');
        // Llegó tarde: la demora cuenta desde que llegó (30 min).
        $this->attended($this->torres, '2026-11-02 10:00', arrived: '2026-11-02 10:05', passed: '2026-11-02 10:35');
        // Se registró dos días después: la hora real ya no se sabe.
        $this->attended($this->torres, '2026-11-03 09:00', arrived: '2026-11-03 08:55', passed: '2026-11-05 11:00');
        // Tres horas y media «en sala»: nadie marcó a tiempo que pasó.
        $this->attended($this->torres, '2026-11-04 09:00', arrived: '2026-11-04 09:00', passed: '2026-11-04 12:30');
        $this->attended($this->ramos, '2026-11-03 16:00', arrived: '2026-11-03 15:55', passed: '2026-11-03 16:02');
        // Pasó sin que nadie marcara que llegó.
        $this->attended($this->ramos, '2026-11-03 17:00', arrived: null, passed: '2026-11-03 17:05');
        // Hoy, todavía en consulta.
        $this->attended($this->ramos, '2026-11-20 09:30', arrived: '2026-11-20 09:25', passed: '2026-11-20 09:52', completes: false);
        // Fuera del mes, o sin atender: no cuentan.
        $this->attended($this->ramos, '2026-10-26 10:00', arrived: '2026-10-26 10:00', passed: '2026-10-26 11:00');
        Appointment::factory()->for($this->torres)->for($this->cleaning)->at('2026-11-05 10:00')->cancelled()->create();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Lima'));
    }

    /**
     * Una cita atendida con las marcas tal como las hace recepción: «Llegó» a la hora $arrived (si se marcó), el paso
     * a consulta a la hora $passed y, si $completes, «Atendida» al rato.
     */
    private function attended(Doctor $doctor, string $startsAt, ?string $arrived, string $passed, bool $completes = true): void
    {
        $appointment = Appointment::factory()->for($doctor)->for($this->cleaning)->at($startsAt)->create(['booked_via' => BookingChannel::Reception]);
        $appointments = app(AppointmentService::class);

        if ($arrived !== null) {
            $this->travelTo(CarbonImmutable::parse($arrived, 'America/Lima'));
            $appointments->markArrived($appointment, $this->reception);
        }

        $this->travelTo(CarbonImmutable::parse($passed, 'America/Lima'));
        $appointments->markStarted($appointment->refresh(), $this->reception);

        if ($completes) {
            $this->travelTo(CarbonImmutable::parse($passed, 'America/Lima')->addMinutes(20));
            $appointments->markCompleted($appointment->refresh(), $this->reception);
        }
    }

    public function test_the_report_shows_the_average_delay_by_doctor_and_by_day_and_how_many_could_be_measured(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->get(WaitReport::getUrl())->assertOk()->assertSee(['Espera en sala', 'Cuánto esperan los pacientes para pasar a consulta, por doctor y por día. Sale de lo que marca recepción']);
        Livewire::test(WaitTimesOverview::class, ['pageFilters' => ['period' => 'month']])
            ->assertSeeInOrder(['Atenciones medidas', '4 de 7', 'Demora promedio', "16\u{00A0}min", 'En sala, en promedio', "21\u{00A0}min", "Esperaron 20\u{00A0}min o más", '2'])
            ->assertSee('3 atenciones no se pudieron medir porque no tienen marcadas a su hora la llegada y el paso a consulta. Para que el número sea fiel, recepción toca «Llegó» apenas entra el paciente.')
            // En el orden de la agenda.
            ->assertSeeInOrder(['Dra. Ana Torres', '2 de 4', "20\u{00A0}min", '1', 'Dr. Luis Ramos', '2 de 3', "12\u{00A0}min", '1'])
            // Cada día con atenciones, también el que no se pudo medir.
            ->assertSeeInOrder([
                "El día con más demora: Vie. 20 nov. (22\u{00A0}min en promedio).",
                'Lun. 2 nov.', '2 de 2', "20\u{00A0}min",
                'Mar. 3 nov.', '1 de 3', "2\u{00A0}min",
                'Mié. 4 nov.', '0 de 1', '—',
                'Vie. 20 nov.', '1 de 1', "22\u{00A0}min",
            ])
            ->assertDontSee(['26 oct.', 'Jue. 5 nov.']);
    }

    public function test_a_long_period_goes_month_by_month_and_one_without_attentions_says_so(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(WaitTimesOverview::class, ['pageFilters' => ['period' => 'year']])
            ->assertSeeInOrder(["El mes con más demora: Octubre 2026 (1\u{00A0}h en promedio).", 'Octubre 2026', '1 de 1', "1\u{00A0}h", 'Noviembre 2026', '4 de 7', "16\u{00A0}min"]);
        Livewire::test(WaitTimesOverview::class, ['pageFilters' => ['period' => 'custom', 'from' => '2026-11-09', 'to' => '2026-11-13']])
            ->assertSee('No hubo atenciones en este período.')
            ->assertDontSee('Atenciones medidas');
    }

    public function test_with_a_doctor_chosen_there_is_no_table_by_doctor(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(WaitTimesOverview::class, ['pageFilters' => ['period' => 'month', 'doctor' => $this->ramos->id]])
            ->assertSeeInOrder(['Atenciones medidas', '2 de 3', 'Demora promedio', "12\u{00A0}min"])
            ->assertSee('Una atención no se pudo medir porque no tiene marcadas a su hora la llegada y el paso a consulta.')
            ->assertDontSee('Dra. Ana Torres');
    }

    public function test_reception_does_not_see_it_and_a_doctor_sees_only_their_own_wait(): void
    {
        Setting::set('reports.doctors_see_own', true);

        $this->actingAs($this->reception)->get(WaitReport::getUrl())->assertForbidden();

        $this->actingAs($this->torres->user)->get(WaitReport::getUrl())->assertOk()->assertSee('para pasar a consulta, día por día.');
        // Aunque pida la de otro doctor, ve la suya.
        Livewire::test(WaitTimesOverview::class, ['pageFilters' => ['period' => 'month', 'doctor' => $this->ramos->id]])
            ->assertSeeInOrder(['Atenciones medidas', '2 de 4', 'Demora promedio', "20\u{00A0}min"])
            ->assertDontSee('Dr. Luis Ramos');
    }
}
