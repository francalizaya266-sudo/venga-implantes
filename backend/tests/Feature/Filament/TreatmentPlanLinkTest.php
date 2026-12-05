<?php

namespace Tests\Feature\Filament;

use App\Enums\MagicLinkPurpose;
use App\Enums\MessageTemplateKey;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\RelationManagers\TreatmentPlansRelationManager;
use App\Filament\Resources\TreatmentPlans\Pages\ListTreatmentPlans;
use App\Filament\Resources\TreatmentPlans\Pages\ViewTreatmentPlan;
use App\Filament\Widgets\FollowUpsToday;
use App\Livewire\WhatsappSentQuestion;
use App\Models\Doctor;
use App\Models\MagicLink;
use App\Models\MessageTemplate;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Clinical\ConsultationService;
use App\Services\Web\PlanLink;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\AnswersWhatsAppQuestion;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/** Presupuesto por enlace: el WhatsApp lleva el enlace que lo abre en el celular y el seguimiento dice si lo vio. */
class TreatmentPlanLinkTest extends TestCase
{
    use AnswersWhatsAppQuestion, CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        $this->doctor = $this->doctorOffering(Treatment::factory()->create());
        $this->patient = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Quispe']);
    }

    public function test_the_budget_goes_out_with_its_link_and_the_follow_up_says_whether_the_patient_opened_it(): void
    {
        $plan = $this->budgetAtTheVisit();
        $this->actingAs($this->doctor->user);

        $record = Livewire::test(TreatmentPlansRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->mountAction(TestAction::make('sendWhatsApp')->table($plan))
            ->assertSchemaStateSet(fn (array $state) => $this->assertStringContainsString("Total: S/ 800.00 (vale hasta el 2 de diciembre)\n\nMíralo completo aquí, con lo que incluye y las formas de pago:\n{enlace}", $state['body']) ?? [])
            ->callMountedAction();
        $token = $this->tokenSentBy($record);
        $this->answerWhatsApp($record);

        // El enlace abre ese presupuesto y nada más, por 60 días.
        $link = MagicLink::sole();
        $this->assertSame([MagicLinkPurpose::Plan, $plan->id, $this->patient->account_id], [$link->purpose, $link->treatment_plan_id, $link->account_id]);
        $this->assertSame('2027-01-01 08:00', $link->expires_at->format('Y-m-d H:i'));
        $this->assertSame($plan->id, WhatsappMessage::sole()->treatment_plan_id);
        $this->assertSame(TreatmentPlanStatus::Proposed, $plan->fresh()->status);

        $this->actingAs(User::factory()->reception()->create());
        Livewire::test(ListTreatmentPlans::class)->assertSee('no abrió el enlace');

        // Rosa lo abre en su celular a las 10:30.
        $this->travelTo(now()->setTime(10, 30));
        $this->postJson(route('api.v1.links.seen', $token))->assertNoContent();

        $this->travelTo(now()->setTime(12, 30));
        Livewire::test(ListTreatmentPlans::class)
            ->assertSee('lo vio hace 2 horas')
            ->assertDontSee('no abrió el enlace');
        Livewire::test(ViewTreatmentPlan::class, ['record' => $plan->getKey()])
            ->assertSee(['Lo vio en su celular', 'El 02/11 a las 10:30'])
            ->assertDontSee('la última vez');

        // Lo vuelve a ver al día siguiente: quedan la primera vez y la última.
        $this->travelTo('2026-11-03 20:15');
        $this->postJson(route('api.v1.links.seen', $token))->assertNoContent();

        Livewire::test(ViewTreatmentPlan::class, ['record' => $plan->getKey()])
            ->assertSee('El 02/11 a las 10:30; la última vez, el 03/11 a las 20:15');
    }

    public function test_a_budget_sent_without_its_link_says_nothing_about_seeing_it(): void
    {
        $plan = $this->budgetAtTheVisit();
        $plan->update(['status' => TreatmentPlanStatus::Proposed]);

        $this->actingAs(User::factory()->reception()->create());

        // Se entregó impreso: no hay enlace que pudiera abrir.
        Livewire::test(ListTreatmentPlans::class)
            ->assertCanSeeTableRecords([$plan])
            ->assertDontSee(['no abrió el enlace', 'lo vio']);
        Livewire::test(ViewTreatmentPlan::class, ['record' => $plan->getKey()])
            ->assertDontSee('Lo vio en su celular');
    }

    public function test_today_says_who_saw_the_budget_they_have_not_answered(): void
    {
        $plan = $this->budgetAtTheVisit();
        $plan->update(['status' => TreatmentPlanStatus::Proposed, 'proposed_at' => now()->subDays(8)]);
        $this->travelTo('2026-11-01 21:00');
        app(PlanLink::class)->markViewed($plan);
        $this->freezeMonday();

        $this->actingAs(User::factory()->reception()->create());

        Livewire::test(FollowUpsToday::class)
            ->assertSee(['Presupuestos sin respuesta', 'Rosa Quispe', 'S/ 800.00 · '.$this->doctor->name.' · presentado hace 1 semana · lo vio hace 11 horas']);
    }

    public function test_asking_whether_they_could_review_it_sends_the_link_of_that_budget_again(): void
    {
        $plan = $this->budgetAtTheVisit();
        $plan->update(['status' => TreatmentPlanStatus::Proposed, 'proposed_at' => now()->subDays(9)]);

        $this->actingAs(User::factory()->reception()->create());

        $list = Livewire::test(ListTreatmentPlans::class)
            ->mountTableAction('whatsapp', $plan)
            ->assertSet('mountedActions.0.data.body', fn (string $body) => str_contains($body, "¿Pudiste revisar tu plan de tratamiento con {$this->doctor->name}? Aquí lo tienes otra vez:\n{enlace}"))
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();
        $token = $this->tokenSentBy($list);
        $this->answerWhatsApp($list)->assertSee('Hace 9 días sin respuesta · le escribiste hace 0 segundos · no abrió el enlace');

        $message = WhatsappMessage::sole();
        $this->assertSame([MessageTemplateKey::PlanFollowUp, $plan->id], [$message->template_key, $message->treatment_plan_id]);
        $this->getJson(route('api.v1.links.show', $token))
            ->assertJsonPath('data.kind', 'plan')
            ->assertJsonPath('data.plan.options.0.total', 'S/ 800.00');
    }

    public function test_the_saved_budget_texts_start_carrying_the_link_unless_the_clinic_changed_them(): void
    {
        $oldBudget = "Hola {nombre}, te enviamos tu plan de tratamiento con {doctor}:\n\n{plan}\n\nTotal: {total}{vigencia}\nEs un presupuesto referencial: si en el camino el tratamiento cambia, te lo explicamos antes. Cualquier duda, escríbenos.";
        $ownFollowUp = 'Hola {nombre}, ¿pudiste revisar tu presupuesto? Escríbenos si tienes dudas.';
        $migration = require database_path('migrations/2026_12_04_042226_update_plan_templates_with_their_link.php');

        MessageTemplate::query()->updateOrCreate(['key' => MessageTemplateKey::TreatmentPlan], ['name' => MessageTemplateKey::TreatmentPlan->getLabel(), 'body' => $oldBudget]);
        MessageTemplate::query()->updateOrCreate(['key' => MessageTemplateKey::PlanFollowUp], ['name' => MessageTemplateKey::PlanFollowUp->getLabel(), 'body' => $ownFollowUp]);
        $migration->up();

        $this->assertSame(MessageTemplateKey::TreatmentPlan->defaultBody(), MessageTemplate::query()->where('key', MessageTemplateKey::TreatmentPlan)->value('body'));
        $this->assertSame($ownFollowUp, MessageTemplate::query()->where('key', MessageTemplateKey::PlanFollowUp)->value('body'));
    }

    /** Lo que la doctora le armó en la evaluación: una curación en la 36 y una endodoncia en la 46, en borrador. */
    private function budgetAtTheVisit(): TreatmentPlan
    {
        $visit = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctor->user);
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'consultation_id' => $visit->id, 'status' => TreatmentPlanStatus::Draft]);
        $plan->items()->create(['description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150, 'sort_order' => 1]);
        $plan->items()->create(['description' => 'Endodoncia', 'tooth' => '46', 'unit_price' => 650, 'sessions_planned' => 2, 'sort_order' => 2]);

        return $plan;
    }

    /** El enlace personal que salió en el WhatsApp que la pantalla acaba de abrir. */
    private function tokenSentBy(Testable $screen): string
    {
        $opened = collect($screen->effects['dispatches'] ?? [])->firstWhere('name', WhatsappSentQuestion::OPENED);
        parse_str((string) parse_url($opened['params']['url'], PHP_URL_QUERY), $query);
        $this->assertMatchesRegularExpression('#\n'.preg_quote(url('/c/'), '#').'/[A-Za-z0-9]{32}\n#', $query['text']);

        return (string) preg_replace('#^.*/c/([A-Za-z0-9]{32}).*$#s', '$1', $query['text']);
    }
}
