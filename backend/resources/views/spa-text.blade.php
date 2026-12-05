{{--
    La página en texto simple: va dentro de #app (spa.blade.php), donde el frontend la reemplaza apenas carga. Lo que
    se escribe aquí sale de las mismas respuestas de la API que usa el frontend (App\Services\Web\PlainPage); los
    textos con formato ya vienen limpios de ahí (App\Support\Markdown), por eso van sin escapar.

    text: clinic, links, heading, lead, facts, html, sections y visit.
    contact: el teléfono con +51 y su enlace para llamar.
--}}
<p>
    <a href="{{ route('site.home', absolute: false) }}"><strong>{{ $text['clinic']['name'] }}</strong></a>@if ($text['clinic']['tagline']) · {{ $text['clinic']['tagline'] }}@endif
</p>
<nav aria-label="Páginas">
    @foreach ($text['links'] as $link)
        <a href="{{ $link['url'] }}">{{ $link['label'] }}</a>
    @endforeach
</nav>
<main>
    <h1>{{ $text['heading'] }}</h1>
    @if ($text['lead'])
        <p>{{ $text['lead'] }}</p>
    @endif
    @if ($text['facts'])
        <ul>
            @foreach ($text['facts'] as $fact)
                <li>{{ $fact }}</li>
            @endforeach
        </ul>
    @endif
    {!! $text['html'] !!}
    @foreach ($text['sections'] as $section)
        <section>
            <h2>{{ $section['title'] }}</h2>
            @foreach ($section['items'] as $item)
                @if ($item['title'] && $item['url'] && ! $item['text'] && ! $item['html'])
                    <p><a href="{{ $item['url'] }}">{{ $item['title'] }}</a></p>
                @elseif ($item['title'])
                    <h3>@if ($item['url'])<a href="{{ $item['url'] }}">{{ $item['title'] }}</a>@else{{ $item['title'] }}@endif</h3>
                @endif
                @if ($item['text'])
                    <p>{{ $item['text'] }}</p>
                @endif
                {!! $item['html'] !!}
            @endforeach
        </section>
    @endforeach
</main>
<footer>
    <h2>Horario y cómo llegar</h2>
    @if ($text['visit']['address'])
        <p>
            {{ $text['visit']['address'] }}.
            @if ($text['visit']['directions'])
                <a href="{{ $text['visit']['directions'] }}">Cómo llegar</a>
            @endif
        </p>
    @endif
    @if ($text['visit']['hours'])
        <ul>
            @foreach ($text['visit']['hours'] as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>
    @endif
    @if ($text['visit']['note'])
        <p>{{ $text['visit']['note'] }}</p>
    @endif
    <p>
        @if ($text['visit']['whatsapp'])
            WhatsApp: <a href="{{ $text['visit']['whatsapp']['url'] }}">{{ $text['visit']['whatsapp']['display'] }}</a>.
        @endif
        @if ($contact['phone'])
            Teléfono: <a href="{{ $contact['phone_href'] }}">{{ $contact['phone'] }}</a>.
        @endif
        @if ($text['visit']['email'])
            Correo: <a href="mailto:{{ $text['visit']['email'] }}">{{ $text['visit']['email'] }}</a>.
        @endif
    </p>
    @if ($text['visit']['pay'])
        <p>{{ $text['visit']['pay'] }}</p>
    @endif
    <p><a href="{{ route('site.booking', absolute: false) }}">Reservar cita en línea</a></p>
</footer>
