@use('App\Enums\PlanItemStatus')
@use('App\Services\Clinical\Mouth3d')
@use('App\Support\Money')
@use('App\Support\TreatmentScenes')
{{--
    "Mostrar al paciente": la pantalla que se gira hacia el paciente para explicarle. Su odontograma, lo que
    encontramos dicho en sus palabras, el paso a paso de su tratamiento con dibujos, sus radiografías y fotos y su
    plan con precios. Sin antecedentes, notas internas, siglas ni menús.
--}}
@php
    $info = app(\App\Services\Web\ClinicInfo::class);
    $logo = $info->logoUrl();
    // El primer tratamiento sin terminar se ve abierto; los demás se abren al tocarlos.
    $openJourney = collect($journeys)->search(fn (array $journey) => ! $journey['done']);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#123361">
    <title>{{ $patient->short_name }} · {{ $info->name() }}</title>
    <style>
        @font-face { font-family: "Inter"; font-style: normal; font-weight: 100 900; font-display: swap; src: url("{{ asset('fonts/inter-latin.woff2') }}") format("woff2"); }
        @font-face { font-family: "Poppins"; font-style: normal; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/poppins-latin-700.woff2') }}") format("woff2"); }
        :root {
            --navy: #123361; --navy-deep: #0b1f3a; --brand: #1e4f91; --sky: #8fc7ff;
            --porcelain: #f3f6fa; --ink: #13294b; --muted: #4e5d74; --line: #e3e9f1;
            --bad: #dc2626; --good: #2563eb; --risk: #9a3412;
            --display: "Poppins", "Inter", system-ui, sans-serif;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font: 18px/1.55 "Inter", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--porcelain); }
        :focus-visible { outline: 3px solid var(--sky); outline-offset: 2px; }
        h1, h2, h3 { font-family: var(--display); font-weight: 700; letter-spacing: -.01em; }

        .bar { position: sticky; top: 0; z-index: 2; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 20px; background: linear-gradient(90deg, var(--navy), var(--navy-deep)); color: #fff; }
        .brand { display: flex; align-items: center; gap: 10px; min-width: 0; font-family: var(--display); font-weight: 700; }
        .brand img { max-height: 36px; max-width: 120px; object-fit: contain; background: #fff; border-radius: 8px; padding: 2px 4px; }
        .bar-actions { display: flex; gap: 8px; flex: none; }
        .bar-actions button, .bar-actions a { font: inherit; font-size: .9rem; font-weight: 600; padding: 8px 14px; border-radius: 10px; border: 0; cursor: pointer; text-decoration: none; color: #fff; background: rgb(255 255 255 / .1); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .16); }
        .bar-actions button:hover, .bar-actions a:hover { background: rgb(255 255 255 / .18); }

        main { max-width: 1120px; margin: 0 auto; padding: 28px 16px 56px; display: grid; gap: 20px; }
        .hello { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 4px 24px; }
        .hello h1 { margin: 0; font-size: 2.25rem; line-height: 1.15; }
        .hello p { margin: 4px 0 0; color: var(--muted); }
        .hello .date { margin: 0; }

        .card { min-width: 0; background: #fff; border-radius: 20px; padding: 24px 28px; box-shadow: 0 0 0 1px rgb(16 41 79 / .06), 0 1px 2px rgb(16 41 79 / .04), 0 12px 32px -20px rgb(16 41 79 / .28); }
        .card > h2, .card-head h2 { margin: 0 0 14px; font-size: 1.4rem; line-height: 1.25; }
        .card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; margin-bottom: 14px; }
        .card-head h2 { margin: 0; }
        /* Abre la boca en 3D: el botón azul de la marca, con un cubo. */
        .to-3d { display: inline-flex; align-items: center; gap: 8px; padding: 9px 16px; border-radius: 999px; background: var(--navy); color: #fff; font-weight: 600; font-size: .95rem; text-decoration: none; box-shadow: 0 8px 18px -10px rgb(18 51 97 / .7); }
        .to-3d:hover { background: var(--navy-deep); }
        .to-3d:focus-visible { outline: 3px solid var(--sky); outline-offset: 2px; }
        .to-3d svg { width: 18px; height: 18px; flex: none; }
        .journey-3d { margin: 0; padding: 0 20px 20px; }
        .card > .lead { margin: -8px 0 16px; color: var(--muted); }

        .counts { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
        .count { display: inline-flex; align-items: baseline; gap: 6px; padding: 6px 14px; border-radius: 999px; background: var(--porcelain); color: var(--muted); }
        .count b { font-size: 1.25rem; color: var(--ink); }
        .count.is-bad b { color: var(--bad); }
        .count.is-good b { color: var(--good); }
        .drawing { overflow-x: auto; border: 1px solid var(--line); border-radius: 14px; padding: 8px; }
        .drawing svg { display: block; width: 100%; min-width: 640px; height: auto; }
        /* El recuadro de siglas sin sigla no le dice nada al paciente. */
        .drawing .odv-box.is-empty { display: none; }
        .legend { display: flex; flex-wrap: wrap; gap: 4px 20px; margin: 10px 0 0; color: var(--muted); font-size: .9rem; }
        .legend i { display: inline-block; width: 12px; height: 12px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
        .legend .is-bad { background: var(--bad); }
        .legend .is-good { background: var(--good); }

        .findings { margin: 0; padding: 0; list-style: none; }
        .finding { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 4px 18px; padding: 18px 0; border-top: 1px solid var(--line); }
        .finding:first-child { padding-top: 4px; border-top: 0; }
        .finding:last-child { padding-bottom: 0; }
        .finding .tooth { grid-row: span 3; align-self: start; min-width: 3.5rem; padding: 4px 10px; border-radius: 10px; text-align: center; font-weight: 800; font-variant-numeric: tabular-nums; color: #fff; background: var(--bad); }
        .finding .place { margin: 0; color: var(--muted); font-size: .9rem; }
        .finding .what { margin: 0; font-size: 1.1rem; font-weight: 650; }
        .finding dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px 24px; margin: 8px 0 0; }
        .finding dt { font-size: .85rem; font-weight: 700; }
        .finding dd { margin: 2px 0 0; color: var(--muted); font-size: .95rem; }
        .finding .is-risk dt { color: var(--risk); }
        .finding .is-fix dt { color: var(--brand); }

        .journey + .journey { margin-top: 12px; }
        .journey { border-radius: 16px; background: var(--porcelain); }
        .journey summary { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 20px; padding: 16px 20px; cursor: pointer; list-style: none; border-radius: 16px; }
        .journey summary::-webkit-details-marker { display: none; }
        .journey summary h3 { margin: 0; font-size: 1.2rem; line-height: 1.3; }
        .journey summary p { margin: 2px 0 0; color: var(--muted); font-size: .95rem; }
        .journey summary .chevron { flex: none; width: 22px; height: 22px; color: var(--muted); transition: transform .2s ease; }
        .journey[open] summary .chevron { transform: rotate(180deg); }
        .progress { display: flex; align-items: center; gap: 12px; margin-left: auto; color: var(--muted); font-size: .9rem; font-weight: 600; white-space: nowrap; }
        .progress .bars { display: flex; gap: 4px; }
        .progress .bars i { display: block; width: 22px; height: 6px; border-radius: 999px; background: #d3dbe7; }
        .progress .bars i.is-done { background: var(--brand); }
        .progress .bars i.is-current { background: var(--sky); }
        .steps { display: grid; grid-template-columns: repeat(var(--count), minmax(150px, 1fr)); gap: 12px; margin: 0; padding: 14px 20px 20px; list-style: none; overflow-x: auto; scroll-snap-type: x proximity; scroll-padding: 0 20px; }
        .step { position: relative; display: flex; flex-direction: column; gap: 8px; min-width: 0; padding: 10px 10px 14px; border-radius: 14px; background: #fff; box-shadow: 0 0 0 1px var(--line); scroll-snap-align: start; }
        .step .scene { display: block; width: 100%; height: 118px; border-radius: 10px; background: linear-gradient(180deg, #eef4fb, #fff 70%); }
        .step h4 { display: flex; align-items: center; gap: 8px; margin: 2px 4px 0; font-size: 1rem; line-height: 1.3; }
        .step .num { display: inline-grid; place-items: center; flex: none; width: 26px; height: 26px; border-radius: 999px; font-size: .85rem; font-weight: 700; color: var(--brand); background: #e4edf8; }
        .step.is-done .num { color: #fff; background: var(--brand); }
        .step.is-done .num svg { width: 15px; height: 15px; }
        .step p { margin: 0 4px; color: var(--muted); font-size: .9rem; line-height: 1.5; }
        .step.is-current { box-shadow: 0 0 0 2px var(--brand), 0 14px 28px -18px rgb(18 51 97 / .6); }
        .step.is-current .num { color: #fff; background: var(--navy); }
        .step .badge { position: absolute; top: -11px; left: 12px; padding: 2px 10px; border-radius: 999px; font-size: .78rem; font-weight: 700; color: #fff; background: var(--navy); box-shadow: 0 0 0 3px var(--porcelain); }
        .journey-done { margin: 0; padding: 0 20px 20px; color: var(--muted); font-size: .95rem; }

        .photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 12px; }
        .photo { display: flex; flex-direction: column; gap: 6px; padding: 0; border: 0; background: none; font: inherit; text-align: left; cursor: zoom-in; color: inherit; }
        .photo img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 12px; background: var(--navy-deep); }
        .photo span { font-size: .85rem; color: var(--muted); }

        .plan { margin: 0; padding: 0; list-style: none; }
        .plan li { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; padding: 12px 0; border-bottom: 1px solid var(--line); }
        .plan small { display: block; color: var(--muted); font-size: .85rem; }
        .plan .price { flex: none; font-weight: 700; font-variant-numeric: tabular-nums; }
        .plan .is-done { color: var(--muted); }
        .plan .is-done .price { font-weight: 500; }
        .done { margin-right: 8px; padding: 2px 8px; border-radius: 999px; font-size: .8rem; font-weight: 700; color: #166534; background: #dcfce7; }
        .total { display: flex; justify-content: space-between; margin: 14px 0 0; font-family: var(--display); font-size: 1.4rem; font-weight: 700; }
        .note { margin: 8px 0 0; color: var(--muted); font-size: .95rem; }

        /* Las opciones de un presupuesto (implante, puente o prótesis), lado a lado para compararlas. */
        .options-intro { margin: -6px 0 16px; color: var(--muted); }
        .options { display: grid; grid-template-columns: repeat(var(--count), minmax(0, 1fr)); gap: 14px; }
        .option { display: flex; flex-direction: column; gap: 10px; min-width: 0; padding: 18px 18px 14px; border-radius: 16px; background: var(--porcelain); box-shadow: inset 0 0 0 1px var(--line); }
        .option-number { margin: 0; font-size: .85rem; font-weight: 700; color: var(--brand); }
        .option h3 { margin: -8px 0 0; font-size: 1.25rem; line-height: 1.25; }
        .option .scene { display: block; width: 100%; height: 120px; border-radius: 12px; background: linear-gradient(180deg, #eef4fb, #fff 70%); }
        .option-price { margin: 0; font-family: var(--display); font-size: 1.6rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .option-facts { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin: 0; }
        .option-facts div { padding: 8px 10px; border-radius: 10px; background: #fff; }
        .option-facts dt { font-size: .8rem; color: var(--muted); }
        .option-facts dd { margin: 0; font-weight: 600; line-height: 1.35; }
        .option-lines { margin: 0; padding: 0; list-style: none; }
        .option-lines li { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; padding: 8px 0; border-top: 1px solid var(--line); font-size: .95rem; }
        .option-lines small { display: block; color: var(--muted); font-size: .85rem; }
        .option-lines .price { flex: none; font-weight: 600; font-variant-numeric: tabular-nums; }
        .option .note { margin: 0; }
        @media (max-width: 900px) {
            .options { grid-template-columns: minmax(0, 1fr); }
        }
        .empty { text-align: center; color: var(--muted); }

        dialog { max-width: min(96vw, 1400px); max-height: 96vh; padding: 0; border: 0; border-radius: 14px; background: var(--navy-deep); color: #fff; }
        dialog::backdrop { background: rgb(11 31 58 / .85); }
        dialog img { display: block; max-width: 100%; max-height: calc(96vh - 56px); margin: 0 auto; }
        dialog p { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin: 0; padding: 10px 14px; font-size: .95rem; }
        dialog button { font: inherit; font-weight: 700; padding: 6px 12px; border: 0; border-radius: 8px; background: rgb(255 255 255 / .14); color: #fff; cursor: pointer; }

        @media (max-width: 640px) {
            body { font-size: 16px; }
            .bar { padding: 10px 12px; }
            .bar-actions #full { display: none; }
            .card { padding: 18px 16px; border-radius: 16px; }
            .hello h1 { font-size: 1.75rem; }
            .finding .tooth { grid-row: auto; justify-self: start; }
            .finding { grid-template-columns: minmax(0, 1fr); }
            .journey summary { padding: 14px 14px; }
            .steps { padding: 14px 14px 16px; grid-template-columns: repeat(var(--count), 78%); scroll-padding: 0 14px; }
            .progress { margin-left: 0; }
        }
        @media (prefers-reduced-motion: reduce) {
            .journey summary .chevron { transition: none; }
        }
    </style>
</head>
<body>
<div class="bar">
    <div class="brand">
        @if ($logo)
            <img src="{{ $logo }}" alt="">
        @endif
        <span>{{ $info->name() }}</span>
    </div>
    <div class="bar-actions">
        <button type="button" id="full" hidden>Pantalla completa</button>
        <a href="{{ $backUrl }}" id="back">Volver a la atención</a>
    </div>
</div>

<main>
    <header class="hello">
        <div>
            <h1>{{ $patient->short_name }}</h1>
            <p>Esto es lo que vimos y lo que sigue en su tratamiento.</p>
        </div>
        <p class="date">{{ ucfirst(now()->translatedFormat('l j \d\e F \d\e Y')) }}</p>
    </header>

    @if ($odontogram)
        <section class="card" aria-labelledby="mouth">
            <div class="card-head">
                <h2 id="mouth">Su boca hoy</h2>
                <a class="to-3d" href="{{ Mouth3d::url($patient) }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9"/></svg>
                    Verla en 3D
                </a>
            </div>
            <div class="counts">
                <span class="count is-bad"><b>{{ $counts['bad'] }}</b> {{ $counts['bad'] === 1 ? 'pieza por tratar' : 'piezas por tratar' }}</span>
                @if ($counts['good'] > 0)
                    <span class="count is-good"><b>{{ $counts['good'] }}</b> {{ $counts['good'] === 1 ? 'ya tratada' : 'ya tratadas' }}</span>
                @endif
                @if ($counts['missing'] > 0)
                    <span class="count"><b>{{ $counts['missing'] }}</b> {{ $counts['missing'] === 1 ? 'pieza que falta' : 'piezas que faltan' }}</span>
                @endif
            </div>
            <div class="drawing">
                <x-odontogram-drawing :odontogram="$odontogram" :rows="$rows" :teeth="$teeth" :spans="$spans" />
            </div>
            <p class="legend">
                <span><i class="is-bad"></i>Rojo: lo que hay que tratar</span>
                <span><i class="is-good"></i>Azul: lo que ya está tratado</span>
                <span>Una X azul: la pieza que falta</span>
            </p>
        </section>
    @endif

    @if ($findings->isNotEmpty())
        <section class="card" aria-labelledby="found">
            <h2 id="found">Lo que encontramos</h2>
            <ul class="findings">
                @foreach ($findings as $finding)
                    <li class="finding">
                        <span class="tooth" aria-label="Pieza {{ $finding['where'] }}">{{ $finding['where'] }}</span>
                        @if ($finding['place'])
                            <p class="place">{{ $finding['place'] }}</p>
                        @endif
                        <p class="what">{{ $finding['what'] }}</p>
                        <dl>
                            @if ($finding['risk'])
                                <div class="is-risk"><dt>Si no se trata</dt><dd>{{ $finding['risk'] }}</dd></div>
                            @endif
                            <div class="is-fix"><dt>Qué haremos</dt><dd>{{ $finding['fix'] }}</dd></div>
                        </dl>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($journeys !== [])
        <section class="card" aria-labelledby="steps">
            <h2 id="steps">Su tratamiento, paso a paso</h2>
            @foreach ($journeys as $index => $journey)
                @php($total = count($journey['steps']))
                <details class="journey" @if ($index === $openJourney) open @endif>
                    <summary>
                        <div>
                            <h3>{{ $journey['title'] }}</h3>
                            @if ($journey['where'])
                                <p>{{ $journey['where'] }}</p>
                            @endif
                        </div>
                        <span class="progress">
                            <span class="bars" aria-hidden="true">
                                @for ($step = 1; $step <= $total; $step++)
                                    <i @class(['is-done' => $journey['done'] || $step < $journey['current'], 'is-current' => ! $journey['done'] && $step === $journey['current']])></i>
                                @endfor
                            </span>
                            {{ $journey['done'] ? 'Terminado' : "Paso {$journey['current']} de {$total}" }}
                        </span>
                        <svg class="chevron" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/></svg>
                    </summary>
                    <ol class="steps" style="--count: {{ $total }}">
                        @foreach ($journey['steps'] as $number => $step)
                            @php($position = $number + 1)
                            @php($done = $journey['done'] || $position < $journey['current'])
                            @php($current = ! $journey['done'] && $position === $journey['current'])
                            <li @class(['step', 'is-done' => $done, 'is-current' => $current]) @if ($current) aria-current="step" @endif>
                                @if ($scene = TreatmentScenes::svg($journey['kind'], $position))
                                    {{ $scene }}
                                @endif
                                @if ($current)
                                    <span class="badge">{{ $journey['badge'] }}</span>
                                @endif
                                <h4>
                                    <span class="num">
                                        @if ($done)
                                            <svg viewBox="0 0 20 20" fill="currentColor" role="img" aria-label="Hecho"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.58l7.3-7.3a1 1 0 0 1 1.4 0Z" clip-rule="evenodd"/></svg>
                                        @else
                                            {{ $position }}
                                        @endif
                                    </span>
                                    {{ $step['title'] }}
                                </h4>
                                <p>{{ $step['text'] }}</p>
                            </li>
                        @endforeach
                    </ol>
                    @if ($journey['kind'] === 'implant' && $journey['teeth'] !== [])
                        <p class="journey-3d">
                            <a class="to-3d" href="{{ Mouth3d::url($patient, $journey['teeth'][0]) }}">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9"/></svg>
                                Ver su implante en 3D
                            </a>
                        </p>
                    @endif
                </details>
            @endforeach
        </section>
    @endif

    @if ($photos->isNotEmpty())
        <section class="card" aria-labelledby="photos">
            <h2 id="photos">Radiografías y fotos</h2>
            <div class="photos">
                @foreach ($photos as $photo)
                    @php($caption = collect([$photo->title ?: $photo->type?->getLabel(), $photo->taken_at?->format('d/m/Y')])->filter()->implode(' · '))
                    <button type="button" class="photo" data-full="{{ $photo->url() }}" data-caption="{{ $caption }}">
                        <img src="{{ $photo->url(thumbnail: true) }}" alt="{{ $caption }}" loading="lazy">
                        <span>{{ $caption }}</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    @if ($options->isNotEmpty())
        <section class="card" aria-labelledby="options">
            <h2 id="options">Sus opciones</h2>
            <p class="options-intro">Son {{ $options->count() === 2 ? 'dos' : 'tres' }} formas de tratar lo mismo. Compárelas con calma: usted elige una y esa es la que firma.</p>
            <div class="options" style="--count: {{ $options->count() }}">
                @foreach ($options as $option)
                    <article class="option" aria-labelledby="option-{{ $option['number'] }}">
                        <p class="option-number">Opción {{ $option['number'] }}</p>
                        <h3 id="option-{{ $option['number'] }}">{{ $option['title'] }}</h3>
                        @if ($option['scene'])
                            {{ $option['scene'] }}
                        @endif
                        <p class="option-price">{{ Money::format($option['total']) }}</p>
                        <dl class="option-facts">
                            <div>
                                <dt>Tiempo aproximado</dt>
                                <dd>{{ $option['duration'] ?: 'Se lo decimos en la consulta' }}</dd>
                            </div>
                            <div>
                                <dt>Sesiones</dt>
                                <dd>{{ $option['sessions'] }}</dd>
                            </div>
                        </dl>
                        <ul class="option-lines">
                            @foreach ($option['lines'] as $line)
                                <li>
                                    <span>
                                        {{ $line['label'] }}
                                        @if ($line['contents'] !== [])
                                            <small>{{ implode(' · ', $line['contents']) }}</small>
                                        @endif
                                    </span>
                                    <span class="price">{{ Money::format($line['price']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @foreach ($option['payment'] as $text)
                            <p class="note">{{ $text }}</p>
                        @endforeach
                    </article>
                @endforeach
            </div>
            @if ($until = $plan->validUntil())
                <p class="note">Precios válidos hasta el {{ $until->format('d/m/Y') }}.</p>
            @endif
        </section>
    @elseif ($plan && $lines->isNotEmpty())
        <section class="card" aria-labelledby="plan">
            <h2 id="plan">Su plan de tratamiento</h2>
            <ol class="plan">
                @foreach ($lines as $line)
                    @php($done = $line['items']->every(fn ($item) => $item->status === PlanItemStatus::Done))
                    <li @class(['is-done' => $done])>
                        <span>
                            {{ $line['label'] }}
                            @if ($line['contents'] !== [])
                                <small>{{ implode(' · ', $line['contents']) }}</small>
                            @endif
                        </span>
                        <span class="price">
                            @if ($done)
                                <span class="done">Hecho</span>
                            @endif
                            {{ Money::format($line['price']) }}
                        </span>
                    </li>
                @endforeach
            </ol>
            <p class="total"><span>Total</span><span>{{ Money::format($plan->total()) }}</span></p>
            @if ($until = $plan->validUntil())
                <p class="note">Precios válidos hasta el {{ $until->format('d/m/Y') }}.</p>
            @endif
            @foreach ($paymentOptions as $option)
                <p class="note">{{ $option }}</p>
            @endforeach
        </section>
    @endif

    @if (! $odontogram && $photos->isEmpty() && ! ($plan && $lines->isNotEmpty()))
        <p class="empty">Todavía no hay odontograma, radiografías ni plan para mostrar.</p>
    @endif
</main>

<dialog id="viewer" aria-label="Radiografía o foto">
    <img src="" alt="">
    <p><span></span><button type="button" autofocus>Cerrar</button></p>
</dialog>

<script>
    (() => {
        const full = document.getElementById('full');
        const viewer = document.getElementById('viewer');

        // Pantalla completa: para girar la pantalla hacia el paciente sin barras del navegador.
        if (document.documentElement.requestFullscreen) {
            full.hidden = false;
            full.addEventListener('click', () => document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen());
            document.addEventListener('fullscreenchange', () => {
                full.textContent = document.fullscreenElement ? 'Salir de pantalla completa' : 'Pantalla completa';
            });
        }

        // Se abrió en otra pestaña: al volver, se cierra y queda la atención como estaba.
        document.getElementById('back').addEventListener('click', (event) => {
            if (history.length === 1) {
                event.preventDefault();
                const href = event.currentTarget.href;
                window.close();
                setTimeout(() => { location.href = href; }, 200);
            }
        });

        // En pantallas angostas los pasos se deslizan de lado: se empieza viendo el paso en que va.
        const showCurrentStep = (journey) => {
            const list = journey.querySelector('.steps');
            const current = list?.querySelector('.is-current');

            if (current && list.scrollWidth > list.clientWidth) {
                list.scrollLeft = current.offsetLeft - list.offsetLeft - 12;
            }
        };
        document.querySelectorAll('.journey').forEach((journey) => {
            showCurrentStep(journey);
            journey.addEventListener('toggle', () => journey.open && showCurrentStep(journey));
        });

        // Cada foto en grande, sobre fondo oscuro.
        document.querySelectorAll('.photo').forEach((button) => button.addEventListener('click', () => {
            viewer.querySelector('img').src = button.dataset.full;
            viewer.querySelector('img').alt = button.dataset.caption;
            viewer.querySelector('span').textContent = button.dataset.caption;
            viewer.showModal();
        }));
        viewer.addEventListener('click', () => viewer.close());
    })();
</script>
</body>
</html>
