@use('App\Enums\PatientDocumentType')
@use('App\Enums\Sex')
{{--
    Documento para el paciente, lleno con sus datos y los del doctor: constancia de atención, orden de radiografía
    o tomografía, derivación o descanso médico. El texto de cada uno lo revisa el doctor antes de usarlo.
--}}
@php
    $female = $patient->sex === Sex::Female;
    $patientWord = $female ? 'la paciente' : 'el paciente';
    $identified = $patient->document_number ? ', identificad'.($female ? 'a' : 'o').' con '.($patient->document_type?->getLabel() ?? 'documento').' '.$patient->document_number : '';
    $day = fn (string $date) => \Illuminate\Support\Carbon::parse($date)->translatedFormat('j \d\e F \d\e Y');
@endphp
<x-print-layout :title="$type->title()" size="A5" :doctor="$doctor" :patient="$patient" :date="$document->issued_at" :details="['Teléfono' => $phone]">
    <style>
        .body { font-size: 1rem; line-height: 1.7; margin: 8px 0 0; text-align: justify; }
        .fields { display: grid; grid-template-columns: 9.5rem 1fr; gap: 8px 14px; margin: 4px 0 0; }
        .fields dt { color: var(--muted); font-size: .85rem; }
        .fields dd { margin: 0; font-weight: 600; white-space: pre-line; }
        .note { margin-top: 16px; padding: 10px 12px; border-left: 3px solid var(--brand); background: #f1f5f9; white-space: pre-line; }
        .slogan { margin-top: 18px; padding-top: 8px; border-top: 2px solid var(--brand); text-align: center; font-style: italic; color: var(--brand); }
    </style>

    @switch($type)
        @case(PatientDocumentType::Attendance)
            <p class="body">
                Se deja constancia de que {{ $patientWord }} <strong>{{ $patient->full_name }}</strong>{{ $identified }},
                fue atendid{{ $female ? 'a' : 'o' }} en este consultorio el {{ $document->issued_at->translatedFormat('l j \d\e F \d\e Y') }},
                de {{ $data['from'] ?? '' }} a {{ $data['to'] ?? '' }} horas.
            </p>
            <p class="body">
                @if (filled($data['for'] ?? null))
                    Se expide a su solicitud para presentarla en {{ $data['for'] }}.
                @else
                    Se expide a solicitud de{{ $female ? ' la interesada' : 'l interesado' }} para los fines que estime conveniente.
                @endif
            </p>
            @break

        @case(PatientDocumentType::Imaging)
            <dl class="fields">
                <dt>Examen</dt><dd>{{ $data['exam'] ?? '' }}</dd>
                <dt>Zona o piezas</dt><dd>{{ $data['area'] ?? '' }}</dd>
                <dt>Motivo</dt><dd>{{ $data['reason'] ?? '' }}</dd>
            </dl>
            @if (filled($data['notes'] ?? null))
                <p class="note">{{ $data['notes'] }}</p>
            @endif
            <p class="body">Por favor, entregar las imágenes en formato digital o con su enlace para verlas en la consulta.</p>
            @break

        @case(PatientDocumentType::Referral)
            <p class="body">
                Derivo a {{ $patientWord }} <strong>{{ $patient->full_name }}</strong>{{ $identified }} a
                <strong>{{ $data['specialty'] ?? '' }}</strong>@if (filled($data['to'] ?? null)) ({{ $data['to'] }})@endif para su evaluación y tratamiento.
            </p>
            <dl class="fields">
                <dt>Motivo</dt><dd>{{ $data['reason'] ?? '' }}</dd>
                @if (filled($data['summary'] ?? null))
                    <dt>Lo encontrado y lo hecho</dt><dd>{{ $data['summary'] }}</dd>
                @endif
            </dl>
            <p class="body">Agradeceré su respuesta con lo que encuentre y lo que indique.</p>
            @break

        @case(PatientDocumentType::RestNote)
            @php($days = (int) ($data['days'] ?? 1))
            @php($from = (string) ($data['from'] ?? $document->issued_at->toDateString()))
            <p class="body">
                Certifico que {{ $patientWord }} <strong>{{ $patient->full_name }}</strong>{{ $identified }},
                requiere descanso médico de <strong>{{ $days }} {{ $days === 1 ? 'día' : 'días' }}</strong>,
                desde el {{ $day($from) }} hasta el {{ $day(\Illuminate\Support\Carbon::parse($from)->addDays($days - 1)->toDateString()) }}, inclusive.
            </p>
            <dl class="fields">
                <dt>Diagnóstico</dt><dd>{{ $data['diagnosis'] ?? '' }}</dd>
            </dl>
            @break
    @endswitch

    <x-slot:footer>
        <div class="signatures">
            <div class="signature">
                {{ $doctor->name }}<br>
                <span class="muted">{{ $doctor->cop_number ? 'C.O.P. '.$doctor->cop_number : 'Firma y sello' }}</span>
            </div>
        </div>
        @if (filled($slogan))
            <p class="slogan">{{ $slogan }}</p>
        @endif
    </x-slot:footer>
</x-print-layout>
