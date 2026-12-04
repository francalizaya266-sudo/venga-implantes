<?php

namespace Tests\Feature\Filament;

use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\ViewConsultation;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\RelationManagers\TreatmentPlansRelationManager;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\Catalog\TreatmentCatalog;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\TreatmentPlanService;
use App\Services\Dashboard\FollowUpResults;
use App\Services\Dashboard\FollowUps;
use App\Services\Reports\MoneyWaiting;
use App\Services\Reports\ReportPeriod;
use App\Support\TreatmentScenes;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AnswersWhatsAppQuestion;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/** Presupuesto con opciones: implante, puente o prótesis, lado a lado; el paciente firma una y las demás quedan guardadas. */
class TreatmentPlanOptionsTest extends TestCase
{
    use AnswersWhatsAppQuestion, CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    /** La evaluación donde el doctor le arma el presupuesto (con ella, el paciente es suyo). */
    private Consultation $visit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();

        // Coronas y prótesis no vienen de entrada: se agregan de los tratamientos sugeridos.
        app(TreatmentCatalog::class)->add(['corona-dental', 'corona-sobre-implante', 'protesis-removible']);
        $this->doctor = $this->doctorOffering($this->treatment('implante'));
        $this->patient = Patient::factory()->create();
        $this->visit = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctor->user);
    }

    public function test_another_option_starts_with_the_same_procedures_and_goes_out_together_with_the_first(): void
    {
        $implant = $this->implantBudget();
        $this->actingAs($this->doctor->user);
        Repeater::fake();

        // Viene con lo mismo del implante: se cambia solo lo que es distinto.
        $component = Livewire::test(TreatmentPlansRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->mountAction(TestAction::make('addOption')->table($implant))
            ->assertMountedActionModalSee(['Otra opción para el paciente', 'Viene con lo mismo de «Implante»'])
            ->assertSchemaStateSet(fn (array $state) => $this->assertSame(['Implante dental', 'Corona sobre implante'], array_column($state['items'], 'description')) ?? [])
            ->fillForm([
                'title' => 'Puente fijo',
                'duration' => '3 semanas',
                'items' => [['treatment_id' => $this->treatment('corona-dental')->id, 'description' => 'Puente fijo de 3 piezas', 'tooth' => '35', 'surfaces' => null, 'quantity' => 1, 'unit_price' => 2400, 'discount' => 0, 'sessions_planned' => 3, 'status' => 'pending']],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Opción guardada. Al imprimir o enviar el presupuesto salen todas juntas.');

        $bridge = TreatmentPlan::query()->latest('id')->firstOrFail();
        $implant->refresh();
        $this->assertNotNull($implant->option_group);
        $this->assertSame([$implant->option_group, 'Puente fijo', '3 semanas', TreatmentPlanStatus::Draft, $this->doctor->id], [$bridge->option_group, $bridge->title, $bridge->duration, $bridge->status, $bridge->doctor_id]);
        $this->assertSame(['Puente fijo de 3 piezas'], $bridge->items->pluck('description')->all());

        // En la lista se ve que son alternativas y no dos planes que suman.
        $component
            ->assertTableColumnHasDescription('title', 'Opción 1 de 2 · Implante dental · pieza 36 · Corona sobre implante · pieza 36', $implant)
            ->assertTableColumnHasDescription('title', 'Opción 2 de 2 · Puente fijo de 3 piezas · pieza 35', $bridge)
            ->assertActionVisible(TestAction::make('print')->table($bridge))
            ->assertActionVisible(TestAction::make('addOption')->table($bridge));

        // Una sola hoja, lado a lado: precio, tiempo, sesiones y lo que incluye cada una.
        $this->get(TreatmentPlansRelationManager::printUrl($bridge))
            ->assertOk()
            ->assertSeeInOrder(['Opciones de tratamiento y presupuesto', 'Opción 1', 'Implante', 'Opción 2', 'Puente fijo', 'S/ 4,700.00', 'S/ 2,400.00', '4 a 6 meses', '3 semanas', '4 sesiones', '3 sesiones'])
            ->assertSeeInOrder(['Implante dental · pieza 36', 'S/ 3,500.00', 'Corona sobre implante · pieza 36', 'S/ 1,200.00', 'Puente fijo de 3 piezas · pieza 35', 'Elijo la opción 1', 'Elijo la opción 2'])
            ->assertSee('Ya se lo entregué al paciente');

        // Por WhatsApp van las dos en un mensaje (el total de cada una y el enlace que las muestra), y con eso las dos
        // quedan presentadas.
        $component
            ->mountAction(TestAction::make('sendWhatsApp')->table($implant))
            ->assertSchemaStateSet(function (array $state) {
                $this->assertStringContainsString('Total: S/ 4,700.00 con la opción 1 o S/ 2,400.00 con la opción 2', $state['body']);
                $this->assertStringContainsString("Míralo completo aquí, con lo que incluye y las formas de pago:\n{enlace}", $state['body']);

                return [];
            })
            ->callMountedAction();
        $this->answerWhatsApp($component);

        $this->assertSame([TreatmentPlanStatus::Proposed, TreatmentPlanStatus::Proposed], [$implant->fresh()->status, $bridge->fresh()->status]);

        // {plan}, para quien prefiera el presupuesto entero en el mensaje, también trae las dos.
        $text = app(TreatmentPlanService::class)->whatsappDraft($implant->fresh())->params['plan'];
        $this->assertStringContainsString("Opción 1: Implante: S/ 4,700.00 (4 a 6 meses, 4 sesiones)\n1. Implante dental", $text);
        $this->assertStringContainsString("Opción 2: Puente fijo: S/ 2,400.00 (3 semanas, 3 sesiones)\n1. Puente fijo de 3 piezas", $text);
    }

    public function test_reception_prints_the_options_without_teeth_or_findings(): void
    {
        $implant = $this->implantBudget();
        $this->option($implant, 'Prótesis removible', '1 mes', 'protesis-removible', 900, 4);
        $this->actingAs(User::factory()->reception()->create());

        $this->get(TreatmentPlansRelationManager::printUrl($implant))
            ->assertOk()
            ->assertSeeInOrder(['Presupuesto con opciones', 'Implante', 'Prótesis removible', 'S/ 4,700.00', 'S/ 900.00', 'Implante dental', 'Prótesis removible'])
            ->assertDontSee(['Opciones de tratamiento y presupuesto', 'pieza 36', 'Su odontograma', 'Ya se lo entregué al paciente']);
    }

    public function test_the_patient_signs_one_option_and_the_other_stays_saved_as_not_chosen(): void
    {
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        app(TreatmentPlanService::class)->markProposed($implant);
        $this->actingAs($this->doctor->user);

        $component = Livewire::test(TreatmentPlansRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->mountAction(TestAction::make('accept')->table($bridge))
            ->assertMountedActionModalSee(['Aceptar la opción 2: Puente fijo', 'Es la opción 2 de 2. Al firmarla, la otra (Implante) queda guardada como no elegida.'])
            ->fillForm(['signature' => $this->signature()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Plan aceptado y firmado');

        $implant->refresh();
        $this->assertSame([TreatmentPlanStatus::Accepted, TreatmentPlanStatus::Cancelled], [$bridge->fresh()->status, $implant->status]);
        $this->assertStringContainsString('Cancelado: el paciente eligió la opción 2 (Puente fijo)', (string) $implant->notes);

        // Ya eligió: no se le suman más opciones y la que no eligió no se firma.
        $component
            ->call('$refresh')
            ->assertActionHidden(TestAction::make('addOption')->table($bridge))
            ->assertActionHidden(TestAction::make('accept')->table($implant))
            ->assertTableColumnHasDescription('title', 'Opción 2 de 2 · Puente fijo de 3 piezas · pieza 35', $bridge);

        // Su hoja ya es la de un solo plan, con su firma.
        $this->get(TreatmentPlansRelationManager::printUrl($bridge))
            ->assertOk()
            ->assertSee(['Plan de tratamiento y presupuesto', 'Aceptó el plan'])
            ->assertDontSee('Elijo la opción');
    }

    public function test_booking_or_starting_an_option_also_chooses_it(): void
    {
        $plans = app(TreatmentPlanService::class);
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        $denture = $this->option($implant, 'Prótesis removible', '1 mes', 'protesis-removible', 900, 4);

        // Tres opciones es lo que entra lado a lado en una hoja.
        $this->assertFalse($implant->freshOptions()->takesAnotherOption());
        $this->assertTrue($this->implantBudget()->takesAnotherOption());

        // Al agendar su sesión, el puente queda aceptado (por sesión): las otras dos se cierran.
        $plans->accept($bridge);

        $this->assertSame(
            [TreatmentPlanStatus::Cancelled, TreatmentPlanStatus::Accepted, TreatmentPlanStatus::Cancelled],
            [$implant->fresh()->status, $bridge->fresh()->status, $denture->fresh()->status],
        );

        // Si se trabaja una opción en la atención sin firmarla, al terminarla también es la elegida.
        $again = $this->implantBudget();
        $other = $this->bridgeOption($again);
        $this->visit->planItems()->attach($again->items()->firstOrFail());
        app(ConsultationService::class)->close($this->visit, $this->doctor->user);

        $this->assertSame([TreatmentPlanStatus::InProgress, TreatmentPlanStatus::Cancelled], [$again->fresh()->status, $other->fresh()->status]);
        $this->assertStringContainsString('el paciente eligió la opción 1 (Implante)', (string) $other->fresh()->notes);
    }

    public function test_what_the_doctor_adds_at_a_visit_goes_apart_while_the_patient_chooses(): void
    {
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        $this->actingAs($this->doctor->user);

        [$plan] = app(TreatmentPlanService::class)->addToPlan($this->visit, $this->doctor->user, [['description' => 'Limpieza dental', 'unit_price' => 80]]);

        $this->assertNotContains($plan?->getKey(), [$implant->getKey(), $bridge->getKey()]);
        $this->assertNull($plan?->option_group);
        $this->assertSame([2, 1, 1], [$implant->items()->count(), $bridge->items()->count(), $plan?->items()->count()]);
    }

    public function test_a_budget_with_options_counts_once_and_saying_no_closes_all_of_them(): void
    {
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        app(TreatmentPlanService::class)->markProposed($bridge);
        $this->travel(8)->days();

        // Se le escribe una vez, por la primera; y lo que espera es una sola opción, no la suma de las dos.
        $this->assertSame([$implant->id], TreatmentPlan::query()->awaitingAnswer()->pluck('id')->all());
        $awaiting = app(FollowUps::class)->plansAwaitingAnswer();
        $this->assertSame([1, 4700.0], [$awaiting['count'], $awaiting['total']]);

        $waiting = new MoneyWaiting(new ReportPeriod(now()->subMonth(), now()));
        $this->assertSame([$implant->id], $waiting->unansweredPlans()->map(fn (array $row) => $row['plan']->id)->all());
        $this->assertSame([1, 0], [$waiting->acceptance()['presented'], $waiting->acceptance()['accepted']]);

        // "No le interesa": se cierran las dos.
        app(FollowUpResults::class)->record($this->patient, FollowUpTopic::Proposed, ['result' => FollowUpResult::Declined, 'reason' => FollowUpReason::Price]);

        $this->assertSame([TreatmentPlanStatus::Cancelled, TreatmentPlanStatus::Cancelled], [$implant->fresh()->status, $bridge->fresh()->status]);
        $this->assertSame([], TreatmentPlan::query()->awaitingAnswer()->pluck('id')->all());
    }

    public function test_an_accepted_option_counts_as_the_accepted_budget(): void
    {
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        app(TreatmentPlanService::class)->markProposed($implant);
        app(TreatmentPlanService::class)->accept($bridge->fresh());

        $acceptance = (new MoneyWaiting(new ReportPeriod(now()->startOfDay(), now()->endOfDay())))->acceptance();

        $this->assertSame([1, 1, 100.0, 2400.0], [$acceptance['presented'], $acceptance['accepted'], $acceptance['rate'], $acceptance['accepted_amount']]);
    }

    public function test_at_the_end_of_the_visit_the_patient_picks_an_option_and_signs_it(): void
    {
        $visit = $this->visit;
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        app(ConsultationService::class)->close($visit, $this->doctor->user);
        $this->actingAs($this->doctor->user);

        // "Mostrar al paciente": las dos, lado a lado, cada una con su dibujo.
        $this->get(ConsultationResource::presentUrl($visit))
            ->assertOk()
            ->assertSeeInOrder(['Sus opciones', 'Opción 1', 'Implante', 'S/ 4,700.00', '4 a 6 meses', 'Opción 2', 'Puente fijo', 'S/ 2,400.00', '3 semanas'])
            ->assertDontSee('Su plan de tratamiento');

        Livewire::test(ViewConsultation::class, ['record' => $visit->getRouteKey()])
            ->assertSeeInOrder(['Presupuesto con 2 opciones, por elegir', 'Implante: S/ 4,700.00 · Puente fijo: S/ 2,400.00', 'Elige y firma'])
            ->mountAction('chooseOption')
            ->assertMountedActionModalSee(['¿Qué opción eligió el paciente?', 'Opción 1: Implante · S/ 4,700.00 · 4 a 6 meses', 'Opción 2: Puente fijo · S/ 2,400.00 · 3 semanas'])
            ->callMountedAction()
            ->assertHasActionErrors(['plan' => 'required'])
            ->fillForm(['plan' => $bridge->id])
            ->callMountedAction()
            ->assertMountedActionModalSee(['Aceptar la opción 2: Puente fijo', 'Puente fijo de 3 piezas · pieza 35: S/ 2,400.00'])
            ->fillForm(['signature' => $this->signature()])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Plan aceptado y firmado');

        $this->assertSame([TreatmentPlanStatus::Accepted, TreatmentPlanStatus::Cancelled], [$bridge->fresh()->status, $implant->fresh()->status]);
    }

    public function test_each_option_shows_how_its_main_procedure_ends_up_not_the_cleaning_that_comes_with_it(): void
    {
        $implant = $this->implantBudget();
        $denture = $this->option($implant, 'Prótesis removible', '1 mes', 'protesis-removible', 900, 4);
        $denture->items()->create(['treatment_id' => $this->treatment('limpieza-dental')->id, 'description' => 'Limpieza dental', 'unit_price' => 120, 'sessions_planned' => 1]);
        $this->actingAs($this->doctor->user);

        $this->get(TreatmentPlansRelationManager::printUrl($implant))
            ->assertOk()
            ->assertSee(TreatmentScenes::finished(new TreatmentPlanItem(['description' => 'Implante dental']))?->toHtml() ?? '', false)
            ->assertSee(TreatmentScenes::finished(new TreatmentPlanItem(['description' => 'Prótesis removible']))?->toHtml() ?? '', false)
            ->assertDontSee(TreatmentScenes::svg('cleaning', TreatmentScenes::finishedStep('cleaning'))?->toHtml() ?? '', false);
    }

    public function test_the_first_session_waits_for_the_choice_unless_every_option_starts_the_same(): void
    {
        $visit = $this->visit;
        $implant = $this->implantBudget();
        $bridge = $this->bridgeOption($implant);
        app(ConsultationService::class)->close($visit, $this->doctor->user);
        $this->actingAs($this->doctor->user);

        // El implante y el puente empiezan distinto: no se agenda la cirugía antes de que elija.
        Livewire::test(ViewConsultation::class, ['record' => $visit->getRouteKey()])
            ->assertSee('Primera sesión: según la opción que elija')
            ->assertDontSee('Primera sesión del presupuesto');

        // Si las dos empiezan con la limpieza, esa sí se puede agendar ya.
        $bridge->items()->update(['sort_order' => 1]);
        foreach ([$implant, $bridge] as $option) {
            $option->items()->create(['treatment_id' => $this->treatment('limpieza-dental')->id, 'description' => 'Limpieza dental', 'unit_price' => 120, 'sessions_planned' => 1, 'sort_order' => 0]);
        }

        Livewire::test(ViewConsultation::class, ['record' => $visit->getRouteKey()])
            ->assertSee('Primera sesión del presupuesto: Limpieza dental')
            ->assertDontSee('según la opción que elija');
    }

    private function treatment(string $slug): Treatment
    {
        return Treatment::query()->where('slug', $slug)->firstOrFail();
    }

    /** El presupuesto de un implante en la 36, armado en la evaluación y en borrador: la opción 1. */
    private function implantBudget(): TreatmentPlan
    {
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'consultation_id' => $this->visit->id, 'title' => 'Implante', 'duration' => '4 a 6 meses', 'status' => TreatmentPlanStatus::Draft]);
        $plan->items()->create(['treatment_id' => $this->treatment('implante')->id, 'description' => 'Implante dental', 'tooth' => '36', 'unit_price' => 3500, 'sessions_planned' => 2, 'sort_order' => 1]);
        $plan->items()->create(['treatment_id' => $this->treatment('corona-sobre-implante')->id, 'description' => 'Corona sobre implante', 'tooth' => '36', 'unit_price' => 1200, 'sessions_planned' => 2, 'sort_order' => 2]);

        return $plan;
    }

    /** La opción 2: un puente fijo del 35 al 37. */
    private function bridgeOption(TreatmentPlan $implant): TreatmentPlan
    {
        return $this->option($implant, 'Puente fijo', '3 semanas', 'corona-dental', 2400, 3, 'Puente fijo de 3 piezas', '35');
    }

    private function option(TreatmentPlan $first, string $title, string $duration, string $slug, float $price, int $sessions, ?string $description = null, ?string $tooth = null): TreatmentPlan
    {
        $plan = TreatmentPlan::create([
            'patient_id' => $first->patient_id,
            'doctor_id' => $first->doctor_id,
            'consultation_id' => $first->consultation_id,
            'option_group' => app(TreatmentPlanService::class)->optionGroup($first),
            'title' => $title,
            'duration' => $duration,
            'status' => TreatmentPlanStatus::Draft,
        ]);
        $treatment = $this->treatment($slug);
        $plan->items()->create(['treatment_id' => $treatment->id, 'description' => $description ?? $treatment->name, 'tooth' => $tooth, 'unit_price' => $price, 'sessions_planned' => $sessions]);

        return $plan;
    }

    private function signature(): string
    {
        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 20, 80, 280, 40, imagecolorallocate($image, 15, 23, 42));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
