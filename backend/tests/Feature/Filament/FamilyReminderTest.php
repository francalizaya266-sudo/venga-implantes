<?php

namespace Tests\Feature\Filament;

use App\Enums\BookingChannel;
use App\Enums\MagicLinkPurpose;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Enums\PatientRelationship;
use App\Filament\Resources\WhatsappMessages\Pages\ListWhatsappMessages;
use App\Filament\Resources\WhatsappMessages\WhatsappMessageResource;
use App\Livewire\WhatsappSentQuestion;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\MagicLink;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Treatment;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Booking\AppointmentService;
use App\Services\WhatsApp\WhatsAppOutbox;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\AnswersWhatsAppQuestion;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Un solo recordatorio por familia: cuando varios de un mismo celular tienen cita el mismo día, recepción envía un
 * solo mensaje con las citas de todos, y su enlace abre Mi cuenta, donde se confirma cada una.
 */
class FamilyReminderTest extends TestCase
{
    use AnswersWhatsAppQuestion, CreatesAgenda, LazilyRefreshDatabase;

    private Treatment $cleaning;

    private Treatment $rootCanal;

    private Doctor $doctor;

    private Account $family;

    private User $reception;

    protected function setUp(): void
    {
        parent::setUp();

        // Las citas se agendan la semana anterior: las del mismo día del recordatorio ya tienen su aviso.
        $this->travelTo(CarbonImmutable::parse('2026-10-26 10:00', 'America/Lima'));
        Setting::set('clinic.name', 'Consultorio Sonrisa');
        Setting::set('clinic.address', 'Av. Larco 345');
        $this->cleaning = Treatment::factory()->create(['name' => 'Limpieza dental', 'before_instructions' => 'Ven con los dientes cepillados.']);
        $this->rootCanal = Treatment::factory()->create(['name' => 'Endodoncia', 'before_instructions' => 'Ven habiendo comido.']);
        $this->doctor = $this->doctorOffering($this->cleaning, $this->rootCanal);
        $this->family = Account::factory()->create(['phone' => '+51987654321']);
        $this->reception = User::factory()->reception()->create();
        $this->actingAs($this->reception);
    }

    /** La cita de alguien de la familia, agendada por recepción (el martes 3 de noviembre si no se dice el día). */
    private function familyAppointment(string $name, PatientRelationship $relationship, string $time, Treatment $treatment, string $day = '2026-11-03'): Appointment
    {
        [$firstName, $lastName] = explode(' ', $name);
        $patient = $relationship === PatientRelationship::Self
            ? Patient::factory()->for($this->family)->create(['first_name' => $firstName, 'last_name' => $lastName])
            : Patient::factory()->dependentOf($this->family, $relationship)->create(['first_name' => $firstName, 'last_name' => $lastName]);

        return Appointment::factory()->for($patient)->for($this->doctor)->for($treatment)->at("{$day} {$time}")->create(['booked_via' => BookingChannel::Reception]);
    }

    /** Lo que hace la tarea del día anterior a las citas, desde las 9:00. */
    private function prepareReminders(string $at = '2026-11-02 09:05'): void
    {
        $this->travelTo(CarbonImmutable::parse($at, 'America/Lima'));
        $this->artisan('citas:preparar-recordatorios')->assertSuccessful();
    }

    private function reminderOf(Appointment $appointment): WhatsappMessage
    {
        return WhatsappMessage::query()->where('appointment_id', $appointment->getKey())->where('template_key', MessageTemplateKey::Reminder)->sole();
    }

    public function test_a_family_with_several_appointments_that_day_gets_one_reminder_with_all_of_them(): void
    {
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $rosa = $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);
        $mateo = $this->familyAppointment('Mateo Rojas', PatientRelationship::Child, '16:00', $this->cleaning);
        $otherFamily = Appointment::factory()->for($this->doctor)->for($this->cleaning)->at('2026-11-03 10:00')->create(['booked_via' => BookingChannel::Reception]);

        $this->prepareReminders();

        // Cada cita tiene su recordatorio, pero en Por enviar la familia es un solo aviso: el de su primera cita.
        $first = $this->reminderOf($maria);
        Livewire::test(ListWhatsappMessages::class)
            ->assertCanSeeTableRecords([$first, $this->reminderOf($otherFamily)])
            ->assertCanNotSeeTableRecords([$this->reminderOf($rosa), $this->reminderOf($mateo)])
            ->assertTableColumnFormattedStateSet('template_key', 'Recordatorio de la familia', $first)
            ->assertTableColumnFormattedStateSet('phone', 'María, Rosa y Mateo', $first)
            ->assertTableColumnHasDescription('appointment.starts_at', '3 citas: 09:30, 11:00 y 16:00', $first)
            ->assertTableColumnFormattedStateSet('template_key', 'Recordatorio de la cita', $this->reminderOf($otherFamily));
        $this->assertSame('2', WhatsappMessageResource::getNavigationBadge());

