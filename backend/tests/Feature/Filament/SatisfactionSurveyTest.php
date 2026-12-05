<?php

namespace Tests\Feature\Filament;

use App\Enums\AppointmentStatus;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Filament\Pages\Settings;
use App\Filament\Pages\SurveyReport;
use App\Filament\Widgets\Reports\SurveyAnswers;
use App\Filament\Widgets\Reports\SurveyScoresOverview;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SatisfactionSurvey;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Dashboard\FollowUps;
use App\Services\Patients\SatisfactionSurveys;
use App\Services\WhatsApp\WhatsAppOutbox;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * La encuesta de una pregunta: al día siguiente de la atención, «del 0 al 10, ¿nos recomendarías?» por WhatsApp. Una
 * por celular y no más de una cada 90 días. En Reportes › Encuesta, la nota por doctor y por mes, y las notas bajas
 * primero hasta que alguien anota que llamó. No decide a quién se le pide la opinión en Google.
 */
class SatisfactionSurveyTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private function attended(Patient $patient, string $at, Doctor $doctor): Appointment
    {
        return Appointment::factory()->for($patient)->for($doctor)->at($at)->create(['status' => AppointmentStatus::Completed]);
    }

    public function test_the_day_after_each_phone_gets_one_question_and_not_again_for_three_months(): void
    {
        $this->freezeMonday();
        Setting::set('surveys.enabled', true);
        Setting::set('clinic.name', 'Clínica Sonrisa');
        $doctor = Doctor::factory()->create();
        // Rosa y su hijo se atendieron el sábado: una sola pregunta a su celular, sobre la primera atención.
        $rosa = Patient::factory()->create(['first_name' => 'Rosa']);
        $this->attended(Patient::factory()->dependentOf($rosa->account)->create(), '2026-10-31 10:30', $doctor);
        $rosaVisit = $this->attended($rosa, '2026-10-31 10:00', $doctor);
        // Luis vino el viernes: con la laptop apagada el fin de semana, igual se le pregunta el lunes.
        $luis = Patient::factory()->create();
        $this->attended($luis, '2026-10-30 16:00', $doctor);
        // A Ana se le preguntó en julio: ya pasaron más de 90 días.
        $ana = Patient::factory()->create();
        SatisfactionSurvey::factory()->for($ana)->create(['created_at' => '2026-07-30 09:00']);
        $this->attended($ana, '2026-10-31 12:00', $doctor);
        // A nadie más: faltó, vino hace más de tres días, se atendió hoy (se le pregunta mañana) o se le preguntó en septiembre.
        Appointment::factory()->for($doctor)->at('2026-10-31 11:00')->create(['status' => AppointmentStatus::NoShow]);
        $this->attended(Patient::factory()->create(), '2026-10-29 10:00', $doctor);
        $this->attended(Patient::factory()->create(), '2026-11-02 07:00', $doctor);
        $askedInSeptember = Patient::factory()->create();
        SatisfactionSurvey::factory()->for($askedInSeptember)->create(['created_at' => '2026-09-03 09:00']);
        $this->attended($askedInSeptember, '2026-10-31 12:30', $doctor);

        $this->artisan('encuestas:preparar')->expectsOutput('Encuestas preparadas: 3')->assertSuccessful();
        $this->artisan('encuestas:preparar')->expectsOutput('Encuestas preparadas: 0')->assertSuccessful();

        $prepared = SatisfactionSurvey::query()->whereNotNull('whatsapp_message_id')->orderBy('id')->get();
        $this->assertSame([$luis->id, $rosa->id, $ana->id], $prepared->pluck('patient_id')->all());
        $survey = $prepared[1];
        $this->assertSame([$rosaVisit->id, $doctor->id, '2026-10-31'], [$survey->appointment_id, $survey->doctor_id, $survey->visited_on->toDateString()]);
        $message = WhatsappMessage::query()->findOrFail($survey->whatsapp_message_id);
        $this->assertSame([MessageTemplateKey::SatisfactionSurvey, MessageStatus::Pending, $rosa->account_id, $rosa->id], [$message->template_key, $message->status, $message->account_id, $message->patient_id]);
        $this->assertSame(
            "Hola Rosa, gracias por venir a Clínica Sonrisa. Una sola pregunta: del 0 al 10, ¿qué tan probable es que nos recomiendes a un familiar o amigo?\n\nResponde con un toque aquí:\n".route('patient.survey', $survey->token),
            app(WhatsAppOutbox::class)->render($message),
        );
    }

    public function test_while_it_is_off_nothing_is_prepared_and_the_report_says_where_to_turn_it_on(): void
    {
        $this->freezeMonday();
        Setting::set('surveys.enabled', false);
        $this->attended(Patient::factory()->create(), '2026-10-31 10:00', Doctor::factory()->create());
        $this->actingAs(User::factory()->admin()->create());

        $this->artisan('encuestas:preparar')->expectsOutput('Encuestas preparadas: 0')->assertSuccessful();

        $this->assertSame(0, SatisfactionSurvey::count());
        $this->assertSame(0, WhatsappMessage::count());
        Livewire::test(SurveyScoresOverview::class, ['pageFilters' => ['period' => 'month']])
            ->assertSee('La encuesta está apagada: no se está enviando.')
            ->assertSeeHtml('href="'.e(Settings::getUrl(['tab' => Settings::NOTICES_TAB])).'"');
    }

    public function test_the_admin_turns_it_on_in_ajustes_and_it_is_prepared_from_the_hour_of_the_reminders(): void
    {
        $this->freezeMonday();
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Settings::class)
            ->fillForm(['surveys' => ['enabled' => true]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(SatisfactionSurveys::isOn());
        $this->artisan('schedule:list')->assertSuccessful();
        $prepare = collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_contains((string) $event->command, 'encuestas:preparar'));
        // Lunes 8:00: todavía no son las 9:00 de los recordatorios.
        $this->assertFalse($prepare->filtersPass($this->app));
        $this->travelTo('2026-11-02 09:05');
        $this->assertTrue($prepare->filtersPass($this->app));
    }

    public function test_the_report_shows_the_score_of_the_period_by_doctor_and_by_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Lima'));
        Setting::set('surveys.enabled', true);
        $torres = Doctor::factory()->create(['name' => 'Dra. Ana Torres']);
        $ramos = Doctor::factory()->create(['name' => 'Dr. Luis Ramos']);
        foreach ([10, 9, 4, null] as $score) {
            $this->survey($torres, '2026-11-10', $score);
        }
        foreach ([8, 10] as $score) {
            $this->survey($ramos, '2026-11-12', $score);
        }
        $this->survey($torres, '2026-10-15', 6);
        $this->survey($ramos, '2026-10-16', null);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(SurveyReport::getUrl())->assertOk()->assertSee('Encuesta');
        Livewire::test(SurveyScoresOverview::class, ['pageFilters' => ['period' => 'month']])
            ->assertDontSee('La encuesta está apagada')
            ->assertSeeInOrder(['Respondieron', '5 de 6', 'Nota promedio', '8.2', 'Nos recomiendan (9 o 10)', '60 %', 'No nos recomendarían (6 o menos)', '20 %'])
            // El doctor con más respuestas primero.
            ->assertSeeInOrder(['Dra. Ana Torres', '3 de 4', '7.7', '67 %', '33 %', 'Dr. Luis Ramos', '2 de 2', '9.0', '50 %', '0 %'])
            ->assertSeeInOrder(['Noviembre 2026', '5 de 6', '8.2', '60 %', '20 %', 'Octubre 2026', '1 de 2', '6.0', '0 %', '100 %']);
    }

    public function test_low_scores_nobody_called_come_first_and_the_admin_writes_down_the_call(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Lima'));
        $doctor = Doctor::factory()->create();
        $admin = User::factory()->admin()->create(['name' => 'Elena Ríos']);
        // Rosa puso 3 en octubre y nadie la llamó: sale arriba aunque el período sea noviembre.
        $rosa = $this->survey($doctor, '2026-10-20', 3, 'Rosa Quispe', 'Me dolió y nadie me explicó.', '2026-10-21 09:00');
        $this->survey($doctor, '2026-11-12', 10, 'Luis Mamani', answeredAt: '2026-11-13 10:00');
        $ana = $this->survey($doctor, '2026-11-10', 5, 'Ana Flores', answeredAt: '2026-11-11 10:00');
        $ana->update(['called_at' => '2026-11-12 16:00', 'called_by_user_id' => $admin->id, 'call_note' => 'Esperó mucho; le dimos la primera hora.']);
        // Pedro no respondió.
        $this->survey($doctor, '2026-11-12', null, 'Pedro Huamán');
        $this->actingAs($admin);

        $answers = Livewire::test(SurveyAnswers::class, ['pageFilters' => ['period' => 'month']])
            ->assertSeeInOrder(['Rosa Quispe', '3 de 10', 'Me dolió y nadie me explicó.', 'Por llamar', 'Luis Mamani', '10 de 10', 'Ana Flores', '5 de 10', 'Llamó Elena Ríos el 12/11', 'Esperó mucho; le dimos la primera hora.'])
            ->assertDontSee('Pedro Huamán')
            ->assertActionHidden(TestAction::make('called')->table($ana))
            ->callAction(TestAction::make('called')->table($rosa), data: ['note' => 'Le dolía al masticar; viene el jueves.'])
            ->assertNotified('Llamada anotada');

        $rosa->refresh();
        $this->assertSame(['2026-11-20 10:00', $admin->id, 'Le dolía al masticar; viene el jueves.'], [$rosa->called_at->format('Y-m-d H:i'), $rosa->called_by_user_id, $rosa->call_note]);
        // Ya llamada, la de octubre vuelve a su lugar: fuera de noviembre.
        $answers->assertDontSee('Rosa Quispe');
    }

    public function test_reception_does_not_see_the_report_and_a_doctor_sees_only_their_answers_without_noting_calls(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Lima'));
        $torres = Doctor::factory()->create(['name' => 'Dra. Ana Torres']);
        $ramos = Doctor::factory()->create(['name' => 'Dr. Luis Ramos']);
        $own = $this->survey($torres, '2026-11-10', 4, 'Rosa Quispe');
        $this->survey($ramos, '2026-11-10', 2, 'Luis Mamani');
        Setting::set('reports.doctors_see_own', true);

        $this->actingAs(User::factory()->reception()->create())->get(SurveyReport::getUrl())->assertForbidden();

        $this->actingAs($torres->user)->get(SurveyReport::getUrl())->assertOk();
        // Aunque pida las de otro doctor, ve las suyas; la llamada la anota quien administra.
        Livewire::test(SurveyAnswers::class, ['pageFilters' => ['period' => 'month', 'doctor' => $ramos->id]])
            ->assertSee('Rosa Quispe')
            ->assertDontSee('Luis Mamani')
            ->assertActionHidden(TestAction::make('called')->table($own));
    }

    public function test_a_low_score_does_not_change_who_is_asked_for_a_google_review(): void
    {
        $this->freezeMonday();
        Setting::set('clinic.reviews_url', 'https://g.page/r/clinica/review');
        $doctor = Doctor::factory()->create();
        $rosa = Patient::factory()->create(['first_name' => 'Rosa']);
        $this->attended($rosa, '2026-09-14 10:00', $doctor);
        SatisfactionSurvey::factory()->for($rosa)->for($doctor)->answered(2, 'Esperé una hora.')->create(['visited_on' => '2026-09-14']);
        // Hoy volvió: viene seguido, está al día y no faltó. Su nota baja no la saca de la lista (Google prohíbe
        // pedirle la opinión solo a los contentos).
        $this->attended($rosa, '2026-11-02 07:00', $doctor);

        $candidates = app(FollowUps::class)->reviewCandidates();

        $this->assertSame([$rosa->id], $candidates->modelKeys());
    }

    /** Una encuesta de la atención de ese día con ese doctor; con nota, respondida. */
    private function survey(Doctor $doctor, string $visitedOn, ?int $score, ?string $name = null, ?string $comment = null, ?string $answeredAt = null): SatisfactionSurvey
    {
        [$firstName, $lastName] = $name ? explode(' ', $name, 2) : [fake()->firstName(), fake()->lastName()];
        $survey = SatisfactionSurvey::factory()
            ->for(Patient::factory()->create(['first_name' => $firstName, 'last_name' => $lastName]))
            ->for($doctor);

        return ($score === null ? $survey : $survey->answered($score, $comment))
            ->create(['visited_on' => $visitedOn] + ($answeredAt ? ['answered_at' => $answeredAt] : []));
    }
}
