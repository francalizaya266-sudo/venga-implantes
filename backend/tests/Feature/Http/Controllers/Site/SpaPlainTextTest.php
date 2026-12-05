<?php

namespace Tests\Feature\Http\Controllers\Site;

use App\Enums\DiscountType;
use App\Models\Campaign;
use App\Models\Doctor;
use App\Models\Faq;
use App\Models\Review;
use App\Models\Setting;
use App\Models\SmileCase;
use App\Models\Treatment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * La web sin JavaScript: cada página entrega su contenido en texto simple (servicios, precios, horario, preguntas),
 * que es lo que leen los robots de los asistentes. Dice lo mismo que la página pintada y el diseño lo reemplaza al
 * cargar.
 */
class SpaPlainTextTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
        Setting::set('clinic.name', 'Clínica Vega');
        Setting::set('clinic.address', 'Jr. Apurímac 648');
        Setting::set('clinic.district', 'Juliaca');
        Setting::set('clinic.whatsapp', '918 874 568');
    }

    public function test_the_home_page_says_without_javascript_what_is_done_for_how_much_when_and_where(): void
    {
        Doctor::factory()->withSchedule()->create(['name' => 'Dr. Vega', 'specialty' => 'Cirujano dentista', 'cop_number' => '29668']);
        Treatment::factory()->create(['name' => 'Limpieza dental', 'slug' => 'limpieza', 'summary' => 'Deja tus dientes sin sarro', 'price_from' => 120, 'show_price' => true, 'duration_minutes' => 45]);
        Faq::factory()->create(['question' => '¿Atienden a niños?', 'answer' => 'Sí, desde los 3 años.']);

        $text = $this->text($this->get(route('site.home'))->assertOk());

        $this->assertSeeInText([
            'Clínica Vega',
            // El menú, con enlaces que un robot puede seguir.
            '[/tratamientos] Servicios',
            '[/reservar] Reservar cita',
            'Nuestros servicios',
            '[/tratamientos/limpieza] Limpieza dental',
            'Deja tus dientes sin sarro. 45 min aprox. · 1 sesión. Precio: desde S/ 120.',
            'Quién te atiende',
            'Dr. Vega',
            'Cirujano dentista · COP 29668.',
            'Preguntas frecuentes',
            '¿Atienden a niños?',
            'Sí, desde los 3 años.',
            'Horario y cómo llegar',
            'Jr. Apurímac 648, Juliaca.',
            'Lunes a sábado: 9:00 a. m. – 1:00 p. m. y 3:00 p. m. – 7:00 p. m.',
            '[https://wa.me/51918874568] 918 874 568',
            '[tel:+51918874568] +51 918 874 568',
        ], $text);
    }

    public function test_the_text_follows_the_rules_of_the_page_a_price_that_is_not_shown_is_not_written(): void
    {
        Treatment::factory()->create(['name' => 'Endodoncia', 'slug' => 'endodoncia', 'price_from' => 600, 'show_price' => false]);

        foreach ([route('site.home'), route('site.treatments'), route('site.treatment', 'endodoncia')] as $page) {
            $text = $this->text($this->get($page)->assertOk());

            $this->assertStringContainsString('Endodoncia', $text, $page);
            $this->assertStringNotContainsString('600', $text, $page);
        }

        $this->assertStringContainsString('Precio en la evaluación.', $this->text($this->get(route('site.treatments'))));
        $this->assertStringContainsString('Precio: en tu evaluación', $this->text($this->get(route('site.treatment', 'endodoncia'))));
    }

    public function test_the_page_of_a_treatment_carries_its_explanation_who_does_it_and_its_questions(): void
    {
        $implant = Treatment::factory()->create([
            'name' => 'Implante', 'slug' => 'implante', 'summary' => 'Reemplaza un diente perdido.', 'price_from' => 3500, 'show_price' => true,
            'duration_minutes' => 120, 'description' => "Un tornillo de titanio.\n\n## Cómo es el tratamiento\n\n- Evaluación con radiografía.",
        ]);
        Treatment::factory()->create(['name' => 'Limpieza dental', 'slug' => 'limpieza']);
        $this->doctorOffering($implant)->update(['name' => 'Dr. Vega', 'specialty' => 'Implantólogo']);
        Faq::factory()->for($implant)->create(['question' => '¿Duele un implante?', 'answer' => 'No, se usa anestesia.']);

        $response = $this->get(route('site.treatment', 'implante'))->assertOk();

        $this->assertSeeInText([
            'Implante',
            'Reemplaza un diente perdido.',
            '120 min aprox.',
            'Precio: desde S/ 3,500',
            'Un tornillo de titanio.',
            'Cómo es el tratamiento',
            'Evaluación con radiografía.',
            'Quién lo realiza',
            'Dr. Vega',
            'Preguntas sobre implante',
            '¿Duele un implante?',
            'No, se usa anestesia.',
            'Otros servicios',
            '[/tratamientos/limpieza] Limpieza dental',
        ], $this->text($response));
        // El título de la página es uno solo, el del tratamiento.
        $this->assertSame(1, substr_count($this->plain($response), '<h1>'));
        $response->assertSee('<h1>Implante</h1>', false);
    }

    public function test_each_page_with_content_writes_its_own(): void
    {
        $whitening = Treatment::factory()->create(['name' => 'Blanqueamiento', 'slug' => 'blanqueamiento', 'price_from' => 450, 'show_price' => true]);
        Doctor::factory()->create(['name' => 'Dra. Paredes', 'specialty' => 'Ortodoncista', 'cop_number' => '31245', 'bio' => 'Atiende a niños y adultos.', 'education' => 'Universidad Nacional del Altiplano']);
        Campaign::query()->create(['name' => 'Blanqueamiento de verano', 'slug' => 'verano', 'summary' => 'Sonrisa más blanca.', 'treatment_id' => $whitening->id, 'discount_type' => DiscountType::Percent, 'discount_value' => 20, 'promo_code' => 'VERANO', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        Faq::factory()->create(['question' => '¿Cómo pago?', 'answer' => 'En el consultorio.']);
        Faq::factory()->for($whitening)->create(['question' => '¿Daña los dientes?', 'answer' => 'No daña el esmalte.']);
        Review::factory()->create(['author_name' => 'Rosa Huamán', 'body' => 'Muy buena atención.', 'rating' => 5]);
        SmileCase::factory()->for($whitening)->create(['title' => 'Blanqueamiento en 2 sesiones', 'description' => 'Tres tonos más claro.']);

        foreach ([
            'site.treatments' => ['Nuestros servicios', 'Servicios y precios', '[/tratamientos/blanqueamiento] Blanqueamiento', 'Precio: desde S/ 450.'],
            'site.promotions' => ['Promociones', 'Promociones vigentes', '[/promociones/verano] Blanqueamiento de verano', 'Sonrisa más blanca. 20 % de descuento.'],
            'site.team' => ['Nuestro equipo', 'Dra. Paredes', 'Ortodoncista · COP 31245. Formación: Universidad Nacional del Altiplano.', 'Atiende a niños y adultos.'],
            'site.faq' => ['Preguntas frecuentes', 'Generales', '¿Cómo pago?', 'En el consultorio.', 'Blanqueamiento', '¿Daña los dientes?', 'No daña el esmalte.'],
            'site.reviews' => ['Opiniones de pacientes', 'Rosa H. · 5 de 5 estrellas · Google', 'Muy buena atención.'],
            'site.cases' => ['Antes y después', 'Blanqueamiento en 2 sesiones', 'Blanqueamiento', 'Tres tonos más claro.'],
            // El título del panel viene en partes: se lee de corrido.
            'site.contact' => ['Contáctanos', 'Horario y cómo llegar', 'Jr. Apurímac 648, Juliaca.'],
        ] as $page => $content) {
            $this->assertSeeInText($content, $this->text($this->get(route($page))->assertOk()), $page);
        }

        $this->assertSeeInText([
            'Blanqueamiento de verano',
            'Sonrisa más blanca.',
            '20 % de descuento',
            'Para: Blanqueamiento',
            'Precio normal desde S/ 450. Con la promoción: desde S/ 360',
            'Código: VERANO',
        ], $this->text($this->get(route('site.promotion', 'verano'))->assertOk()));

        // Las páginas que tienen contenido salen en el menú del texto; las demás no.
        $menu = $this->text($this->get(route('site.contact')));
        $this->assertSeeInText(['[/promociones] Promociones', '[/antes-y-despues] Antes y después', '[/opiniones] Opiniones', '[/preguntas-frecuentes] Preguntas frecuentes'], $menu);
    }

    public function test_a_section_with_nothing_published_stays_out_of_the_text_and_of_its_menu(): void
    {
        Treatment::factory()->create(['name' => 'Limpieza dental', 'slug' => 'limpieza']);

        $text = $this->text($this->get(route('site.home'))->assertOk());

        foreach (['Promociones', 'Antes y después', 'Opiniones', 'Lo que dicen nuestros pacientes', 'Preguntas frecuentes', 'Nuestra especialidad'] as $absent) {
            $this->assertStringNotContainsString($absent, $text, $absent);
        }
    }

    public function test_the_pages_to_do_something_and_the_errors_carry_their_title_and_how_to_reach_the_clinic(): void
    {
        Treatment::factory()->evaluation()->create();

        $this->assertSeeInText(['Reservar cita', 'Horario y cómo llegar', '[tel:+51918874568] +51 918 874 568', '[/reservar] Reservar cita en línea'], $this->text($this->get(route('site.booking'))->assertOk()));
        $this->assertSeeInText(['Mi cuenta', 'Horario y cómo llegar'], $this->text($this->get(route('site.account'))->assertOk()));

        // Una dirección que no existe: el título del error y por dónde seguir, sin un resumen que no viene al caso.
        $missing = $this->get('/no-existe')->assertNotFound();
        $this->assertSeeInText(['[/tratamientos] Servicios', "No encontramos esta página\nHorario y cómo llegar"], $this->text($missing));

        $this->assertSeeInText(['No encontramos esta página'], $this->text($this->get(route('site.treatment', 'no-existe'))->assertNotFound()));
    }

    public function test_what_the_clinic_writes_in_the_panel_reaches_the_text_as_text(): void
    {
        Treatment::factory()->create([
            'name' => 'Limpieza <script>alert(1)</script>', 'slug' => 'limpieza', 'summary' => 'Sin sarro <img src=x onerror=alert(2)>',
            'description' => 'Rápida. <script>alert(3)</script> [enlace](javascript:alert(4))',
        ]);
        Faq::factory()->create(['question' => '¿<b>Duele</b>?', 'answer' => 'No <iframe src="//example.test"></iframe>.']);

        foreach ([route('site.home'), route('site.treatment', 'limpieza'), route('site.faq')] as $page) {
            $plain = $this->plain($this->get($page)->assertOk());

            foreach (['<script', '<img', '<iframe', '<b>', 'javascript:'] as $markup) {
                $this->assertStringNotContainsString($markup, $plain, $page.' '.$markup);
            }
        }

        $this->get(route('site.home'))->assertSee('Limpieza &lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_the_text_goes_where_the_design_replaces_it_and_stays_out_of_sight_meanwhile(): void
    {
        $response = $this->get(route('site.home'))->assertOk();

        // Dentro de #app, que el frontend vuelve a pintar entero; los datos de la página siguen después.
        $response->assertSeeInOrder(['<div id="app"><div class="plain-page">', '</div></div>', '<script id="preload" type="application/json">'], false);
        // Con JavaScript no se ve; si a los 5 segundos el diseño no llegó, aparece.
        $response->assertSeeInOrder(["document.documentElement.classList.add('js')", '.js .plain-page { visibility: hidden;', 'animation: plain-page-in 0s linear 5s forwards;'], false);
        // Sin JavaScript, arriba dice por qué no se puede reservar ahí y cómo llamar.
        $response->assertSeeInOrder(['<noscript>', 'Para reservar tu cita en línea en Clínica Vega, activa JavaScript en tu navegador.', '</noscript>', '<div id="app">'], false);
    }

    /** El HTML de la página en texto simple, tal como llega en el documento. */
    private function plain(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('#<div id="app"[^>]*><div class="plain-page">(.*)</div></div>\s*<script id="preload"#s', (string) $response->getContent(), $found));

        return $found[1];
    }

    /**
     * Lo que lee quien no ejecuta JavaScript: el texto, una línea por párrafo, con la dirección de cada enlace entre
     * corchetes delante de su nombre.
     */
    private function text(TestResponse $response): string
    {
        $html = (string) preg_replace('#<a [^>]*href="([^"]*)"[^>]*>#', '[$1] ', $this->plain($response));
        $lines = preg_split('#\s*<(?!/?(?:strong|em|br|a)\b)[^>]+>\s*#', $html) ?: [];

        return collect($lines)
            // Las horas llevan espacios que no se cortan ("9:00 a. m."): aquí se leen como un espacio cualquiera.
            ->map(fn (string $line): string => trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', html_entity_decode(strip_tags($line)))))
            ->filter()
            ->implode("\n");
    }

    /** @param  list<string>  $expected  Lo que se lee, en ese orden. */
    private function assertSeeInText(array $expected, string $text, string $message = ''): void
    {
        $from = 0;

        foreach ($expected as $piece) {
            $at = mb_strpos($text, $piece, $from);

            $this->assertNotFalse($at, trim($message.' No se lee «'.$piece.'» (o no en ese orden) en:'."\n".$text));
            $from = $at + mb_strlen($piece);
        }
    }
}
