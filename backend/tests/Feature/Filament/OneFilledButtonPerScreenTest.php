<?php

namespace Tests\Feature\Filament;

use App\Enums\MessageTemplateKey;
use App\Filament\Pages\Agenda;
use App\Filament\Pages\CashClosing;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Resources\Supplies\Pages\ManageSupplies;
use App\Filament\Resources\WhatsappMessages\Pages\ListWhatsappMessages;
use App\Filament\Widgets\CashClosingCheck;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Patient;
use App\Models\Supply;
use App\Models\Treatment;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use App\Services\WhatsApp\WhatsAppOutbox;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Un solo botón relleno por pantalla, el principal de la página (auditoría de diciembre de 2026). El paso que toca en
 * una fila o en una cita va en celeste suave, igual en Hoy, en Citas y en la Agenda, y lo demás con borde o en gris.
 * Antes "Cobrar" era verde relleno en la Agenda y celeste en Hoy, Inventario tenía dos botones rellenos y una fila de
 * Hoy mezclaba cinco estilos.
 */
class OneFilledButtonPerScreenTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    public function test_in_a_row_only_the_step_that_comes_next_has_colour(): void
    {
        $treatment = Treatment::factory()->create(['duration_minutes' => 30]);
        $doctor = $this->doctorOffering($treatment);
        $coming = Appointment::factory()->for($doctor)->for($treatment)->at('2026-11-02 16:00')->create();
        $ended = Appointment::factory()->for($doctor)->for($treatment)->confirmed()->at('2026-11-02 09:00')->create();
        $this->travelTo('2026-11-02 11:00');
        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(ListAppointments::class)
            // Todavía no llega: "Llegó" es el paso; "Confirmar" ya no va en verde a su lado.
            ->assertActionHasColor(TestAction::make('arrived')->table($coming), 'primary')
            ->assertActionHasColor(TestAction::make('confirm')->table($coming), 'gray')
            // Ya pasó su hora: "No asistió" conserva su rojo, para no tocarlo por "Llegó".
            ->set('activeTab', 'unclosed')
            ->assertActionHasColor(TestAction::make('arrived')->table($ended), 'primary')
            ->assertActionHasColor(TestAction::make('missed')->table($ended), 'danger')
            ->assertActionHasColor(TestAction::make('complete')->table($ended), 'gray');
    }

    public function test_in_the_agenda_the_step_of_an_appointment_is_soft_blue_and_the_others_are_outlined(): void
    {
        $treatment = Treatment::factory()->create(['duration_minutes' => 30]);
        $doctor = $this->doctorOffering($treatment);
        $tomorrow = Appointment::factory()->for($doctor)->for($treatment)->at('2026-11-03 10:00')->create();
        $ended = Appointment::factory()->for($doctor)->for($treatment)->confirmed()->at('2026-11-02 09:00')->create();
        $this->travelTo('2026-11-02 11:00');
        $this->actingAs(User::factory()->reception()->create());

        $agenda = Livewire::test(Agenda::class)->instance();

        // Un solo paso: "Confirmar", que antes iba relleno y en verde.
        $this->assertSame(
            [['listConfirm', 'primary', false, true]],
            $this->looks($agenda->nextSteps($tomorrow->id, 'pending')),
        );
        // Sin cerrar van los tres: el que toca es "Llegó"; "No asistió" con borde rojo y "Atendido" con borde gris.
        $this->assertSame(
            [['listMissed', 'danger', true, false], ['listArrived', 'primary', false, true], ['listComplete', 'gray', true, false]],
            $this->looks($agenda->nextSteps($ended->id, 'confirmed', unclosed: true)),
        );
    }

    public function test_the_notices_rows_send_with_the_soft_step_and_keep_the_rare_answers_in_the_row_menu(): void
    {
        $treatment = Treatment::factory()->create(['name' => 'Limpieza dental']);
        $appointment = Appointment::factory()->for($this->doctorOffering($treatment))->for($treatment)->at('2026-11-03 10:00')->create();
        $notice = app(WhatsAppOutbox::class)->queueForAppointment($appointment, MessageTemplateKey::BookingConfirmation);
        $this->actingAs(User::factory()->reception()->create());

        $list = Livewire::test(ListWhatsappMessages::class)->assertCanSeeTableRecords([$notice]);
        $table = $list->instance()->getTable();

        // "Enviar por WhatsApp" con la forma del paso de una fila, no como otro botón relleno junto a "Enviar en fila".
        $send = $table->getAction('sendWhatsApp');
        $this->assertInstanceOf(Action::class, $send);
        $this->assertStringContainsString('appt-main-step', (string) $send->record($notice)->getExtraAttributeBag()->get('class'));
        $this->assertFalse($send->isButton());

        // "No se envió" y "Descartar" van juntos en el menú de la fila.
        $menus = array_values(array_filter($table->getRecordActions(), fn ($action) => $action instanceof ActionGroup));
        $this->assertCount(1, $menus);
        $this->assertSame(['notSent', 'discard'], array_keys($menus[0]->getFlatActions()));

        $list->assertActionVisible(TestAction::make('discard')->table($notice));
    }

    public function test_the_inventory_fills_new_material_only_when_there_is_nothing_to_order(): void
    {
        $reception = User::factory()->reception()->create();
        $gloves = Supply::factory()->create(['name' => 'Guantes de nitrilo', 'min_stock' => 10]);
        app(InventoryService::class)->receive($gloves, 4, $reception);
        $this->actingAs($reception);

        // Bajo el mínimo: el botón relleno es "Pedir lo que falta" y "Nuevo material" pasa a gris.
        Livewire::test(ManageSupplies::class)
            ->assertActionVisible('placeOrder')
            ->assertActionHasColor('create', 'gray');

        app(InventoryService::class)->receive($gloves, 50, $reception);

        Livewire::test(ManageSupplies::class)
            ->assertActionHidden('placeOrder')
            ->assertActionHasColor('create', 'primary');
    }

    public function test_in_the_cash_closing_only_closing_the_day_is_filled(): void
    {
        $reception = User::factory()->reception()->create();
        $rosa = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Huamán']);
        Charge::factory()->for($rosa)->create(['description' => 'Curación con resina', 'amount' => 120, 'charged_at' => '2026-11-02 07:00']);
        $this->actingAs($reception);

        Livewire::test(CashClosing::class)->assertActionHasColor('print', 'gray');

        $check = Livewire::test(CashClosingCheck::class, ['pageFilters' => ['date' => '2026-11-02']])
            ->assertSeeInOrder(['Se fueron debiendo', 'Rosa Huamán'])
            ->assertActionVisible('closeDay');

        // "Cobrar" a quien se fue debiendo, en celeste suave como en las filas de Hoy.
        $collect = $check->instance()->collectAction();
        $this->assertSame('primary', $collect->getColor());
        $this->assertStringContainsString('tonal-step', (string) $collect->getExtraAttributeBag()->get('class'));
    }

    /**
     * @param  list<Action>  $steps
     * @return list<array{0: string, 1: string, 2: bool, 3: bool}> Nombre, color, si va con borde y si es el paso suave.
     */
    private function looks(array $steps): array
    {
        return array_map(fn (Action $step) => [
            (string) $step->getName(),
            (string) $step->getColor(),
            $step->isOutlined(),
            str_contains((string) $step->getExtraAttributeBag()->get('class'), 'tonal-step'),
        ], $steps);
    }
}
