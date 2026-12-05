<?php

namespace App\Services\Web;

/**
 * La página en texto simple: sus servicios, precios, horario y preguntas escritos en el documento, para quien no
 * ejecuta JavaScript. Los robots de ChatGPT, Claude y Perplexity leen el HTML tal como llega (Google sí lo ejecuta), y
 * a quien se le corta la carga le queda al menos el teléfono, el horario y los precios. El frontend reemplaza este
 * texto apenas carga (spa.blade.php).
 *
 * Sale de las mismas respuestas de la API que el documento ya lleva para el frontend: no consulta nada más y dice lo
 * mismo que la página pintada, con las mismas reglas (si un precio no se muestra, aquí tampoco).
 */
final class PlainPage
{
    /**
     * @param  string|null  $resource  El recurso de la API de la página ("api.v1.home"); null en una página de error.
     * @param  array<string, mixed>  $site  Lo que responde api.v1.site.
     * @param  array<string, mixed>  $page  Lo que responde el recurso de la página.
     * @param  array<string, mixed>  $meta  El título y la descripción de la página (PageMeta).
     * @return array{clinic: array{name: string|null, tagline: string|null}, links: list<array{label: string, url: string}>, heading: string, lead: string|null, facts: list<string>, html: string|null, sections: list<array{title: string, items: list<array{title: string|null, url: string|null, text: string|null, html: string|null}>}>, visit: array{address: string|null, directions: string|null, hours: list<string>, note: string|null, whatsapp: array{display: string, url: string}|null, email: string|null, pay: string|null}}
     */
    public function for(?string $resource, array $site, array $page, array $meta): array
    {
        $site = self::map($site, 'data');
        $data = self::map($page, 'data');

        // Las páginas que no están aquí (reservar, Mi cuenta, los enlaces de WhatsApp) y las que respondieron con un
        // error llevan solo su título, su descripción y cómo comunicarse.
        $body = match ($data === [] ? null : $resource) {
            'api.v1.home' => self::home($site, $data),
            'api.v1.treatments.index' => self::treatments($site, $data),
            'api.v1.treatments.show' => self::treatment($data),
            'api.v1.promotions.index' => self::promotions($site, $data),
            'api.v1.promotions.show' => self::promotion($data),
            'api.v1.team' => self::team($site, $data),
            'api.v1.cases' => self::cases($site, $data),
            'api.v1.reviews' => self::reviews($site, $data),
            'api.v1.faqs' => self::faqs($site, $data),
            'api.v1.pages.contact' => self::band($site, 'contacto'),
            default => [],
        };

        return [
            'clinic' => ['name' => self::text($site, 'clinic.name'), 'tagline' => self::text($site, 'clinic.tagline')],
            'links' => self::links($site),
            'heading' => $body['heading'] ?? self::text($meta, 'og_title') ?? self::text($site, 'clinic.name') ?? '',
            // Una página que respondió con un error no tiene qué resumir: lleva su título y cómo comunicarse.
            'lead' => $body['lead'] ?? ($data === [] ? null : self::text($meta, 'description')),
            'facts' => $body['facts'] ?? [],
            'html' => $body['html'] ?? null,
            'sections' => array_values(array_filter($body['sections'] ?? [], fn (array $section): bool => $section['items'] !== [])),
            'visit' => self::visit($site),
        ];
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $home
     * @return array<string, mixed>
     */
    private static function home(array $site, array $home): array
    {
        $shown = self::rows($home, 'treatments');
        $all = (int) data_get($home, 'treatments_count', 0);
        $others = (int) data_get($home, 'other_doctors', 0);
        $services = self::services($shown);

        if ($all > count($shown)) {
            $services[] = self::item('Ver los '.$all.' servicios', route('site.treatments', absolute: false));
        }

        $team = self::doctors(array_filter([self::map($home, 'doctor')]));

        if ($others > 0) {
            $team[] = self::item($others === 1 ? 'Junto con otro profesional del equipo' : 'Junto con otros '.$others.' profesionales del equipo', route('site.team', absolute: false));
        }

        return [
            'heading' => self::joined(self::map($site, 'home.title'), ' ') ?? self::text($site, 'clinic.name') ?? '',
            'lead' => self::text($site, 'home.intro'),
            'sections' => [
                self::section('Nuestros servicios', $services),
                self::section('Nuestra especialidad', self::services(array_filter([self::map($home, 'specialty')]))),
                self::section('Promociones', self::campaigns(self::rows($home, 'campaigns'))),
                self::section($others > 0 ? 'Quiénes te atienden' : 'Quién te atiende', $team),
                self::section('Sobre '.self::text($site, 'clinic.name'), array_filter([self::htmlItem(self::text($site, 'home.about_html'))])),
                self::section('Antes y después', self::results(self::rows($home, 'cases'))),
                self::section('Lo que dicen nuestros pacientes', self::opinions(self::rows($home, 'reviews'))),
                self::section('Preguntas frecuentes', self::questions(self::rows($home, 'faqs'))),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function treatments(array $site, array $data): array
    {
        return [
            ...self::band($site, 'servicios'),
            'sections' => [self::section('Servicios y precios', self::services(self::rows($data, 'treatments')))],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function treatment(array $data): array
    {
        $treatment = self::map($data, 'treatment');
        $campaign = self::map($data, 'campaign');
        $name = self::text($treatment, 'name') ?? '';

        return [
            'heading' => $name,
            'lead' => self::text($treatment, 'summary'),
            'facts' => array_values(array_filter([
                self::duration($treatment),
                self::text($treatment, 'sessions_text'),
                self::priceOf($treatment, $campaign),
                $campaign === [] ? null : trim('Promoción '.self::text($campaign, 'name').' · '.self::text($campaign, 'until_lower'), ' ·'),
            ])),
            'html' => self::text($treatment, 'description_html'),
            'sections' => [
                self::section('Quién lo realiza', self::doctors(self::rows($data, 'doctors'))),
                self::section('Resultados de pacientes', self::results(self::rows($data, 'cases'))),
                self::section('Opiniones', self::opinions(self::rows($data, 'reviews'))),
                self::section('Preguntas sobre '.mb_strtolower($name), self::questions(self::rows($data, 'faqs'))),
                self::section('Otros servicios', self::services(self::rows($data, 'others'))),
            ],
        ];
    }

    /**
     * El precio como lo dice la página: con la promoción si hay una vigente y, si no se muestra, "en tu evaluación".
     *
     * @param  array<array-key, mixed>  $treatment
     * @param  array<array-key, mixed>  $campaign
     */
    private static function priceOf(array $treatment, array $campaign): string
    {
        $price = self::text($treatment, 'price');
        $withPromotion = self::text($campaign, 'price');

        if ($withPromotion === null) {
            return 'Precio: '.($price ?? 'en tu evaluación');
        }

        return 'Precio con la promoción: '.$withPromotion.($price === null ? '' : ' (precio normal '.$price.')');
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function promotions(array $site, array $data): array
    {
        return [
            ...self::band($site, 'promociones'),
            'sections' => [self::section('Promociones vigentes', self::campaigns(self::rows($data, 'campaigns')))],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function promotion(array $data): array
    {
        $campaign = self::map($data, 'campaign');
        $pack = self::map($campaign, 'package');
        $plain = fn (string $line): array => self::item(null, null, $line);

        return [
            'heading' => self::text($campaign, 'name') ?? '',
            'lead' => self::text($campaign, 'summary'),
            'facts' => self::promotionFacts($campaign, $pack),
            'html' => self::text($campaign, 'description_html'),
            'sections' => [
                self::section('Qué incluye', array_map($plain, self::lines($pack, 'items'))),
                self::section('Cómo se puede pagar', array_map($plain, self::lines($pack, 'payment_options'))),
            ],
        ];
    }

    /**
     * El descuento, hasta cuándo, para qué tratamiento, el precio de antes y el de ahora, y el código mientras queden
     * cupos.
     *
     * @param  array<array-key, mixed>  $campaign
     * @param  array<array-key, mixed>  $pack
     * @return list<string>
     */
    private static function promotionFacts(array $campaign, array $pack): array
    {
        $treatment = self::text($campaign, 'treatment.name');
        $now = self::text($campaign, 'price.now');
        $packPrice = self::text($pack, 'price');
        $packNormal = self::text($pack, 'normal_price');
        $code = data_get($campaign, 'has_slots_left') ? self::text($campaign, 'promo_code') : null;

        return array_values(array_filter([
            self::text($campaign, 'discount'),
            self::text($campaign, 'until'),
            $treatment === null ? null : 'Para: '.$treatment,
            $now === null ? null : 'Precio normal '.self::text($campaign, 'price.normal').'. Con la promoción: '.$now,
            $packPrice === null ? null : 'Precio: '.$packPrice.($packNormal === null ? '' : ' (precio normal '.$packNormal.')'),
            $code === null ? null : 'Código: '.$code,
        ]));
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function team(array $site, array $data): array
    {
        return [
            ...self::band($site, 'equipo'),
            'sections' => [self::section('Quiénes te atienden', self::doctors(self::rows($data, 'doctors'), full: true))],
        ];
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function cases(array $site, array $data): array
    {
        return [
            ...self::band($site, 'casos'),
            'sections' => [self::section('Casos', self::results(self::rows($data, 'cases')))],
        ];
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function reviews(array $site, array $data): array
    {
        return [
            ...self::band($site, 'opiniones'),
            'sections' => [self::section('Opiniones', self::opinions(self::rows($data, 'reviews')))],
        ];
    }

    /**
     * @param  array<string, mixed>  $site
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function faqs(array $site, array $data): array
    {
        return [
            ...self::band($site, 'preguntas'),
            'sections' => array_map(
                fn (array $topic): array => self::section(self::text($topic, 'name') ?? 'Preguntas', self::questions(self::rows($topic, 'faqs'))),
                self::rows($data, 'topics'),
            ),
        ];
    }

    /**
     * El título y la entrada de una página, como los escribió el consultorio en el panel (PageTexts).
     *
     * @param  array<string, mixed>  $site
     * @return array{heading?: string, lead?: string}
     */
    private static function band(array $site, string $page): array
    {
        return array_filter([
            'heading' => self::joined(self::map($site, 'pages.'.$page.'.title')),
            'lead' => self::text($site, 'pages.'.$page.'.lead'),
        ]);
    }

    /**
     * Cada servicio con su página, para qué sirve, cuánto dura y desde cuánto cuesta.
     *
     * @param  array<array<string, mixed>>  $treatments
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function services(array $treatments): array
    {
        return array_values(array_map(fn (array $treatment): array => self::item(
            self::text($treatment, 'name'),
            self::text($treatment, 'slug') ? route('site.treatment', self::text($treatment, 'slug'), absolute: false) : null,
            implode(' ', array_filter([
                self::sentence(self::text($treatment, 'summary')),
                self::sentence(implode(' · ', array_filter([self::duration($treatment), self::text($treatment, 'sessions_text')]))),
                self::sentence(self::text($treatment, 'price') ? 'Precio: '.self::text($treatment, 'price') : 'Precio en la evaluación'),
            ])),
        ), $treatments));
    }

    /**
     * @param  array<array<string, mixed>>  $campaigns
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function campaigns(array $campaigns): array
    {
        return array_values(array_map(fn (array $campaign): array => self::item(
            self::text($campaign, 'name'),
            self::text($campaign, 'slug') ? route('site.promotion', self::text($campaign, 'slug'), absolute: false) : null,
            implode(' ', array_filter([
                self::sentence(self::text($campaign, 'summary')),
                self::sentence(self::text($campaign, 'discount')),
                self::sentence(self::text($campaign, 'until')),
            ])),
        ), $campaigns));
    }

    /**
     * Cada doctor con su especialidad y su colegiatura; en Equipo ("full"), también su presentación, sus estudios y
     * lo que atiende.
     *
     * @param  array<array<array-key, mixed>>  $doctors
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function doctors(array $doctors, bool $full = false): array
    {
        return array_values(array_map(fn (array $doctor): array => self::item(
            self::text($doctor, 'name'),
            null,
            implode(' ', array_filter(array_map(self::sentence(...), [
                self::credentials($doctor),
                $full ? self::listed('Formación', self::lines($doctor, 'education'), '; ') : self::text($doctor, 'bio_short'),
                $full ? self::listed('Atiende', array_map(fn (array $treatment): string => (string) self::text($treatment, 'name'), self::rows($doctor, 'treatments')), ', ') : null,
            ]))),
            $full ? self::text($doctor, 'bio_html') : null,
        ), $doctors));
    }

    /** @param  array<array-key, mixed>  $doctor */
    private static function credentials(array $doctor): string
    {
        $cop = self::text($doctor, 'cop_number');
        $rne = self::text($doctor, 'rne_number');

        return implode(' · ', array_filter([
            self::text($doctor, 'specialty'),
            $cop === null ? null : 'COP '.$cop,
            $rne === null ? null : 'RNE '.$rne,
        ]));
    }

    /**
     * "Atiende: limpieza, implante", o null si la lista está vacía.
     *
     * @param  list<string>  $lines
     */
    private static function listed(string $label, array $lines, string $separator): ?string
    {
        $lines = array_filter($lines);

        return $lines === [] ? null : $label.': '.implode($separator, $lines);
    }

    /**
     * @param  array<array<string, mixed>>  $faqs
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function questions(array $faqs): array
    {
        return array_values(array_map(
            fn (array $faq): array => self::item(self::text($faq, 'question'), null, null, self::text($faq, 'answer_html')),
            $faqs,
        ));
    }

    /**
     * @param  array<array<string, mixed>>  $cases
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function results(array $cases): array
    {
        return array_values(array_map(
            fn (array $case): array => self::item(self::text($case, 'title'), null, self::text($case, 'treatment.name'), self::text($case, 'description_html')),
            $cases,
        ));
    }

    /**
     * Cada opinión con quién la escribió, dónde y cuántas estrellas puso.
     *
     * @param  array<array<string, mixed>>  $reviews
     * @return list<array{title: string|null, url: string|null, text: string|null, html: string|null}>
     */
    private static function opinions(array $reviews): array
    {
        return array_values(array_map(fn (array $review): array => self::item(
            implode(' · ', array_filter([
                self::text($review, 'author'),
                is_int(data_get($review, 'rating')) ? data_get($review, 'rating').' de 5 estrellas' : null,
                self::text($review, 'source'),
                self::text($review, 'date'),
            ])),
            null,
            self::text($review, 'body'),
        ), $reviews));
    }

    /**
     * Las páginas del menú de la web: las de siempre y las que tienen contenido.
     *
     * @param  array<string, mixed>  $site
     * @return list<array{label: string, url: string}>
     */
    private static function links(array $site): array
    {
        $pages = [
            'Inicio' => 'site.home',
            'Servicios' => 'site.treatments',
            'Equipo' => 'site.team',
            'Promociones' => data_get($site, 'sections.promotions') ? 'site.promotions' : null,
            'Antes y después' => data_get($site, 'sections.cases') ? 'site.cases' : null,
            'Opiniones' => data_get($site, 'sections.reviews') ? 'site.reviews' : null,
            'Preguntas frecuentes' => data_get($site, 'sections.faq') ? 'site.faq' : null,
            'Contacto' => 'site.contact',
            'Reservar cita' => 'site.booking',
        ];

        return collect($pages)
            ->filter()
            ->map(fn (string $page, string $label): array => ['label' => $label, 'url' => route($page, absolute: false)])
            ->values()
            ->all();
    }

    /**
     * Dónde queda, a qué hora atiende y cómo escribirle: va al pie de todas las páginas. El teléfono para llamar ya lo
     * pone el documento (SpaDocument).
     *
     * @param  array<string, mixed>  $site
     * @return array{address: string|null, directions: string|null, hours: list<string>, note: string|null, whatsapp: array{display: string, url: string}|null, email: string|null, pay: string|null}
     */
    private static function visit(array $site): array
    {
        $whatsapp = self::text($site, 'clinic.whatsapp.number');

        return [
            'address' => self::text($site, 'clinic.address'),
            'directions' => self::text($site, 'clinic.directions_url'),
            'hours' => array_map(
                fn (array $line): string => self::text($line, 'days').': '.implode(' y ', self::lines($line, 'hours')),
                self::rows($site, 'clinic.hours.lines'),
            ),
            'note' => self::text($site, 'clinic.hours.note'),
            'whatsapp' => $whatsapp === null ? null : ['display' => self::text($site, 'clinic.whatsapp.display') ?? $whatsapp, 'url' => 'https://wa.me/'.$whatsapp],
            'email' => self::text($site, 'clinic.email'),
            'pay' => self::text($site, 'how_to_pay'),
        ];
    }

    /**
     * @param  array<array{title: string|null, url: string|null, text: string|null, html: string|null}>  $items
     * @return array{title: string, items: list<array{title: string|null, url: string|null, text: string|null, html: string|null}>}
     */
    private static function section(string $title, array $items): array
    {
        return ['title' => $title, 'items' => array_values($items)];
    }

    /** @return array{title: string|null, url: string|null, text: string|null, html: string|null} */
    private static function item(?string $title, ?string $url = null, ?string $text = null, ?string $html = null): array
    {
        return ['title' => $title, 'url' => $url, 'text' => filled($text) ? $text : null, 'html' => $html];
    }

    /** @return array{title: string|null, url: string|null, text: string|null, html: string|null}|null */
    private static function htmlItem(?string $html): ?array
    {
        return $html === null ? null : self::item(null, null, null, $html);
    }

    /** @param  array<string, mixed>  $treatment */
    private static function duration(array $treatment): ?string
    {
        $minutes = data_get($treatment, 'duration_minutes');

        return is_int($minutes) && $minutes > 0 ? $minutes.' min aprox.' : null;
    }

    /** El texto con su punto final, para que una frase no se pegue con la que sigue. */
    private static function sentence(?string $text): ?string
    {
        $text = trim((string) $text);

        return match (true) {
            $text === '' => null,
            (bool) preg_match('/[.!?…:]$/u', $text) => $text,
            default => $text.'.',
        };
    }

    /**
     * Las partes de un título en una sola frase. Las del inicio van separadas ("Implantes y odontología", "en Juliaca");
     * las de las demás páginas ya traen sus espacios ("Nuestros ", "servicios", "").
     *
     * @param  array<array-key, mixed>  $parts
     */
    private static function joined(array $parts, string $between = ''): ?string
    {
        $title = trim((string) preg_replace('/\s+/', ' ', implode($between, array_filter($parts, fn (mixed $part): bool => is_string($part) && $part !== ''))));

        return $title === '' ? null : $title;
    }

    /**
     * Un texto de la respuesta, o null si no viene o está vacío.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function text(array $data, string $key): ?string
    {
        $value = data_get($data, $key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Un objeto de la respuesta, o vacío si no viene.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function map(array $data, string $key): array
    {
        $value = data_get($data, $key);

        return is_array($value) ? $value : [];
    }

    /**
     * Una lista de objetos de la respuesta.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<array<array-key, mixed>>
     */
    private static function rows(array $data, string $key): array
    {
        return array_values(array_filter(self::map($data, $key), is_array(...)));
    }

    /**
     * Una lista de textos de la respuesta.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private static function lines(array $data, string $key): array
    {
        return array_values(array_filter(self::map($data, $key), fn (mixed $line): bool => is_string($line) && trim($line) !== ''));
    }
}
