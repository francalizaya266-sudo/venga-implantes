<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentStatus;
use App\Enums\MessageTemplateKey;
use App\Filament\Resources\ScheduleBlocks\Pages\ManageScheduleBlocks;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\ScheduleBlock;
use App\Models\Setting;
use App\Models\Treatment;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Agenda\BlockNotices;
use App\Services\Booking\AppointmentReminders;
use App\Services\Booking\AppointmentService;
use App\Services\Booking\PatientChangePolicy;
use App\Services\Booking\RescheduleMode;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Dates;
use Carbon\CarbonImmutable;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\Concerns\ReadsNotifications;
use Tests\TestCase;

/**
 * El doctor no puede venir: se bloquea el día y, en vez de mover las citas una por una, a cada paciente le llega su
 * enlace para elegir otro horario.
 */
class ClosedDayNoticesTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase, ReadsNotifications;

    private Treatment $treatment;

    private Doctor $doctor;

    private User $reception;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        Setting::set('clinic.name', 'Consultorio Sonrisa');
        $this->freezeMonday();
        $this->treatment = Treatment::factory()->create(['name' => 'Limpieza dental', 'duration_minutes' => 30]);
        $this->doctor = $this->doctorOffering($this->treatment);
        $this->doctor->update(['name' => 'Dr. Luis Ramos']);
        $this->reception = User::factory()->reception()->create();
    }

    public function test_each_patient_inside_the_closed_day_gets_a_link_to_choose_another_time(): void
    {
        $lucia = $this->visit('Lucía', '2026-11-03 10:00');
        $bruno = $this->visit('Bruno', '2026-11-03 16:00');
        $carla = $this->visit('Carla', '2026-11-04 10:00');
        // El recordatorio de Lucía ya estaba por enviar: ya no sirve.
        app(WhatsAppOutbox::class)->queueForAppointment($lucia, MessageTemplateKey::Reminder);
        $block = $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        $this->actingAs($this->reception);

        Livewire::test(ManageScheduleBlocks::class)
            ->mountAction(TestAction::make('notifyPatients')->table($block))
            ->assertMountedActionModalSee(['Lucía Prueba', Dates::shortDayAndTime('2026-11-03 10:00'), 'Bruno Prueba', 'Limpieza dental'])
            ->assertMountedActionModalDontSee('Carla Prueba')
            ->assertSchemaStateSet(['reason' => 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('2 avisos listos en Avisos', $this->lastNotification()['title']);
        $this->assertSame([MessageTemplateKey::DayClosed], $this->pendingNotices($lucia));
        $this->assertSame([MessageTemplateKey::DayClosed], $this->pendingNotices($bruno));
        $this->assertSame([], $this->pendingNotices($carla));

        $text = app(WhatsAppOutbox::class)->render($lucia->messages()->pending()->sole());
        $this->assertStringStartsWith(
            "Hola Lucía, te escribimos de Consultorio Sonrisa. El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.\nPor eso tenemos que cambiar tu cita de limpieza dental del martes 3 de noviembre a las ".Dates::time('10:00').'. Elige el horario que te quede mejor aquí, con un toque:',
            $text,
        );
        // El enlace abre directo "Cambiar el horario".
        $this->assertMatchesRegularExpression('#/c/[A-Za-z0-9]{32}/cambiar\n#', $text);
    }

    public function test_a_notice_not_sent_yet_is_replaced_when_prepared_again(): void
    {
        $lucia = $this->visit('Lucía', '2026-11-03 10:00');
        $block = $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$lucia], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');
        $this->actingAs($this->reception);

        // Todavía no salió: no cuenta como pedido, y se puede preparar de nuevo con otro porqué.
        Livewire::test(ManageScheduleBlocks::class)
            ->mountAction(TestAction::make('notifyPatients')->table($block))
            ->assertMountedActionModalDontSee('(ya se le pidió elegir otro)')
            ->setActionData(['reason' => 'El Dr. Luis Ramos estará en un congreso el martes 3 de noviembre.'])
            ->callMountedAction();

        $this->assertSame([MessageTemplateKey::DayClosed], $this->pendingNotices($lucia));
        $this->assertStringContainsString('El Dr. Luis Ramos estará en un congreso', app(WhatsAppOutbox::class)->render($lucia->messages()->pending()->sole()));
    }

    public function test_from_the_link_the_patient_moves_it_even_the_day_before_and_it_leaves_the_closed_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-02 12:00', 'America/Lima'));
        $inside = $this->visit('Lucía', '2026-11-03 10:00');
        $outside = Appointment::factory()->for($this->doctorOffering($this->treatment))->for($this->treatment)->confirmed()->at('2026-11-03 10:00')->create();
        $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$inside], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');
        $outbox = app(WhatsAppOutbox::class);
        $message = $inside->messages()->pending()->sole();
        preg_match('#/c/([A-Za-z0-9]{32})/cambiar#', $outbox->render($message), $link);
        $outbox->markSent($message, $this->reception);

        // Faltan 22 horas: con su día cerrado elige él mismo, sin esperar que el consultorio apruebe.
        $this->getJson(route('api.v1.links.change', $link[1]))->assertOk()->assertJsonPath('data.automatic', true);
        $this->postJson(route('api.v1.links.change.save', $link[1]), ['chosen' => ['2026-11-04 10:00']])->assertOk();

        $inside->refresh();
        $this->assertSame(['2026-11-04 10:00', AppointmentStatus::Confirmed], [$inside->starts_at->format('Y-m-d H:i'), $inside->status]);
        $this->assertFalse($inside->isInsideABlock());
        // La que no está en un día cerrado sigue con el plazo de siempre: a menos de un día, lo aprueba el consultorio.
        $this->assertSame(RescheduleMode::NeedsApproval, app(PatientChangePolicy::class)->rescheduleMode($outside));
    }

    public function test_moving_it_by_hand_drops_the_notice_not_sent_yet(): void
    {
        $lucia = $this->visit('Lucía', '2026-11-03 10:00');
        $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$lucia], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');

        app(AppointmentService::class)->rescheduleByStaff($lucia->fresh(), CarbonImmutable::parse('2026-11-04 16:00'), $this->reception);

        // Ya tiene otro horario: queda el aviso del cambio, no el que le pedía elegir uno.
        $this->assertSame([MessageTemplateKey::Rescheduled], $this->pendingNotices($lucia));
    }

    public function test_no_reminder_is_prepared_for_an_appointment_inside_a_block(): void
    {
        // Agendadas la semana anterior: el día antes ya les toca su recordatorio.
        $this->travelTo(CarbonImmutable::parse('2026-10-26 10:00', 'America/Lima'));
        $lucia = $this->visit('Lucía', '2026-11-03 10:00');
        $other = Appointment::factory()->for($this->doctorOffering($this->treatment))->for($this->treatment)->confirmed()->at('2026-11-03 10:00')->create();
        $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        $this->travelTo(CarbonImmutable::parse('2026-11-02 09:05', 'America/Lima'));

        $this->assertSame(1, app(AppointmentReminders::class)->prepareReminders());
        $this->assertSame([], $this->pendingNotices($lucia));
        $this->assertSame([MessageTemplateKey::Reminder], $this->pendingNotices($other));
    }

    public function test_who_was_already_asked_is_not_asked_again_and_who_has_no_phone_is_left_to_call(): void
    {
        $asked = $this->visit('Lucía', '2026-11-03 10:00');
        $withoutPhone = $this->visit('Bruno', '2026-11-03 11:00', ['patient_id' => Patient::factory()->create(['first_name' => 'Bruno', 'last_name' => 'Prueba', 'account_id' => null])->id]);
        $this->visit('Diego', '2026-11-03 16:00');
        $block = $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$asked], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');
        app(WhatsAppOutbox::class)->markSent($asked->messages()->pending()->sole(), $this->reception);
        $this->actingAs($this->reception);

        Livewire::test(ManageScheduleBlocks::class)
            ->mountAction(TestAction::make('notifyPatients')->table($block))
            ->assertMountedActionModalSee(['Lucía Prueba', '(ya se le pidió elegir otro)', 'Bruno Prueba', '(sin celular: hay que llamarlo)', 'Diego Prueba'])
            ->callMountedAction();

        $notice = $this->lastNotification();
        $this->assertSame(['1 aviso listo en Avisos', 'Cada uno lleva su enlace para elegir otro horario. Quien elija, sale de este día solo y a recepción le llega el aviso. Sin celular, hay que llamar a Bruno Prueba.'], [$notice['title'], $notice['body']]);
        $this->assertSame(1, WhatsappMessage::query()->where('appointment_id', $asked->id)->count());
        $this->assertSame([], $this->pendingNotices($withoutPhone));
    }

    public function test_with_nobody_left_to_ask_it_only_says_who_to_call(): void
    {
        $asked = $this->visit('Lucía', '2026-11-03 10:00');
        $block = $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$asked], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');
        app(WhatsAppOutbox::class)->markSent($asked->messages()->pending()->sole(), $this->reception);
        $this->actingAs($this->reception);
        $notify = fn () => Livewire::test(ManageScheduleBlocks::class)->mountAction(TestAction::make('notifyPatients')->table($block))->callMountedAction();

        $notify();
        $notice = $this->lastNotification();
        $this->assertSame(['No se preparó ningún aviso', 'A todos ya se les había pedido elegir otro horario.'], [$notice['title'], $notice['body']]);

        $this->visit('Bruno', '2026-11-03 11:00', ['patient_id' => Patient::factory()->create(['first_name' => 'Bruno', 'last_name' => 'Prueba', 'account_id' => null])->id]);
        $notify();
        $notice = $this->lastNotification();
        $this->assertSame(['No se preparó ningún aviso', 'Sin celular, hay que llamar a Bruno Prueba.'], [$notice['title'], $notice['body']]);
    }

    public function test_who_moved_to_a_day_that_also_closes_is_asked_again(): void
    {
        $lucia = $this->visit('Lucía', '2026-11-03 10:00');
        $this->block('2026-11-03 00:00', '2026-11-04 00:00', $this->doctor);
        app(BlockNotices::class)->notify([$lucia], 'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre.');
        app(WhatsAppOutbox::class)->markSent($lucia->messages()->pending()->sole(), $this->reception);
        $this->travel(1)->hour();
        app(AppointmentService::class)->rescheduleByStaff($lucia->fresh(), CarbonImmutable::parse('2026-11-04 10:00'), $this->reception);
        $wednesday = $this->block('2026-11-04 00:00', '2026-11-05 00:00', $this->doctor);
        $this->actingAs($this->reception);

        Livewire::test(ManageScheduleBlocks::class)
            ->mountAction(TestAction::make('notifyPatients')->table($wednesday))
            ->assertMountedActionModalSee('Lucía Prueba')
            ->assertMountedActionModalDontSee('(ya se le pidió elegir otro)')
            ->callMountedAction();

        // El aviso que le decía "tu cita ahora es el miércoles" ya no sirve: el miércoles tampoco se atiende.
        $this->assertSame('1 aviso listo en Avisos', $this->lastNotification()['title']);
        $this->assertSame([MessageTemplateKey::DayClosed], $this->pendingNotices($lucia));
    }

    public function test_blocking_hours_with_appointments_inside_offers_to_notify_the_patients(): void
    {
        $this->visit('Lucía', '2026-11-03 10:00');
        $this->actingAs($this->reception);

        Livewire::test(ManageScheduleBlocks::class)
            ->callAction('create', ['doctor_id' => $this->doctor->id, 'type' => 'other', 'all_day' => false, 'starts_at' => '2026-11-03 08:00', 'ends_at' => '2026-11-03 19:00'])
            ->assertHasNoFormErrors();

        $block = ScheduleBlock::query()->sole();
        $notice = $this->shownNotifications()->firstWhere('title', 'Hay 1 cita en ese horario');
        $this->assertSame(
            [['label' => 'Avisar al paciente', 'url' => ManageScheduleBlocks::notifyPatientsUrl($block)], ['label' => 'Ver esa cita', 'url' => ManageScheduleBlocks::appointmentsInsideUrl()]],
            array_map(fn (array $action) => ['label' => $action['label'], 'url' => $action['url']], $notice['actions']),
        );
        // Ese enlace abre la lista de bloqueos con la ventana ya abierta.
        Livewire::withQueryParams(['tableAction' => 'notifyPatients', 'tableActionRecord' => $block->id])
            ->test(ManageScheduleBlocks::class)
            ->call('mountDefaultActions')
            ->assertMountedActionModalSee('Lucía Prueba');
    }

    public function test_the_reason_says_who_does_not_attend_and_when(): void
    {
        $this->assertSame(
            'El Dr. Luis Ramos no podrá atender el martes 3 de noviembre de '.Dates::time('15:00').' a '.Dates::time('19:00').'.',
            BlockNotices::reason($this->block('2026-11-03 15:00', '2026-11-03 19:00', $this->doctor)),
        );
        $this->assertSame('El consultorio no atenderá del martes 3 al miércoles 4 de noviembre.', BlockNotices::reason($this->block('2026-11-03 00:00', '2026-11-05 00:00')));
        $this->doctor->update(['name' => 'Dra. Ana Torres']);
        $this->assertSame('La Dra. Ana Torres no podrá atender del lunes 30 de noviembre al martes 1 de diciembre.', BlockNotices::reason($this->block('2026-11-30 00:00', '2026-12-02 00:00', $this->doctor->fresh())));
    }

    /** @param  array<string, mixed>  $attributes */
    private function visit(string $firstName, string $startsAt, array $attributes = []): Appointment
    {
        return Appointment::factory()
            ->for($this->doctor)
            ->for($this->treatment)
            ->for(Patient::factory()->state(['first_name' => $firstName, 'last_name' => 'Prueba']))
            ->confirmed()
            ->at($startsAt)
            ->create($attributes);
    }

    private function block(string $from, string $to, ?Doctor $doctor = null): ScheduleBlock
    {
        return ScheduleBlock::query()->create(['doctor_id' => $doctor?->id, 'type' => 'other', 'starts_at' => $from, 'ends_at' => $to]);
    }

    /** @return list<MessageTemplateKey> */
    private function pendingNotices(Appointment $appointment): array
    {
        return $appointment->messages()->pending()->orderBy('id')->pluck('template_key')->all();
    }
}
