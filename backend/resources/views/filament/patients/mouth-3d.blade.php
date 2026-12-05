{{--
    "Ver en 3D": la boca del paciente para girarla delante de él, con lo que tiene cada pieza dicho en sus palabras,
    y su implante paso a paso. El modelo lo arma public/js/mouth-3d.js con los datos de abajo (App\Services\Clinical\Mouth3d).
    Sin JavaScript o sin 3D en el equipo, queda la lista de lo que tiene cada pieza.
--}}
@php
    $info = app(\App\Services\Web\ClinicInfo::class);
    $logo = $info->logoUrl();
    $withFindings = collect($mouth['teeth'])->filter(fn (array $tooth) => $tooth['findings'] !== [] || $tooth['treated'] !== []);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#123361">
    <title>{{ $patient->short_name }} · Su boca en 3D</title>
    <link rel="modulepreload" href="{{ asset('js/vendor/three-r187.module.min.js') }}">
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
        [hidden] { display: none !important; }
        body { margin: 0; font: 18px/1.55 "Inter", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--porcelain); }
        :focus-visible { outline: 3px solid var(--sky); outline-offset: 2px; }
        h1, h2, h3 { font-family: var(--display); font-weight: 700; letter-spacing: -.01em; }
        button { font: inherit; }

        .bar { position: sticky; top: 0; z-index: 3; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 20px; background: linear-gradient(90deg, var(--navy), var(--navy-deep)); color: #fff; }
        .brand { display: flex; align-items: center; gap: 10px; min-width: 0; font-family: var(--display); font-weight: 700; }
        .brand img { max-height: 36px; max-width: 120px; object-fit: contain; background: #fff; border-radius: 8px; padding: 2px 4px; }
        .bar-actions { display: flex; gap: 8px; flex: none; }
        .bar-actions button, .bar-actions a { font-size: .9rem; font-weight: 600; padding: 8px 14px; border-radius: 10px; border: 0; cursor: pointer; text-decoration: none; color: #fff; background: rgb(255 255 255 / .1); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .16); }
        .bar-actions button:hover, .bar-actions a:hover { background: rgb(255 255 255 / .18); }

        main { max-width: 1320px; margin: 0 auto; padding: 24px 16px 48px; display: grid; gap: 18px; }
        .hello { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 24px; }
        .hello h1 { margin: 0; font-size: 2.1rem; line-height: 1.15; }
        .hello p { margin: 4px 0 0; color: var(--muted); }

        /* Las dos vistas: la boca entera y el implante paso a paso. */
        .tabs { display: inline-flex; gap: 4px; padding: 4px; border-radius: 14px; background: #fff; box-shadow: 0 0 0 1px var(--line); }
        .tabs button { padding: 8px 16px; border: 0; border-radius: 10px; font-size: .95rem; font-weight: 600; color: var(--muted); background: none; cursor: pointer; }
        .tabs button[aria-selected="true"] { color: #fff; background: var(--navy); }

        .layout { display: grid; grid-template-columns: minmax(0, 1fr) 380px; gap: 18px; align-items: start; }

        /* El escenario: fondo azul de noche, para que las piezas resalten como en una foto de estudio. */
        .stage { position: relative; aspect-ratio: 16 / 10.5; min-height: 420px; border-radius: 22px; overflow: hidden; background: radial-gradient(120% 95% at 50% 30%, #234a7c 0%, #12305a 48%, #0a1d37 100%); box-shadow: 0 1px 2px rgb(16 41 79 / .08), 0 24px 48px -28px rgb(11 31 58 / .7); }
        .stage canvas { position: absolute; inset: 0; width: 100%; height: 100%; display: block; touch-action: none; cursor: grab; }
        .stage canvas.is-dragging { cursor: grabbing; }
        .stage canvas.is-over-tooth { cursor: pointer; }
        .stage-note { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); max-width: 80%; margin: 0; text-align: center; color: rgb(255 255 255 / .85); font-size: 1rem; }
        .stage-top { position: absolute; top: 14px; left: 14px; right: 14px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 8px; pointer-events: none; }
        .stage-top > * { pointer-events: auto; }
        .stage-bottom { position: absolute; left: 14px; right: 14px; bottom: 14px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; pointer-events: none; }
        .stage-bottom > * { pointer-events: auto; }
        .glass { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px; padding: 4px; border-radius: 14px; color: #fff; background: rgb(9 26 49 / .58); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .12); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); }
        .glass button { padding: 8px 13px; border: 0; border-radius: 10px; font-size: .9rem; font-weight: 600; color: rgb(255 255 255 / .86); background: none; cursor: pointer; }
        .glass button:hover { color: #fff; background: rgb(255 255 255 / .1); }
        .glass button[aria-pressed="true"] { color: var(--navy-deep); background: var(--sky); }
        .glass button:disabled { opacity: .4; cursor: default; }
        .legend { gap: 12px; padding: 8px 12px; font-size: .82rem; color: rgb(255 255 255 / .88); }
        .legend i { display: inline-block; width: 11px; height: 11px; border-radius: 3px; margin-right: 6px; vertical-align: -1px; }
        .legend .is-bad { background: #ef4444; }
        .legend .is-good { background: #3b82f6; }
        .legend .is-gap { background: rgb(143 199 255 / .35); box-shadow: inset 0 0 0 1px var(--sky); }
        .hint { margin: 0; padding: 6px 12px; border-radius: 999px; font-size: .82rem; color: rgb(255 255 255 / .8); background: rgb(9 26 49 / .45); }
        .step-title { margin: 0; padding: 8px 14px; border-radius: 12px; color: #fff; background: rgb(9 26 49 / .58); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); font-family: var(--display); font-size: 1.05rem; line-height: 1.3; }
        .step-title small { display: block; font-family: "Inter", sans-serif; font-size: .78rem; font-weight: 600; color: var(--sky); }
        .time-chip { margin: 0; padding: 6px 12px; border-radius: 999px; font-size: .85rem; font-weight: 600; color: var(--navy-deep); background: var(--sky); }

        /* Al costado: lo que tiene la pieza tocada, o el paso a paso del implante. */
        .side { min-width: 0; background: #fff; border-radius: 22px; padding: 22px 24px; box-shadow: 0 0 0 1px rgb(16 41 79 / .06), 0 1px 2px rgb(16 41 79 / .04), 0 12px 32px -20px rgb(16 41 79 / .28); }
        .side h2 { margin: 0; font-size: 1.35rem; line-height: 1.25; }
        .side .sub { margin: 2px 0 0; color: var(--muted); font-size: .95rem; }
        .side .kicker { margin: 0 0 2px; font-size: .85rem; font-weight: 700; color: var(--brand); }
        .counts { display: flex; flex-wrap: wrap; gap: 6px; margin: 14px 0 4px; }
        .count { display: inline-flex; align-items: baseline; gap: 6px; padding: 4px 12px; border-radius: 999px; background: var(--porcelain); color: var(--muted); font-size: .9rem; }
        .count b { font-size: 1.1rem; color: var(--ink); }
        .count.is-bad b { color: var(--bad); }
        .count.is-good b { color: var(--good); }
        .tooth-list { margin: 14px 0 0; padding: 0; list-style: none; display: grid; gap: 6px; }
        .tooth-list button { width: 100%; display: flex; align-items: center; gap: 12px; padding: 10px 12px; border: 0; border-radius: 12px; text-align: left; color: var(--ink); background: var(--porcelain); cursor: pointer; }
        .tooth-list button:hover { background: #e8eef6; }
        .tooth-num { flex: none; min-width: 2.6rem; padding: 2px 8px; border-radius: 8px; text-align: center; font-weight: 800; font-variant-numeric: tabular-nums; color: #fff; background: var(--bad); }
        .tooth-num.is-good { background: var(--good); }
        .tooth-num.is-gap { color: var(--brand); background: #dbeafe; }
        .tooth-list span:last-child { font-size: .92rem; line-height: 1.35; }
        .finding { margin-top: 16px; padding-top: 14px; border-top: 1px solid var(--line); }
        .finding p { margin: 0; }
        .finding .what { font-size: 1.05rem; font-weight: 650; }
        .finding dl { margin: 8px 0 0; display: grid; gap: 8px; }
        .finding dt { font-size: .85rem; font-weight: 700; }
        .finding dd { margin: 2px 0 0; color: var(--muted); font-size: .95rem; }
        .finding .is-risk dt { color: var(--risk); }
        .finding .is-fix dt { color: var(--brand); }
        .treated { margin: 16px 0 0; padding: 12px 14px; border-radius: 12px; color: #1e3a8a; background: #eff6ff; font-size: .95rem; }
        .treated p { margin: 0; }
        .treated p + p { margin-top: 4px; }
        .clean { margin: 16px 0 0; color: var(--muted); }
        .appointment { display: flex; flex-direction: column; gap: 2px; margin: 16px 0 0; padding: 12px 14px; border-radius: 12px; background: #f0f7ee; color: #14532d; font-size: .95rem; }
        .appointment span { font-size: .8rem; font-weight: 600; color: #166534; }
        .side-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 18px; }
        .side-actions button { padding: 9px 14px; border: 0; border-radius: 10px; font-size: .92rem; font-weight: 600; color: var(--brand); background: #e8f0fa; cursor: pointer; }
        .side-actions button.is-primary { color: #fff; background: var(--navy); }

        .steps { margin: 16px 0 0; padding: 0; list-style: none; display: grid; gap: 6px; }
        .steps button { width: 100%; display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 2px 12px; align-items: center; padding: 10px 12px; border: 0; border-radius: 12px; text-align: left; color: var(--ink); background: none; cursor: pointer; }
        .steps button:hover { background: var(--porcelain); }
        .steps .num { grid-row: span 2; align-self: start; display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 999px; font-size: .85rem; font-weight: 700; color: var(--brand); background: #e4edf8; }
        .steps .title { font-weight: 650; }
        .steps .text { display: none; color: var(--muted); font-size: .92rem; line-height: 1.5; }
        .steps .badge { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; font-size: .75rem; font-weight: 700; color: #fff; background: var(--navy); vertical-align: 1px; }
        .steps li.is-done .num { color: #fff; background: var(--brand); }
        .steps li.is-shown button { background: var(--porcelain); box-shadow: inset 0 0 0 2px var(--brand); }
        .steps li.is-shown .num { color: #fff; background: var(--navy); }
        .steps li.is-shown .text { display: block; }

        .fallback { margin: 0; padding: 0; list-style: none; }

        @media (max-width: 1080px) {
            .layout { grid-template-columns: minmax(0, 1fr); }
        }
        @media (max-width: 640px) {
            body { font-size: 16px; }
            .bar { padding: 10px 12px; }
            .bar-actions #full { display: none; }
            main { padding: 16px 10px 36px; gap: 14px; }
            .hello h1 { font-size: 1.65rem; }
            .tabs { width: 100%; }
            .tabs button { flex: 1; padding: 8px 8px; }
            .stage { aspect-ratio: auto; height: min(72vh, 560px); min-height: 380px; border-radius: 18px; }
            .stage-top { top: 10px; left: 10px; right: 10px; }
            .stage-bottom { left: 10px; right: 10px; bottom: 10px; }
            .glass button { padding: 7px 10px; font-size: .85rem; }
            .legend { font-size: .78rem; gap: 8px; }
            .hint { display: none; }
            .side { padding: 18px 16px; border-radius: 18px; }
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
        <a href="{{ $backUrl }}" id="back">Volver</a>
    </div>
</div>

<main>
    <header class="hello">
        <div>
            <h1>{{ $patient->short_name }}</h1>
            <p>Su boca en 3D. Gírela para verla por todos lados.</p>
        </div>
        @if ($mouth['implant'])
            <div class="tabs" role="tablist" aria-label="Qué ver">
                <button type="button" role="tab" id="tab-mouth" aria-selected="true" aria-controls="stage" data-mode="mouth">Su boca</button>
                <button type="button" role="tab" id="tab-implant" aria-selected="false" aria-controls="stage" data-mode="implant">{{ $mouth['implant']['current'] === null ? 'Cómo es un implante' : 'Su implante, paso a paso' }}</button>
            </div>
        @endif
    </header>

    <div class="layout">
        <section class="stage" id="stage" aria-label="Modelo en 3D">
            <canvas id="scene" tabindex="0" aria-label="Su boca en 3D. Use las flechas para girarla y los botones + y - para acercar."></canvas>
            <p class="stage-note" id="stage-note">Cargando el modelo en 3D…</p>

            <div class="stage-top">
                <div class="glass" id="views" role="group" aria-label="Cómo verla" hidden>
                    <button type="button" data-view="front" aria-pressed="true">De frente</button>
                    <button type="button" data-view="upper" aria-pressed="false">Arriba</button>
                    <button type="button" data-view="lower" aria-pressed="false">Abajo</button>
                    <button type="button" data-open>Abrir la boca</button>
                </div>
                <p class="step-title" id="step-title" hidden></p>
                <p class="time-chip" id="time-chip" hidden></p>
            </div>

            <div class="stage-bottom">
                <p class="glass legend" id="legend" hidden>
                    <span><i class="is-bad"></i>Por tratar</span>
                    <span><i class="is-good"></i>Tratado</span>
                    <span><i class="is-gap"></i>La pieza que falta</span>
                </p>
                <div class="glass" id="step-controls" role="group" aria-label="Pasos" hidden>
                    <button type="button" data-step="prev">Anterior</button>
                    <button type="button" data-step="next">Siguiente</button>
                    <button type="button" data-step="play">Verlo de corrido</button>
                </div>
                <p class="hint" id="hint" hidden></p>
            </div>
        </section>

        <aside class="side" id="side" aria-live="polite">
            {{-- Sin JavaScript o sin 3D: lo que tiene cada pieza, en lista. El modelo lo reemplaza al cargar. --}}
            <h2>Lo que tiene cada pieza</h2>
            @if (! $mouth['hasOdontogram'])
                <p class="clean">Todavía no hay odontograma. El modelo muestra una boca de ejemplo.</p>
            @elseif ($withFindings->isEmpty())
                <p class="clean">Su odontograma no tiene nada anotado.</p>
            @else
                <ul class="fallback">
                    @foreach ($withFindings as $tooth)
                        <li class="finding">
                            <p class="kicker">Pieza {{ $tooth['n'] }}</p>
                            <p class="what">{{ $tooth['place'] }}</p>
                            @foreach ($tooth['findings'] as $finding)
                                <p>{{ $finding['what'] }}</p>
                            @endforeach
                            @foreach ($tooth['treated'] as $treated)
                                <p>{{ $treated }}</p>
                            @endforeach
                        </li>
                    @endforeach
                </ul>
            @endif
        </aside>
    </div>
</main>

<script type="application/json" id="mouth-data">@json([...$mouth, 'openImplant' => $openImplant])</script>
<script>
    (() => {
        const full = document.getElementById('full');

        // Pantalla completa: para girar la pantalla hacia el paciente sin barras del navegador.
        if (document.documentElement.requestFullscreen) {
            full.hidden = false;
            full.addEventListener('click', () => document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen());
            document.addEventListener('fullscreenchange', () => {
                full.textContent = document.fullscreenElement ? 'Salir de pantalla completa' : 'Pantalla completa';
            });
        }

        // Si se abrió desde "Mostrar al paciente", se vuelve ahí; si se abrió en otra pestaña, se cierra.
        document.getElementById('back').addEventListener('click', (event) => {
            const fromThisPanel = document.referrer.startsWith(location.origin);

            if (fromThisPanel && history.length > 1) {
                event.preventDefault();
                history.back();
            } else if (history.length === 1) {
                event.preventDefault();
                const href = event.currentTarget.href;
                window.close();
                setTimeout(() => { location.href = href; }, 200);
            }
        });
    })();
</script>
<script type="module" src="{{ asset('js/mouth-3d.js') }}?v={{ @filemtime(public_path('js/mouth-3d.js')) }}"></script>
</body>
</html>
