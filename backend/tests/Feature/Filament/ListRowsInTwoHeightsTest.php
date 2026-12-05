<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Doctors\Pages\ListDoctors;
use App\Filament\Resources\Treatments\Pages\ManageTreatments;
use App\Models\Account;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Supply;
use App\Models\Treatment;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * En el panel una fila mide una línea o dos (auditoría de diciembre de 2026): antes cada lista tenía su altura, de 53
 * a 129 px, porque un nombre se partía en tres o porque una columna traía un renglón por dato. La regla general va en
 * panel.css ("Dos alturas de fila"). Aquí se cuida lo que cada lista dice para entrar en esas dos líneas y que lo que
 * termina en "…" se pueda leer entero.
 */
class ListRowsInTwoHeightsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_panel_screen_brings_the_script_that_shows_a_cut_text_whole_on_hover(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(Settings::getUrl())
            ->assertOk()
            ->assertSee('js/list-cells.js');

        $script = (string) file_get_contents(public_path('js/list-cells.js'));

        // El título se pone al pasar el mouse y solo si el texto de verdad está recortado.
        $this->assertStringContainsString("addEventListener('mouseover'", $script);
        $this->assertStringContainsString('scrollWidth > text.clientWidth', $script);
    }

    public function test_no_list_asks_for_more_than_two_lines_in_a_cell(): void
    {
        $css = (string) file_get_contents(public_path('css/panel.css'));

        // El dato solo ocupa hasta dos líneas; con algo debajo, una cada uno.
        $this->assertStringContainsString('.fi-ta-table > tbody > .fi-ta-row .fi-ta-text-item { --line-clamp: 2; }', $css);
        $this->assertStringContainsString('.fi-ta-table > tbody > .fi-ta-row .fi-ta-text-has-descriptions > .fi-ta-text-item { --line-clamp: 1; }', $css);

        $taller = [];

        foreach (Finder::create()->files()->in(app_path('Filament'))->name('*.php') as $file) {
            // Una columna que pide tres líneas o más, o que muestra tres renglones de una lista, vuelve a crecer la fila.
            if (preg_match('/->(?:lineClamp|limitList)\(\s*(?:[3-9]|\d{2,})\s*\)/', $file->getContents())) {
                $taller[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $taller);
    }

    public function test_the_doctors_list_tells_the_week_in_one_line(): void
    {
        $everyDay = Doctor::factory()->withSchedule()->create();
        $mixed = Doctor::factory()->create();
        // El orden en que se guardaron no importa: se leen por día y por hora.
        DoctorSchedule::create(['doctor_id' => $mixed->id, 'weekday' => 4, 'starts_at' => '15:00', 'ends_at' => '19:00']);
        DoctorSchedule::create(['doctor_id' => $mixed->id, 'weekday' => 2, 'starts_at' => '09:00', 'ends_at' => '13:00']);
        DoctorSchedule::create(['doctor_id' => $mixed->id, 'weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '13:00']);
        // Sábado con las mismas horas que el jueves, pero no son días seguidos: va aparte.
        DoctorSchedule::create(['doctor_id' => $mixed->id, 'weekday' => 6, 'starts_at' => '15:00', 'ends_at' => '19:00']);
        $none = Doctor::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ListDoctors::class)
            ->assertTableColumnStateSet('schedule_summary', 'Lun a Sáb 09:00–13:00, 15:00–19:00', $everyDay)
            ->assertTableColumnStateSet('schedule_summary', 'Lun y Mar 09:00–13:00 · Jue 15:00–19:00 · Sáb 15:00–19:00', $mixed)
            ->assertTableColumnStateSet('schedule_summary', null, $none)
            ->assertSee('Sin horario');
    }

    public function test_a_family_phone_names_its_patients_in_one_text(): void
    {
        $family = Account::factory()->create();
        Patient::factory()->for($family)->create(['first_name' => 'Ana', 'last_name' => 'Flores']);
        Patient::factory()->for($family)->create(['first_name' => 'Luis', 'last_name' => 'Flores']);
        Patient::factory()->for($family)->create(['first_name' => 'Sofía', 'last_name' => 'Flores']);
        $alone = Account::factory()->create();
        Patient::factory()->for($alone)->create(['first_name' => 'Rosa', 'last_name' => 'Huamán']);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ListAccounts::class)
            ->assertTableColumnStateSet('patients_list', 'Ana Flores, Luis Flores y Sofía Flores', $family)
            ->assertTableColumnStateSet('patients_list', 'Rosa Huamán', $alone);
    }

    public function test_the_treatments_list_says_per_visit_in_the_title_and_only_the_cost_below(): void
    {
        $gloves = Supply::factory()->create(['name' => 'Guantes de nitrilo', 'unit_cost' => 1.5]);
        $cleaning = Treatment::factory()->create(['name' => 'Limpieza dental']);
        $cleaning->supplies()->attach($gloves->id, ['quantity' => 2]);
        $control = Treatment::factory()->create(['name' => 'Control']);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageTreatments::class)
            ->assertSee('Materiales por atención')
            ->assertTableColumnStateSet('supplies_count', 1, $cleaning)
            ->assertTableColumnHasDescription('supplies_count', 'S/ 3.00', $cleaning)
            ->assertTableColumnStateSet('supplies_count', null, $control)
            ->assertSee('Sin receta');
    }
}