        // Las mismas indicaciones van una vez, con quienes las necesitan.
        $this->assertSame(
            "Hola, te recordamos las citas de María, Rosa y Mateo de mañana martes 3 de noviembre en Consultorio Sonrisa:\n"
            ."• María: limpieza dental a las 9:30\u{00A0}a.\u{00A0}m.\n"
            ."• Rosa: endodoncia a las 11:00\u{00A0}a.\u{00A0}m.\n"
            ."• Mateo: limpieza dental a las 4:00\u{00A0}p.\u{00A0}m.\n"
            ."Todas con {$this->doctor->name}.\n"
            .WhatsAppOutbox::whereWeAre()."\n"
            ."Antes de venir:\n"
            ."• María y Mateo: Ven con los dientes cepillados.\n"
            ."• Rosa: Ven habiendo comido.\n\n"
            ."Confirma cada cita aquí:\n{enlace}",
            app(WhatsAppOutbox::class)->draft($first),
        );
    }

    public function test_with_two_doctors_each_appointment_says_who_attends_it(): void
    {
        $otherDoctor = $this->doctorOffering($this->cleaning);
        $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $mateo = $this->familyAppointment('Mateo Rojas', PatientRelationship::Child, '10:00', $this->cleaning);
        $mateo->update(['doctor_id' => $otherDoctor->getKey()]);

        $this->prepareReminders();

        $draft = app(WhatsAppOutbox::class)->draft(WhatsappMessage::query()->due()->sole());
        $this->assertStringContainsString("• María: limpieza dental a las 9:30\u{00A0}a.\u{00A0}m. con {$this->doctor->name}\n• Mateo: limpieza dental a las 10:00\u{00A0}a.\u{00A0}m. con {$otherDoctor->name}\n", $draft);
        $this->assertStringNotContainsString('Todas con', $draft);
    }

    public function test_sending_it_opens_my_account_and_counts_as_the_reminder_of_every_appointment(): void
    {
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);
        $this->prepareReminders();
        $first = $this->reminderOf($maria);

        $list = Livewire::test(ListWhatsappMessages::class)
            ->mountAction(TestAction::make('sendWhatsApp')->table($first))
            ->assertMountedActionModalSee(['WhatsApp para María Quispe y Rosa Huamán', 'Un solo mensaje con las citas de todos, al 987 654 321.'])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertDispatched(WhatsappSentQuestion::OPENED, message: $first->id);

        // El enlace es el de Mi cuenta, donde cada uno confirma su cita; no el de una sola cita.
        $link = MagicLink::query()->sole();
        $this->assertSame([MagicLinkPurpose::Access, null], [$link->purpose, $link->appointment_id]);

        $this->answerWhatsApp($list);
        Notification::assertNotified('Aviso para María Quispe y Rosa Huamán enviado');

        // Enviado una vez, para las dos citas: ninguna queda por enviar y en Enviados es un mensaje.
        $reminders = WhatsappMessage::query()->where('template_key', MessageTemplateKey::Reminder)->get();
        $this->assertSame([MessageStatus::Sent], $reminders->pluck('status')->unique()->values()->all());
        $this->assertSame(0, WhatsappMessage::query()->due()->count());
        $list->set('activeTab', 'sent')
            ->assertCanSeeTableRecords([$first])
            ->assertCountTableRecords(1)
            ->assertTableColumnFormattedStateSet('template_key', 'Recordatorio de la familia', $first)
            // Si al final no salió, no salió para ninguno: vuelven los dos a Por enviar, otra vez como uno.
            ->callAction(TestAction::make('notSent')->table($first));

        $this->assertSame([MessageStatus::Pending], WhatsappMessage::query()->pluck('status')->unique()->values()->all());
        $this->assertSame([$first->id], WhatsappMessage::query()->due()->pluck('id')->all());
    }

    public function test_discarding_it_discards_the_reminder_of_every_appointment(): void
    {
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);
        $this->prepareReminders();

        Livewire::test(ListWhatsappMessages::class)
            ->callAction(TestAction::make('discard')->table($this->reminderOf($maria)));

        $this->assertSame([MessageStatus::Cancelled], WhatsappMessage::query()->pluck('status')->unique()->values()->all());
    }

    public function test_a_cancelled_appointment_leaves_the_message_with_the_others_and_one_left_is_a_normal_reminder(): void
    {
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $rosa = $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);
        $mateo = $this->familyAppointment('Mateo Rojas', PatientRelationship::Child, '16:00', $this->cleaning);
        $this->prepareReminders();
        $outbox = app(WhatsAppOutbox::class);

        app(AppointmentService::class)->cancelByStaff($maria, $this->reception, notifyPatient: false);

        Livewire::test(ListWhatsappMessages::class)
            ->assertCanSeeTableRecords([$this->reminderOf($rosa)])
            ->assertCountTableRecords(1)
            ->assertTableColumnFormattedStateSet('phone', 'Rosa y Mateo', $this->reminderOf($rosa));
        $this->assertStringStartsWith('Hola, te recordamos las citas de Rosa y Mateo de mañana martes 3 de noviembre', $outbox->draft($this->reminderOf($rosa)));

        app(AppointmentService::class)->cancelByStaff($rosa, $this->reception, notifyPatient: false);

        $alone = $this->reminderOf($mateo);
        $this->assertSame('Recordatorio de la cita', $outbox->label($alone));
        $this->assertStringStartsWith('Hola Mateo, te recordamos tu cita de limpieza dental de mañana martes 3 de noviembre', $outbox->draft($alone));
    }

    public function test_someone_waiting_to_be_recognized_on_that_phone_gets_their_own_reminder(): void
    {
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $rosa = $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);
        // Reservó en la web con este celular sin entrar desde el de la familia, y nadie la confirmó.
        $newcomer = Patient::factory()->dependentOf($this->family, PatientRelationship::Other)->create(['first_name' => 'Jorge', 'last_name' => 'Salas']);
        $booking = Appointment::factory()->for($newcomer)->for($this->doctor)->for($this->cleaning)->at('2026-11-03 12:00')->create();

        $this->prepareReminders();

        // Su recordatorio va aparte, con el enlace de su cita: el dueño del número dice si la reconoce.
        $this->assertNull($this->reminderOf($booking)->family_key);
        Livewire::test(ListWhatsappMessages::class)
            ->assertCanSeeTableRecords([$this->reminderOf($maria), $this->reminderOf($booking)])
            ->assertCanNotSeeTableRecords([$this->reminderOf($rosa)])
            ->assertTableColumnFormattedStateSet('phone', 'María y Rosa', $this->reminderOf($maria))
            ->assertTableColumnFormattedStateSet('phone', 'Jorge Salas', $this->reminderOf($booking));
    }

    public function test_an_appointment_moved_to_the_day_of_another_one_of_the_family_joins_its_reminder(): void
    {
        // Una cita excepcional el domingo y otra el lunes: el sábado se preparan los recordatorios de los dos días.
        $maria = $this->familyAppointment('María Quispe', PatientRelationship::Self, '10:00', $this->cleaning, day: '2026-11-08');
        $rosa = $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal, day: '2026-11-09');
        $this->prepareReminders('2026-11-07 09:05');
        $this->assertSame(2, WhatsappMessage::query()->due()->count());

        // Recepción pasa la de María al lunes, ya acordado con ella: su recordatorio, que sigue por enviar, ahora sale
        // con el de Rosa.
        app(AppointmentService::class)->rescheduleByStaff($maria, CarbonImmutable::parse('2026-11-09 09:00', 'America/Lima'), $this->reception, agreed: true);

        $first = WhatsappMessage::query()->due()->sole();
        $this->assertTrue($first->is($this->reminderOf($maria)));
        $this->assertSame($this->reminderOf($rosa)->family_key, $first->family_key);
        $this->assertStringStartsWith('Hola, te recordamos las citas de María y Rosa del lunes 9 de noviembre', app(WhatsAppOutbox::class)->draft($first));
    }

    public function test_with_the_whatsapp_api_each_reminder_still_goes_on_its_own(): void
    {
        config(['consultorio.whatsapp.driver' => 'cloud_api']);
        $this->familyAppointment('María Quispe', PatientRelationship::Self, '09:30', $this->cleaning);
        $this->familyAppointment('Rosa Huamán', PatientRelationship::Parent, '11:00', $this->rootCanal);

        $this->prepareReminders();

        $this->assertSame([null, null], WhatsappMessage::query()->pluck('family_key')->all());
        $this->assertSame(2, WhatsappMessage::query()->due()->count());
    }
}
