<?php

namespace Tests\Feature\Filament;

use App\Enums\DiscountType;
use App\Filament\Pages\Agenda;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Settings;
use App\Filament\Pages\StockCount;
use App\Filament\Pages\WebPages;
use App\Filament\Pages\WebSetup;
use App\Filament\Resources\Accounts\Pages\EditAccount;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Resources\Accounts\RelationManagers\PatientsRelationManager;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Resources\Doctors\Pages\CreateDoctor;
use App\Filament\Resources\Doctors\Pages\EditDoctor;
use App\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Filament\Resources\Faqs\Pages\ManageFaqs;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\Reviews\Pages\ManageReviews;
use App\Filament\Resources\SmileCases\Pages\ManageSmileCases;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\Doctor;
use App\Models\Faq;
use App\Models\Patient;
use App\Models\Supply;
use App\Models\Treatment;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Support\Enums\Alignment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * El botón principal siempre del mismo lado y siempre a la vista (auditoría de diciembre de 2026). Iba a la derecha
 * en 9 ventanas ("Cancelar · Agendar cita") y a la izquierda en 45 ("Guardar · Cancelar"), y en 20 formularios
 * "Guardar" quedaba fuera de la pantalla: en Puesta a punto de la web, a 3,099 píxeles del inicio. Para crear, unos
 * decían "Guardar", otros "Crear" y cuatro ofrecían además "Crear y crear otro".
 */
class FormButtonsOnOneSideTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    public function test_every_page_with_a_form_keeps_its_buttons_fixed_at_the_bottom_right(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $patient = Patient::factory()->create();
        $doctor = Doctor::factory()->create();
        $campaign = $this->campaign();

        $pages = [
            [CreatePatient::class, []],
            [EditPatient::class, ['record' => $patient->getRouteKey()]],
            [EditAccount::class, ['record' => $patient->account->getRouteKey()]],
            [CreateDoctor::class, []],
            [EditDoctor::class, ['record' => $doctor->getRouteKey()]],
            [CreateCampaign::class, []],
            [EditCampaign::class, ['record' => $campaign->getRouteKey()]],
            [EditProfile::class, []],
            [Settings::class, []],
            [WebSetup::class, []],
            [WebPages::class, []],
        ];

        foreach ($pages as [$page, $parameters]) {
            $html = Livewire::test($page, $parameters)->html();

            $this->assertTrue($this->hasFixedBarAtTheEnd($html), $page.' no deja sus botones fijos abajo a la derecha.');
        }
    }

    public function test_the_stock_count_has_its_save_button_in_the_corner_too(): void
    {
        Supply::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(StockCount::class)->assertSeeHtml('class="fi-ac fi-align-end"');
    }

    public function test_a_window_with_a_form_has_its_main_button_in_the_corner_and_always_in_view(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $window = $this->mounted(Livewire::test(ManageExpenses::class)->mountAction('create'));

        $this->assertSame(Alignment::End, $window->getModalFooterActionsAlignment());
        $this->assertTrue($window->isModalFooterSticky());
    }

    public function test_a_window_that_only_asks_keeps_its_two_buttons_side_by_side(): void
    {
        $faq = Faq::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $question = $this->mounted(Livewire::test(ManageFaqs::class)->mountAction(TestAction::make('delete')->table($faq)));

        $this->assertSame(Alignment::Center, $question->getModalFooterActionsAlignment());
        $this->assertFalse($question->isModalFooterSticky());
    }

    public function test_the_appointment_panel_keeps_its_row_of_steps_for_the_day(): void
    {
        $this->freezeMonday();
        $treatment = Treatment::factory()->create(['duration_minutes' => 30]);
        $appointment = Appointment::factory()->for($this->doctorOffering($treatment))->for($treatment)->at('2026-11-02 16:00')->create();
        $this->actingAs(User::factory()->reception()->create());

        $panel = $this->mounted(Livewire::test(Agenda::class)->mountAction('appointment', ['id' => $appointment->id]));

        $this->assertSame(Alignment::Start, $panel->getModalFooterActionsAlignment());
    }

    public function test_creating_is_always_guardar_and_never_offers_to_create_another(): void
    {
        $patient = Patient::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $windows = [
            Livewire::test(ManageFaqs::class)->mountAction('create'),
            Livewire::test(ManageReviews::class)->mountAction('create'),
            Livewire::test(ManageSmileCases::class)->mountAction('create'),
            Livewire::test(PatientsRelationManager::class, ['ownerRecord' => $patient->account, 'pageClass' => ViewAccount::class])
                ->mountAction(TestAction::make('create')->table()),
        ];

        foreach ($windows as $window) {
            $footer = $this->mounted($window)->getModalFooterActions();

            $this->assertSame(['Guardar', 'Cancelar'], array_values(array_map(fn (Action $button): string => (string) $button->getLabel(), $footer)));
        }

        Livewire::test(CreateCampaign::class)
            ->assertActionHasLabel(TestAction::make('create')->schemaComponent('form-actions', schema: 'content'), 'Guardar');
        Livewire::test(CreatePatient::class)
            ->assertActionHasLabel(TestAction::make('create')->schemaComponent('form-actions', schema: 'content'), 'Guardar')
            ->assertActionHasLabel(TestAction::make('createAndBook')->schemaComponent('form-actions', schema: 'content'), 'Guardar y agendar cita');
    }

    private function mounted(Testable $component): Action
    {
        return $component->instance()->getMountedAction();
    }

    /** La barra que se fija abajo cuando el final del formulario no está a la vista, con los botones a la derecha. */
    private function hasFixedBarAtTheEnd(string $html): bool
    {
        return preg_match('/x-data="filamentActionsSchemaComponent\(\)"(?:(?!<\/div>).)*?class="fi-ac fi-align-end"/s', $html) === 1;
    }

    private function campaign(): Campaign
    {
        return Campaign::query()->create([
            'name' => 'Blanqueamiento de verano',
            'slug' => 'blanqueamiento-verano',
            'summary' => 'Una sesión en consultorio con evaluación incluida.',
            'discount_type' => DiscountType::Percent,
            'discount_value' => 20,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'is_active' => true,
        ]);
    }
}
