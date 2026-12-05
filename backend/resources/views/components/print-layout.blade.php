{{-- details: más datos del paciente para la hoja, como ['Teléfono' => '987 654 321']. --}}
{{-- actions: botones extra en la barra (no salen impresos); autoPrint: abrir el diálogo de imprimir al cargar. --}}
@props(['title', 'size' => 'A4', 'doctor' => null, 'patient' => null, 'date' => null, 'details' => [], 'autoPrint' => true])
@php
    $info = app(\App\Services\Web\ClinicInfo::class);
    $clinic = $info->name();
    $logo = $info->logoUrl();
    $legal = $info->legalLine();
    $contact = collect([
        $info->fullAddress(),
        $info->whatsapp() ? 'WhatsApp '.\App\Support\Phone::display($info->whatsapp()) : null,
        $info->phone() ? 'Tel. '.$info->phone() : null,
    ])->filter();
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }}{{ $patient ? ' · '.$patient->full_name : '' }}</title>
    <style>
        /*
         * La hoja de la clínica: el membrete con la marca (el logo subido o el diente de la web) y el nombre en la
         * Poppins de la página web; el resto en Inter, que se lee bien chico y en tablas. Los colores son el azul del
         * recetario y su tinta; los títulos y las etiquetas van sin mayúsculas sostenidas, como en el panel.
         */
        @font-face { font-family: "Inter"; font-style: normal; font-weight: 100 900; font-display: swap; src: url("{{ asset('fonts/inter-latin.woff2') }}") format("woff2"); }
        @font-face { font-family: "Poppins"; font-style: normal; font-weight: 400; font-display: swap; src: url("{{ asset('fonts/poppins-latin-400.woff2') }}") format("woff2"); }
        @font-face { font-family: "Poppins"; font-style: normal; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/poppins-latin-700.woff2') }}") format("woff2"); }
        @page { size: {{ $size }}; margin: 12mm; }
        :root { --brand: #1e4f91; --brand-ink: #10294f; --ink: #0f172a; --muted: #4f5f78; --line: #d5dde8; --hairline: #e6ebf2; --tint: #f4f7fb; --gray-600: #4b5563; --primary-100: #dbe6f4; --display: "Poppins", "Inter", system-ui, sans-serif; }
        * { box-sizing: border-box; }
        /* Que salgan los colores (puntos rojo / azul, fondos) también al imprimir. */
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; font: 14px/1.5 "Inter", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: #e8edf4; }
        .sheet { background: #fff; margin: 28px auto; padding: 14mm; max-width: {{ $size === 'A5' ? '148mm' : '210mm' }}; min-height: {{ $size === 'A5' ? '210mm' : '297mm' }}; border-radius: 4px; box-shadow: 0 0 0 1px rgb(16 41 79 / .06), 0 18px 48px -18px rgb(16 41 79 / .35); display: flex; flex-direction: column; }
        header { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; border-bottom: 2px solid var(--brand); padding-bottom: 12px; margin-bottom: 18px; }
        .clinic { font-family: var(--display); font-size: 1.3rem; line-height: 1.2; font-weight: 700; letter-spacing: -.015em; color: var(--brand-ink); text-wrap: balance; }
        .clinic-block { display: flex; align-items: center; gap: 12px; flex: 1 1 auto; min-width: 0; }
        .clinic-logo { max-height: 56px; max-width: 140px; object-fit: contain; }
        /* Sin logo subido: el diente de la página web en su cuadrito azul, como en el panel. */
        .clinic-mark { display: grid; place-items: center; flex: none; width: 42px; height: 42px; border-radius: 11px; background: linear-gradient(150deg, #2a64ad, var(--brand) 60%, var(--brand-ink)); color: #fff; }
        .clinic-mark svg { width: 25px; height: 25px; stroke-width: 1.8; }
        /*
         * En A5 (receta, constancia, certificados) el membrete va centrado, como en un recetario: la marca y el nombre
         * de la clínica, su dirección y, debajo, el doctor en una línea. Lado a lado no entraban sin partir los nombres.
         */
        .sheet.is-a5 header { flex-direction: column; align-items: center; gap: 2px; text-align: center; }
        .sheet.is-a5 .clinic-block { flex: none; flex-direction: column; gap: 6px; }
        .sheet.is-a5 .clinic-block > div { display: grid; justify-items: center; }
        .sheet.is-a5 .clinic { font-size: 1.2rem; }
        .sheet.is-a5 .clinic-mark { width: 34px; height: 34px; border-radius: 10px; }
        .sheet.is-a5 .clinic-mark svg { width: 20px; height: 20px; }
        .sheet.is-a5 .doctor { display: flex; flex-wrap: wrap; justify-content: center; gap: 0 .3em; max-width: none; margin-top: 6px; text-align: center; }
        .sheet.is-a5 .doctor > strong { flex-basis: 100%; }
        .sheet.is-a5 .doctor > .muted + .muted::before { content: "·"; margin-inline-end: .3em; }
        .muted { color: var(--muted); font-size: .85rem; }
        .nowrap { white-space: nowrap; }
        /* El nombre del doctor entero en una línea si entra (en A5 se partía en dos aunque sobraba lugar a la izquierda). */
        .doctor { flex: 0 0 auto; max-width: 52%; text-align: right; font-size: .9rem; line-height: 1.4; text-wrap: balance; }
        .doctor strong { display: block; color: var(--brand-ink); }
        .doctor .muted { font-size: .8rem; }
        h1 { font-family: var(--display); font-size: 1.3rem; line-height: 1.25; font-weight: 700; letter-spacing: -.01em; color: var(--brand-ink); margin: 0 0 12px; }
        .patient { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 6px 16px; padding: 10px 12px; background: var(--tint); border: 1px solid var(--hairline); border-radius: 8px; margin-bottom: 18px; font-weight: 500; }
        .patient span { display: block; font-size: .72rem; font-weight: 400; color: var(--muted); }
        main { flex: 1; }
        footer { margin-top: 24px; }
        .signatures { display: flex; justify-content: space-around; gap: 24px; margin-top: 48px; }
        .signature { min-width: 180px; text-align: center; border-top: 1px solid #94a3b8; padding-top: 6px; font-size: .85rem; font-weight: 500; }
        .signature .muted { font-weight: 400; font-size: .8rem; }
        table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
        th, td { padding: 7px 8px; border-bottom: 1px solid var(--hairline); text-align: left; vertical-align: top; }
        th { font-size: .75rem; font-weight: 600; color: var(--muted); border-bottom-color: var(--line); }
        td.num, th.num { text-align: right; white-space: nowrap; }
        .toolbar { position: sticky; top: 0; z-index: 1; display: flex; justify-content: center; gap: 10px; padding: 12px; background: #123361; box-shadow: 0 1px 0 rgb(255 255 255 / .08) inset, 0 6px 18px -10px rgb(11 31 58 / .6); }
        .toolbar button { font: inherit; font-weight: 600; padding: 9px 16px; border-radius: 10px; border: 0; cursor: pointer; background: #fff; color: var(--brand-ink); box-shadow: 0 1px 2px rgb(0 0 0 / .2); }
        .toolbar button.secondary { background: rgb(255 255 255 / .1); color: #fff; box-shadow: inset 0 0 0 1px rgb(255 255 255 / .2); }
        .toolbar button:focus-visible { outline: 2px solid #8fc7ff; outline-offset: 2px; }
        .toolbar form { margin: 0; }
        .toolbar .note { align-self: center; color: #cbd5e1; font-size: .9rem; }
        /* En el celular la hoja ocupa la pantalla: sin márgenes de papel, y una tabla ancha se desliza dentro de la hoja. */
        @media screen and (max-width: 640px) {
            .sheet { margin: 0; padding: 16px; min-height: auto; border-radius: 0; box-shadow: none; }
            header { flex-direction: column; gap: 6px; }
            .doctor { max-width: none; text-align: left; }
            .nowrap { white-space: normal; }
            main { overflow-x: auto; }
            th, td { padding: 6px 4px; }
            .signatures { flex-wrap: wrap; }
            .signature { min-width: 130px; flex: 1; }
            /* Las tablas que en papel van de a dos (cierre, ingresos) aquí van una debajo de otra. */
            .sheet .tables { grid-template-columns: minmax(0, 1fr); }
            .sheet .tables > * { overflow-x: auto; }
            .sheet dl { grid-template-columns: 110px 1fr; }
            .toolbar { flex-wrap: wrap; gap: 8px; padding: 8px; }
            .toolbar button { padding: 10px 14px; }
        }
        @media print {
            body { background: #fff; }
            .sheet { margin: 0; padding: 0; border-radius: 0; box-shadow: none; max-width: none; min-height: auto; }
            .toolbar { display: none; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button type="button" onclick="window.print()">Imprimir o guardar PDF</button>
    {{ $actions ?? '' }}
    <button type="button" class="secondary" onclick="window.close()">Cerrar</button>
</div>
<div @class(['sheet', 'is-a5' => $size === 'A5'])>
    <header>
        {{-- El logo del consultorio (el de Página web) va junto al nombre; la razón social y el RUC, debajo. --}}
        <div class="clinic-block">
            @if ($logo)
                <img class="clinic-logo" src="{{ $logo }}" alt="">
            @else
                <span class="clinic-mark">{{ \App\Support\TreatmentIcon::svg('tooth') }}</span>
            @endif
            <div>
                <div class="clinic">{{ $clinic }}</div>
                @if ($legal)
                    <div class="muted">{{ $legal }}</div>
                @endif
                @if ($contact->isNotEmpty())
                    {{-- Si no entra en una línea, se corta entre un dato y otro: nunca a mitad del WhatsApp. --}}
                    <div class="muted">
                        @foreach ($contact as $part)
                            <span class="nowrap">{{ $part }}</span>@unless ($loop->last) · @endunless
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
        @if ($doctor)
        <div class="doctor">
            <strong>{{ $doctor->name }}</strong>
            @if ($doctor->specialty)
                <div class="muted">{{ $doctor->specialty }}</div>
            @endif
            @php($registration = collect([$doctor->cop_number ? 'C.O.P. '.$doctor->cop_number : null, $doctor->rne_number ? 'R.N.E. '.$doctor->rne_number : null])->filter()->implode(' · '))
            @if ($registration !== '')
                <div class="muted">{{ $registration }}</div>
            @endif
        </div>
        @endif
    </header>

    <h1>{{ $title }}</h1>

    @if ($patient)
    <div class="patient">
        <div><span>Paciente</span>{{ $patient->full_name }}</div>
        @if ($patient->age !== null)
            <div><span>Edad</span>{{ $patient->age }} años</div>
        @endif
        @if ($patient->document_number)
            <div><span>{{ $patient->document_type?->getLabel() ?? 'Documento' }}</span>{{ $patient->document_number }}</div>
        @endif
        <div><span>Fecha</span>{{ ($date ?? now())->format('d/m/Y') }}</div>
        @foreach (array_filter($details) as $label => $value)
            <div><span>{{ $label }}</span>{{ $value }}</div>
        @endforeach
    </div>
    @endif

    <main>{{ $slot }}</main>

    <footer>{{ $footer ?? '' }}</footer>
</div>
@if ($autoPrint)
<script>
    // Abrir la hoja ya es pedir imprimirla: se muestra el diálogo de una vez.
    window.addEventListener('load', () => setTimeout(() => window.print(), 300));
</script>
@endif
</body>
</html>
