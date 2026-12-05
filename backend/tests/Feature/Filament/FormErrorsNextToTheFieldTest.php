<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Filament\Resources\Doctors\Pages\EditDoctor;
use App\Filament\Resources\Doctors\RelationManagers\TreatmentsRelationManager;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Filament\Resources\Treatments\Pages\ManageTreatments;
use App\Models\Doctor;
use App\Models\Expense;
use App\Models\Treatment;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los errores de un formulario salen junto a cada campo, todos a la vez, y no en el globo del navegador, que marcaba
 * solo el primero y se iba solo. Para eso form-errors.js envía el formulario sin la revisión del navegador: la hace el
 * servidor y responde con el mensaje de cada campo. Lo que antes frenaba solo el navegador, ahora lo frena el servidor.
 */
class FormErrorsNextToTheFieldTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_panel_screen_brings_the_script_that_shows_the_errors_next_to_the_fields(): void
    {
        $this->get(Filament::getLoginUrl())
            ->assertOk()
            ->assertSee('js/form-errors.js');

        $this->actingAs(User::factory()->admin()->create())
            ->get(Settings::getUrl())
            ->assertOk()
            ->assertSee('js/form-errors.js');

        $script = (string) file_get_contents(public_path('js/form-errors.js'));

        $this->assertStringContainsString('form.noValidate = true', $script);
        $this->assertStringContainsString("addEventListener('form-validation-error'", $script);
    }

    public function test_an_empty_form_gets_the_message_of_every_missing_field_at_once(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => null, 'amount' => null])
            ->assertHasActionErrors([
                'description' => 'Completa el campo "En qué se gastó".',
                'amount' => 'Completa el campo "Monto".',
            ]);

        $this->assertSame(0, Expense::count());
    }

    public function test_a_treatment_duration_that_is_not_a_multiple_of_five_minutes_is_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageTreatments::class)
            ->callAction('create', data: ['name' => 'Retenedor', 'slug' => 'retenedor', 'duration_minutes' => 32])
            ->assertHasActionErrors(['duration_minutes' => 'Duración de la cita debe ser múltiplo de 5.']);

        $this->assertSame(0, Treatment::count());
    }

    public function test_the_duration_a_doctor_takes_must_also_be_a_multiple_of_five_minutes(): void
    {
        $treatment = Treatment::factory()->create(['duration_minutes' => 30]);
        $doctor = Doctor::factory()->create();
        $doctor->treatments()->attach($treatment);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(TreatmentsRelationManager::class, ['ownerRecord' => $doctor, 'pageClass' => EditDoctor::class])
            ->callAction(TestAction::make('edit')->table($treatment), ['duration_minutes' => 42])
            ->assertHasActionErrors(['duration_minutes' => 'Duración propia debe ser múltiplo de 5.']);

        $this->assertNull($doctor->treatments()->sole()->pivot->duration_minutes);
    }
}
