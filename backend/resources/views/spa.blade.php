{{--
    El documento de la web. Las páginas las pinta el frontend (React, en la carpeta frontend/ del repositorio)
    dentro de #app; aquí va lo que tiene que estar antes de que cargue: el título, la descripción y los datos
    estructurados que leen Google y WhatsApp, y los datos de la página para que salga completa a la primera.
    Lo arma App\Services\Web\SpaDocument.

    meta: título, descripción, imagen y datos estructurados de la página (App\Services\Web\PageMeta).
    preload: las respuestas de la API que el frontend usaría para pintar esta página, por su dirección.
    error: el estado, si Laravel está respondiendo con un error (403, 404, 429…).
    clinic: el nombre del consultorio.
    contact: su teléfono con +51 (y el enlace para llamar) y su dirección, para quien abre la web sin JavaScript.
    text: la página en texto simple (App\Services\Web\PlainPage): lo que lee quien no ejecuta JavaScript.
    module: el código de la página, si el frontend lo baja aparte (SpaController::MODULES).
--}}
<!DOCTYPE html>
<html lang="es-PE">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ $meta['title'] }}</title>
    @if ($meta['description'])
        <meta name="description" content="{{ $meta['description'] }}">
    @endif
    @if ($meta['noindex'])
        <meta name="robots" content="noindex">
    @else
        <link rel="canonical" href="{{ url()->current() }}">
    @endif
    <meta property="og:type" content="website">
    <meta property="og:locale" content="es_PE">
    <meta property="og:site_name" content="{{ $clinic }}">
    <meta property="og:title" content="{{ $meta['og_title'] }}">
    @if ($meta['description'])
        <meta property="og:description" content="{{ $meta['description'] }}">
    @endif
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ $meta['image'] }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="theme-color" content="#ffffff">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    {{-- Se instala como app: con su ícono en la pantalla del celular, se abre en Mi cuenta. --}}
    <link rel="manifest" href="{{ route('site.manifest', absolute: false) }}">
    <link rel="preload" href="{{ asset('fonts/inter-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('fonts/poppins-latin-700.woff2') }}" as="font" type="font/woff2" crossorigin>
    {{-- Con JavaScript, las secciones aparecen suaves al llegar a ellas. --}}
    <script>document.documentElement.classList.add('js')</script>
    {{--
        La página en texto simple se lee bien sin el diseño. Con JavaScript no se ve, porque el diseño la reemplaza
        al cargar; si a los 5 segundos sigue ahí (la carga se cortó o tarda), aparece: con el teléfono y el horario.
    --}}
    <style>
        .plain-page { max-width: 44rem; margin: 0 auto; padding: 1.5rem 1.25rem 3rem; font: 1rem/1.6 Inter, system-ui, sans-serif; }
        .plain-page :is(h1, p, ul) { margin: 0 0 .75rem; }
        .plain-page h2 { margin: 2rem 0 .5rem; }
        .plain-page h3 { margin: 1.25rem 0 .25rem; font-size: 1.0625rem; }
        .plain-page nav { margin-bottom: 2rem; }
        .plain-page nav a { display: inline-block; margin: 0 .75rem .25rem 0; }
        .js .plain-page { visibility: hidden; height: 0; overflow: hidden; padding-block: 0; animation: plain-page-in 0s linear 5s forwards; }
        @keyframes plain-page-in { to { visibility: visible; height: auto; overflow: visible; padding-block: 1.5rem 3rem; } }
    </style>
    @viteReactRefresh
    @vite('src/main.tsx', 'app')
    @if ($module ?? null)
        {{-- Llega junto con el archivo principal: la página no espera a pedirlo después. --}}
        <link rel="modulepreload" as="script" href="{{ $module }}">
    @endif
    @foreach ($meta['json_ld'] as $data)
        <script type="application/ld+json">{!! json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    @endforeach
</head>
<body>
<noscript>
    <p style="max-width: 44rem; margin: 1.5rem auto 0; padding: 0 1.25rem; font: 1rem/1.5 system-ui, sans-serif;">
        Para reservar tu cita en línea en {{ $clinic }}, activa JavaScript en tu navegador.
        @if ($contact['phone'])
            También puedes llamarnos al <a href="{{ $contact['phone_href'] }}">{{ $contact['phone'] }}</a>.
        @endif
        @if ($contact['address'])
            Nos encuentras en {{ $contact['address'] }}.
        @endif
    </p>
</noscript>
{{-- La página en texto simple va dentro de #app: el frontend la reemplaza apenas carga. --}}
<div id="app"@if ($error) data-error="{{ $error }}"@endif><div class="plain-page">@include('spa-text', ['text' => $text, 'contact' => $contact])</div></div>
{{-- Los datos de la página: JSON_HEX_TAG no deja cerrar la etiqueta desde un texto. --}}
<script id="preload" type="application/json">{!! json_encode($preload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
</body>
</html>
