<?php

namespace Tests\Feature\Http\Controllers\Site;

use App\Enums\MagicLinkPurpose;
use App\Enums\TreatmentPlanStatus;
use App\Http\Controllers\Site\SpaController;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RememberedDevice;
use App\Models\Review;
use App\Models\SatisfactionSurvey;
use App\Models\Setting;
use App\Models\SmileCase;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Services\Access\DeviceService;
use App\Services\Access\MagicLinkService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite as ViteFacade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class SpaControllerTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    /**
     * Lo que Laravel deja escrito en el documento para el frontend: las respuestas de la API, por su dirección.
     *
     * @return array<string, array{status: int, body: mixed}>
     */
    private function preloaded(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('#<script id="preload" type="application/json">(.*?)</script>#s', $response->getContent(), $found));

        return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** Un celular recordado de la cuenta, como el que deja el enlace de WhatsApp. */
    private function rememberDevice(Account $account): void
    {
        RememberedDevice::create(['account_id' => $account->id, 'token_hash' => hash('sha256', 'este-celular'), 'expires_at' => now()->addMonth(), 'verified_at' => now()]);
        $this->withCookie(DeviceService::COOKIE, 'este-celular');
    }

    public function test_a_page_opens_with_what_google_reads_and_the_data_the_frontend_would_ask_the_api_for(): void
    {
        Setting::set('clinic.name', 'Clínica Vega');
        Setting::set('clinic.district', 'Juliaca');
        Treatment::factory()->create(['name' => 'Limpieza dental', 'slug' => 'limpieza', 'summary' => 'Deja tus dientes sin sarro.', 'price_from' => 120, 'show_price' => true]);

        $response = $this->get(route('site.treatment', 'limpieza'));

        $response->assertOk()
            ->assertSee('<title>Limpieza dental en Juliaca · Clínica Vega</title>', false)
            ->assertSee('<meta name="description" content="Limpieza dental en Juliaca. Deja tus dientes sin sarro. Precio referencial: desde S/ 120. Reserva en línea en Clínica Vega. Te confirmamos por WhatsApp.">', false)
            ->assertSee('<link rel="canonical" href="'.route('site.treatment', 'limpieza').'">', false)
            ->assertSee('<meta property="og:title" content="Limpieza dental en Juliaca">', false)
            ->assertSee('<script type="application/ld+json">{"@context":"https://schema.org","@type":"BreadcrumbList"', false)
            ->assertDontSee('name="robots"', false)
            // La página la pinta el frontend dentro de #app, en lugar del texto simple que trae (SpaPlainTextTest).
            ->assertSee('<div id="app"><div class="plain-page">', false);

        $preloaded = $this->preloaded($response);
        $this->assertSame(['/api/v1/site', '/api/v1/treatments/limpieza'], array_keys($preloaded));
        $this->assertSame('Clínica Vega', $preloaded['/api/v1/site']['body']['data']['clinic']['name']);
        // Lo mismo que respondería la API: el frontend no tiene que pedirlo otra vez.
        $this->assertSame(
            ['status' => 200, 'body' => $this->getJson(route('api.v1.treatments.show', 'limpieza'))->json()],
            $preloaded['/api/v1/treatments/limpieza'],
        );
    }

    public function test_every_page_google_can_show_says_whose_it_is_and_how_to_call_even_without_javascript(): void
    {
        Setting::set('clinic.name', 'Clínica Vega');
        Setting::set('clinic.address', 'Jr. Apurímac 648');
        Setting::set('clinic.district', 'Juliaca');
        Setting::set('clinic.whatsapp', '918 874 568');
        Treatment::factory()->create(['slug' => 'limpieza']);

        foreach (['site.team', 'site.treatments', 'site.faq', 'site.privacy', 'site.booking', 'site.home', 'site.contact'] as $page) {
            $clinics = $this->clinicsForGoogle($this->get(route($page))->assertOk());

            // Una sola vez, y el mismo consultorio en todas: el teléfono con el código del país.
            $this->assertCount(1, $clinics, $page);
            $this->assertSame(url('/').'#consultorio', $clinics[0]['@id'], $page);
            $this->assertSame('+51 918 874 568', $clinics[0]['telephone'], $page);
            $this->assertSame('Jr. Apurímac 648', $clinics[0]['address']['streetAddress'], $page);
        }
        $this->assertCount(1, $this->clinicsForGoogle($this->get(route('site.treatment', 'limpieza'))));

        // Lo que Google no muestra no lo necesita.
        $this->assertSame([], $this->clinicsForGoogle($this->get(route('site.account'))));

        $this->get(route('site.team'))
            ->assertSee('También puedes llamarnos al <a href="tel:+51918874568">+51 918 874 568</a>.', false)
            ->assertSee('Nos encuentras en Jr. Apurímac 648, Juliaca.', false);
    }

    /** @return list<array<string, mixed>> Los datos del consultorio (Dentist) que el documento le da a Google. */
    private function clinicsForGoogle(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $found);

        return collect($found[1])
            ->map(fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            ->filter(fn (array $data): bool => $data['@type'] === 'Dentist')
            ->values()
            ->all();
    }

    /**
     * La ruta de cada página de la web y el recurso de la API con que abre.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pages(): array
    {
        return [
            'inicio' => ['site.home', '/api/v1/home'],
            'servicios' => ['site.treatments', '/api/v1/treatments'],
            'promociones' => ['site.promotions', '/api/v1/promotions'],
            'equipo' => ['site.team', '/api/v1/team'],
            'antes y después' => ['site.cases', '/api/v1/cases'],
            'opiniones' => ['site.reviews', '/api/v1/reviews'],
            'preguntas frecuentes' => ['site.faq', '/api/v1/faqs'],
            'contacto' => ['site.contact', '/api/v1/pages/contact'],
            'privacidad' => ['site.privacy', '/api/v1/pages/privacy'],
            'reservar' => ['site.booking', '/api/v1/booking/options'],
            'mi cuenta' => ['site.account', '/api/v1/account'],
        ];
    }

    #[DataProvider('pages')]
    public function test_each_page_of_the_web_opens_with_its_data(string $route, string $resource): void
    {
        // Antes y después y Opiniones existen solo con algo publicado.
        SmileCase::factory()->create();
        Review::factory()->create();

        $response = $this->get(route($route));

        $response->assertOk();
        $preloaded = $this->preloaded($response);
        $this->assertSame(['/api/v1/site', $resource], array_keys($preloaded));
        $this->assertSame(200, $preloaded[$resource]['status']);
        $this->assertArrayHasKey('data', $preloaded[$resource]['body']);
    }

    /** La compilación del frontend (public/app/manifest.json) en la que está el código de la página del equipo. */
    private function buildWithTheTeamPage(): void
    {
        ViteFacade::swap(new class extends Vite
        {
            public function __invoke($entrypoints, $buildDirectory = null)
            {
                return new HtmlString('');
            }

            public function asset($asset, $buildDirectory = null)
            {
                if ($asset !== 'src/pages/TeamPage.tsx' || $buildDirectory !== 'app') {
                    throw new ViteException("Unable to locate file in Vite manifest: {$asset}.");
                }

                return 'http://localhost/app/assets/TeamPage-abc123.js';
            }
        });
    }

    public function test_a_page_whose_code_comes_apart_asks_for_it_with_the_document(): void
    {
        $this->buildWithTheTeamPage();

        $this->get(route('site.team'))
            ->assertOk()
            ->assertSee('<link rel="modulepreload" as="script" href="http://localhost/app/assets/TeamPage-abc123.js">', false);
        // El inicio viene en el archivo principal.
        $this->get(route('site.home'))->assertOk()->assertDontSee('modulepreload', false);
    }

    public function test_a_page_whose_code_is_missing_from_the_build_opens_anyway(): void
    {
        $this->buildWithTheTeamPage();

        $this->get(route('site.faq'))->assertOk()->assertDontSee('modulepreload', false);
    }

    public function test_each_page_but_the_home_page_asks_for_the_code_the_frontend_brings_apart_for_it(): void
    {
        $router = (string) file_get_contents(base_path('../frontend/src/app/router.tsx'));
        $pages = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route): bool => $route->getControllerClass() === SpaController::class)
            ->map(fn (RouteDefinition $route): ?string => $route->getName())
            ->reject(fn (?string $name): bool => $name === 'site.home');

        $this->assertEqualsCanonicalizing($pages->values()->all(), array_keys(SpaController::MODULES));

        foreach (SpaController::MODULES as $page => $module) {
            $this->assertFileExists(base_path('../frontend/'.$module));
            $this->assertStringContainsString("import('@/".Str::between($module, 'src/', '.tsx')."')", $router, "{$page}: frontend/src/app/router.tsx no la baja aparte.");
        }
    }

    public function test_what_the_address_asks_for_reaches_the_data_of_the_page(): void
    {
        $treatment = Treatment::factory()->create(['slug' => 'limpieza']);
        $this->doctorOffering($treatment);

        $response = $this->get(route('site.booking', ['tratamiento' => 'limpieza', 'origen' => 'instagram', 'utm_source' => 'anuncio']));

        $response->assertOk();
        $preloaded = $this->preloaded($response);
        // Solo viaja lo que la página entiende: lo demás de la dirección no cambia sus datos.
        $this->assertSame(['/api/v1/site', '/api/v1/booking/options?origen=instagram&tratamiento=limpieza'], array_keys($preloaded));
        $this->assertSame($treatment->id, $preloaded['/api/v1/booking/options?origen=instagram&tratamiento=limpieza']['body']['data']['initial_treatment_id']);
    }

    public function test_cases_and_reviews_with_nothing_published_answer_404_and_stay_out_of_google(): void
    {
        SmileCase::factory()->create(['is_published' => false]);
        Review::factory()->create(['is_published' => false]);

        foreach (['site.cases' => '/api/v1/cases', 'site.reviews' => '/api/v1/reviews'] as $route => $resource) {
            $response = $this->get(route($route));

            $response->assertNotFound()
                ->assertSee('<title>No encontramos esta página · ', false)
                ->assertSee('<meta name="robots" content="noindex">', false);
            $this->assertSame(404, $this->preloaded($response)[$resource]['status']);
        }
    }

    public function test_a_treatment_that_is_not_public_answers_404_and_stays_out_of_google(): void
    {
        Treatment::factory()->create(['slug' => 'interno', 'is_public' => false]);

        $response = $this->get(route('site.treatment', 'interno'));

        $response->assertNotFound()
            ->assertSee('<title>No encontramos esta página · ', false)
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('rel="canonical"', false);
        // El frontend recibe el mismo 404 que le daría la API y muestra la página del error.
        $this->assertSame(404, $this->preloaded($response)['/api/v1/treatments/interno']['status']);
    }

    public function test_a_promotion_that_ended_answers_404_and_carries_the_current_ones(): void
    {
        Campaign::query()->create(['name' => 'Limpieza de verano', 'slug' => 'limpieza-verano', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        Campaign::query()->create(['name' => 'Blanqueamiento de invierno', 'slug' => 'blanqueamiento-invierno', 'starts_at' => now()->subMonths(3), 'ends_at' => now()->subMonth()]);

        $response = $this->get(route('site.promotion', 'blanqueamiento-invierno'));

        $response->assertNotFound()->assertSee('<title>Promoción terminada · ', false);
        $ended = $this->preloaded($response)['/api/v1/promotions/blanqueamiento-invierno'];
        $this->assertSame(404, $ended['status']);
        $this->assertSame('Blanqueamiento de invierno', $ended['body']['data']['ended']);
        $this->assertSame(['limpieza-verano'], array_column($ended['body']['data']['campaigns'], 'slug'));
    }

    public function test_my_account_opens_with_the_family_of_the_remembered_device_and_stays_out_of_google(): void
    {
        $account = Account::factory()->verified()->create();
        Patient::factory()->for($account)->create(['first_name' => 'Rosa']);
        $this->rememberDevice($account);

        $response = $this->get(route('site.account'));

        $response->assertOk()
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('rel="canonical"', false);
        $page = $this->preloaded($response)['/api/v1/account']['body']['data'];
        $this->assertFalse($page['guest']);
        $this->assertSame('Rosa', $page['holder']['first_name']);
    }

    public function test_a_device_that_is_not_remembered_opens_my_account_as_a_guest(): void
    {
        $response = $this->get(route('site.account'));

        $response->assertOk();
        $this->assertSame(['guest' => true], $this->preloaded($response)['/api/v1/account']['body']['data']);
    }

    public function test_changing_an_appointment_of_another_family_answers_403_and_one_that_does_not_exist_404(): void
    {
        $account = Account::factory()->verified()->create();
        Patient::factory()->for($account)->create();
        $this->rememberDevice($account);
        $appointment = Appointment::factory()->at('2026-11-04 10:00')->create();

        $forbidden = $this->get(route('site.account.change', $appointment));
        $missing = $this->get(route('site.account.change', $appointment->id + 1));

        $forbidden->assertForbidden()->assertSee('<title>No puedes ver esta página · ', false);
        $this->assertSame(403, $this->preloaded($forbidden)["/api/v1/account/appointments/{$appointment->id}/change"]['status']);
        $missing->assertNotFound()->assertSee('<title>No encontramos esta página · ', false);
    }

    public function test_the_whatsapp_link_opens_with_its_appointment_and_one_that_is_no_longer_valid_says_so_without_an_error(): void
    {
        $appointment = Appointment::factory()->at('2026-11-04 10:00')->create();
        $token = basename(app(MagicLinkService::class)->issue($appointment->patient->account, MagicLinkPurpose::Appointment, $appointment));
        $unknown = str_repeat('x', 32);

        $valid = $this->get(route('patient.link', $token));
        $expired = $this->get(route('patient.link', $unknown));
        $change = $this->get(route('patient.link.change', $unknown));

        $valid->assertOk()->assertSee('<title>Tu cita · ', false);
        $this->assertSame('appointment', $this->preloaded($valid)["/api/v1/links/{$token}"]['body']['data']['kind']);
        // Un enlace vencido no es un error: la página explica qué pasó y por dónde seguir.
        $expired->assertOk()->assertSee('<title>Enlace vencido · ', false);
        $this->assertSame(['kind' => 'expired'], $this->preloaded($expired)["/api/v1/links/{$unknown}"]['body']['data']);
        // Pero sin cita no hay horario que cambiar.
        $change->assertNotFound();
    }

    public function test_the_budget_link_opens_with_its_budget_without_noting_that_it_was_seen(): void
    {
        $patient = Patient::factory()->create();
        $plan = TreatmentPlan::create(['patient_id' => $patient->id, 'doctor_id' => Doctor::factory()->create()->id, 'status' => TreatmentPlanStatus::Proposed]);
        $plan->items()->create(['description' => 'Limpieza dental', 'unit_price' => 120]);
        $token = basename(app(MagicLinkService::class)->issueForPlan($patient->account, $plan));

        $page = $this->get(route('patient.link', $token));

        $page->assertOk()->assertSee('<title>Tu presupuesto · ', false)->assertSee('<meta name="robots" content="noindex', false);
        $this->assertSame('plan', $this->preloaded($page)["/api/v1/links/{$token}"]['body']['data']['kind']);
        // La vista previa de WhatsApp pide esta misma página: que lo vio lo dice la página al mostrarse en su celular.
        $this->assertNull($plan->fresh()->viewed_at);
        // Y un presupuesto no tiene horario que cambiar.
        $this->get(route('patient.link.change', $token))->assertNotFound();
    }

    public function test_the_survey_link_opens_with_its_question_and_one_that_closed_says_so_without_an_error(): void
    {
        $survey = SatisfactionSurvey::factory()->create();
        $unknown = str_repeat('x', 32);

        $open = $this->get(route('patient.survey', $survey->token));
        $closed = $this->get(route('patient.survey', $unknown));

        $open->assertOk()->assertSee('<title>Una sola pregunta · ', false)->assertSee('<meta name="robots" content="noindex', false);
        $this->assertSame('survey', $this->preloaded($open)["/api/v1/surveys/{$survey->token}"]['body']['data']['kind']);
        $closed->assertOk()->assertSee('<title>Encuesta cerrada · ', false);
        $this->assertSame(['kind' => 'closed'], $this->preloaded($closed)["/api/v1/surveys/{$unknown}"]['body']['data']);
        // Abrir la página tampoco responde nada.
        $this->assertNull($survey->fresh()->answered_at);
    }

    public function test_an_address_that_does_not_exist_opens_the_web_with_the_clinic_data_to_explain_the_error(): void
    {
        $response = $this->get('/esto-no-existe');

        $response->assertNotFound()->assertSee('<div id="app" data-error="404"><div class="plain-page">', false);
        $this->assertSame(['/api/v1/site'], array_keys($this->preloaded($response)));
    }

    public function test_the_pages_of_the_patient_and_the_api_count_their_requests_apart(): void
    {
        // Una pantalla le hace varias peticiones a la API: no le gastan al paciente sus visitas a la página.
        foreach (range(1, 61) as $request) {
            $this->getJson(route('api.v1.account.show'))->assertOk();
        }

        foreach (range(1, 60) as $visit) {
            $this->get(route('site.account'))->assertOk();
        }

        // La visita 61 del minuto se frena, y la web lo explica con su encabezado y su pie.
        $this->get(route('site.account'))
            ->assertTooManyRequests()
            ->assertSee('<title>Demasiados intentos seguidos · ', false)
            ->assertSee('<div id="app" data-error="429"><div class="plain-page">', false);
    }
}
