{{--
    La mitad azul de las pantallas de entrada: el nombre de la clínica, su frase y el dibujo de un implante con su
    corona, hecho con las mismas formas del odontograma (pieza 36), en líneas celestes sobre el azul del recetario.
--}}
@php
    $info = app(\App\Services\Web\ClinicInfo::class);
    $slogan = \App\Models\Setting::get('clinic.slogan');
    $molar = \App\Support\ToothDrawing::shape(36);
    $neighbor = \App\Support\ToothDrawing::shape(37);
@endphp
<aside class="auth-aside">
    <div class="auth-aside-brand">
        <span class="brand-mark">{{ \App\Support\TreatmentIcon::svg('tooth') }}</span>
        <span class="auth-aside-name">{{ $info->name() }}</span>
    </div>

    <figure class="auth-aside-art" aria-hidden="true">
        <svg viewBox="-34 -12 98 92" fill="none" stroke-linecap="round" stroke-linejoin="round">
            {{-- El hueso y la encía: dos líneas suaves. --}}
            <path d="M -34,28 C -10,24 40,24 64,28" stroke="#8fc7ff" stroke-opacity=".28" stroke-width=".5" />
            <path d="M -34,33 C -10,30 40,30 64,33" stroke="#8fc7ff" stroke-opacity=".16" stroke-width=".5" stroke-dasharray="1.2 1.6" />
            {{-- La pieza vecina, entera, apenas marcada. --}}
            <g transform="translate(38,0) scale(1,-1)" stroke="#8fc7ff" stroke-width=".45">
                <path d="{{ $neighbor['roots'] }}" stroke-opacity=".22" />
                <path d="{{ $neighbor['crown'] }}" stroke-opacity=".34" fill="#8fc7ff" fill-opacity=".04" />
            </g>
            {{-- El implante con sus roscas, el pilar y la corona nueva. --}}
            <g transform="scale(1,-1)" stroke="#bfe0ff" stroke-width=".55">
                <path d="{{ $molar['implant'] }}" fill="#8fc7ff" fill-opacity=".08" />
                @foreach ($molar['threads'] as [$x1, $y1, $x2, $y2])
                    <line x1="{{ $x1 }}" y1="{{ $y1 }}" x2="{{ $x2 }}" y2="{{ $y2 }}" stroke-opacity=".7" />
                @endforeach
                <path d="{{ $molar['crown'] }}" fill="#ffffff" fill-opacity=".07" stroke="#ffffff" stroke-opacity=".85" />
            </g>
            <path d="M -8,25 L -5.6,13 Q 0,11.5 5.6,13 L 8,25" stroke="#bfe0ff" stroke-opacity=".6" stroke-width=".5" stroke-dasharray="1 1.2" />
        </svg>
    </figure>

    <div class="auth-aside-text">
        @if (filled($slogan))
            <p class="auth-aside-slogan">{{ $slogan }}</p>
        @endif
        <p class="auth-aside-note">El panel de la clínica: la agenda del día, las historias clínicas, los cobros y la caja, en un solo lugar.</p>
    </div>

    @if ($address = $info->fullAddress())
        <p class="auth-aside-address">{{ $address }}</p>
    @endif
</aside>
