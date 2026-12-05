<?php

namespace Tests\Feature\Filament;

use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Consultations\Pages\ViewConsultation;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Supply;
use App\Models\SupplyBatch;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\ImplantCard;
use App\Services\Inventory\InventoryService;
use App\Services\WhatsApp\WhatsAppOutbox;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class ImplantCardTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Treatment $implant;

    private Doctor $doctor;

    private Patient $patient;

    private TreatmentPlanItem $fixture;

    private Supply $units;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        $this->implant = Treatment::factory()->create(['name' => 'Implante']);
        $this->doctor = $this->doctorOffering($this->implant);
        $this->doctor->update(['name' => 'Dra. Lucía Ramos', 'cop_number' => '12345']);
        $this->patient = Patient::factory()->create(['first_name' => 'Víctor', 'last_name' => 'Condori']);
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'title' => 'Implante en 36', 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => '2026-10-01 10:00']);
        $this->fixture = $plan->items()->create(['treatment_id' => $this->implant->id, 'description' => 'Implante', 'tooth' => '36', 'unit_price' => 3600, 'sessions_planned' => 3, 'accepted_at' => '2026-10-01 10:00']);
        $this->units = Supply::factory()->serialized()->create(['name' => 'Implante 4.1 x 10 mm']);
        app(InventoryService::class)->receiveSerials($this->units, ['ST-48214', 'ST-48215'], User::factory()->reception()->create(), ['lot' => 'ST-2291']);
    }

    public function test_the_implant_surgery_gives_its_card_with_brand_size_lot_and_serial(): void
    {
        $this->implantSession('2026-10-19 09:00', ['brand' => 'Straumann BLT', 'diameter' => '4.10', 'length' => '10', 'torque' => '35'], serial: 'ST-48214');
        // La del pilar no coloca otro implante.
        $this->implantSession('2026-11-02 10:00');

        $implants = app(ImplantCard::class)->implants($this->patient);

        $this->assertCount(1, $implants);
        // El lote no se escribió: sale de la unidad del inventario, con su serie.
        $this->assertSame(
            ['36', 'Straumann BLT', 'Ø 4.1 × 10 mm', '35 Ncm', 'ST-2291', ['ST-48214'], []],
            [$implants[0]['tooth'], $implants[0]['brand'], $implants[0]['size'], $implants[0]['torque'], $implants[0]['lot'], $implants[0]['serials'], $implants[0]['missing']],
        );

        $this->actingAs($this->doctor->user)
            ->get(ImplantCard::printUrl($this->patient))
            ->assertOk()
            ->assertSeeInOrder(['Carné de implantes', 'Víctor Condori', '36', 'Primer molar inferior izquierdo', 'Straumann BLT', 'Torque 35 Ncm', 'Ø 4.1 × 10 mm', 'Lote ST-2291', 'Serie ST-48214', '19/10/2026', 'Dra. Lucía Ramos'])
            // El carné para la billetera, con quién lo colocó.
            ->assertSee(['Recorte por la línea de rayas', 'Su implante', 'Colocado por Dra. Lucía Ramos · C.O.P. 12345'])
            ->assertDontSee('Antes de entregarlo, complétalo');
    }

    public function test_a_surgery_without_its_implant_written_down_says_what_is_missing_before_handing_it(): void
    {
        // Primera sesión del implante del plan: es la cirugía, aunque no se anotó nada ni se descontó el implante.
        $surgery = $this->implantSession('2026-10-19 09:00');

        $this->actingAs($this->doctor->user)
            ->get(ImplantCard::printUrl($this->patient))
            ->assertOk()
            ->assertSee('Antes de entregarlo, complétalo')
            ->assertSee('Cirugía del 19/10/2026, pieza 36: falta anotar la marca, el diámetro, el largo y el lote o la serie.')
            ->assertSee(ConsultationResource::getUrl('view', ['record' => $surgery]))
            ->assertSee('Se anotan en la atención, en «Nota de evolución».');
    }

    public function test_only_who_sees_the_clinical_record_opens_it_and_only_when_there_are_implants(): void
    {
        $this->implantSession('2026-10-19 09:00', ['brand' => 'Straumann BLT'], serial: 'ST-48214');
        $withoutImplants = Patient::factory()->create();
        Appointment::factory()->for($this->doctor)->for($withoutImplants)->at('2026-11-03 10:00')->create();

        $this->actingAs(User::factory()->reception()->create())->get(ImplantCard::printUrl($this->patient))->assertForbidden();
        $this->actingAs($this->doctor->user)->get(ImplantCard::printUrl($withoutImplants))->assertNotFound();
    }

    public function test_the_card_goes_by_whatsapp_with_each_implant_in_one_line(): void
    {
        Setting::set('clinic.name', 'Clínica Sonrisa');
        $this->patient->update(['account_id' => Account::factory()->create(['phone' => '+51987654321'])->id]);
        $this->implantSession('2026-10-19 09:00', ['brand' => 'Straumann BLT', 'diameter' => '4.1', 'length' => '10'], serial: 'ST-48214');
        $this->actingAs($this->doctor->user);

        $this->get(ImplantCard::printUrl($this->patient))->assertSee('Enviar por WhatsApp');

        $response = $this->post(Filament::getPanel('admin')->route('print.implants.whatsapp', ['patient' => $this->patient]));

        $message = WhatsappMessage::query()->sole();
        $this->assertSame([MessageTemplateKey::ImplantCard, MessageStatus::Sent, $this->patient->id], [$message->template_key, $message->status, $message->patient_id]);
        $this->assertSame(
            "Hola Víctor, te escribimos de Clínica Sonrisa.\nEste es tu carné de implantes. Guárdalo y muéstraselo a cualquier dentista que te atienda:\n\n• Pieza 36: Straumann BLT, Ø 4.1 × 10 mm. Lote ST-2291, serie ST-48214. Colocado el 19/10/2026 por Dra. Lucía Ramos.\n\nTe esperamos cada año para el control de tu implante.",
            app(WhatsAppOutbox::class)->render($message),
        );
        $this->assertStringStartsWith('https://wa.me/51987654321?text=Hola%20V%C3%ADctor', $response->headers->get('Location'));
    }

    public function test_the_card_button_is_in_the_clinical_record_and_in_the_surgery_only(): void
    {
        $surgery = $this->implantSession('2026-10-19 09:00', ['brand' => 'Straumann BLT'], serial: 'ST-48214');
        $abutment = $this->implantSession('2026-11-02 10:00');
        $withoutImplants = Patient::factory()->create();
        Appointment::factory()->for($this->doctor)->for($withoutImplants)->at('2026-11-03 10:00')->create();
        $this->actingAs($this->doctor->user);

        Livewire::test(ViewClinicalRecord::class, ['record' => $this->patient->getRouteKey()])->assertActionVisible('implantCard');
        Livewire::test(ViewClinicalRecord::class, ['record' => $withoutImplants->getRouteKey()])->assertActionHidden('implantCard');
        Livewire::test(ViewConsultation::class, ['record' => $surgery->getRouteKey()])->assertActionVisible('implantCard');
        Livewire::test(ViewConsultation::class, ['record' => $abutment->getRouteKey()])->assertActionHidden('implantCard');
    }

    public function test_the_evolution_note_of_an_implant_says_its_data_go_to_the_card(): void
    {
        $appointment = Appointment::factory()->for($this->doctor)->for($this->implant)->for($this->patient)->at('2026-11-02 10:00', 60)->confirmed()->create(['treatment_plan_item_id' => $this->fixture->id]);
        $consultation = app(ConsultationService::class)->startFromAppointment($appointment, $this->doctor->user);
        $this->actingAs($this->doctor->user);

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->assertSee('En la cirugía, la marca, el lote y la medida del implante salen en su carné de implantes.');
    }

    /**
     * Una sesión del implante del plan, terminada: con lo anotado en su evolución y, si se usó, el implante con su serie.
     *
     * @param  array<string, string>  $details
     */
    private function implantSession(string $at, array $details = [], ?string $serial = null): Consultation
    {
        $this->travelTo($at);
        $appointment = Appointment::factory()->for($this->doctor)->for($this->implant)->for($this->patient)->at($at, 60)->confirmed()->create(['treatment_plan_item_id' => $this->fixture->id]);
        $consultations = app(ConsultationService::class);
        $consultation = $consultations->startFromAppointment($appointment, $this->doctor->user);
        $consultation->update(['procedure_details' => [...($consultation->procedure_details ?? []), ...$details]]);
        $unit = $serial !== null ? SupplyBatch::query()->where('serial', $serial)->sole() : null;
        $consultations->close($consultation, $this->doctor->user, $unit ? [['supply_id' => $this->units->id, 'quantity' => 1, 'batch_id' => $unit->id]] : []);

        return $consultation->fresh();
    }
}
