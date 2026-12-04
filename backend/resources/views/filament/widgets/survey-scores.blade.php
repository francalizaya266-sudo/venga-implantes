{{--
    La nota de la encuesta de una pregunta: el período arriba (cuántas respondieron, la nota promedio, cuántos nos
    recomiendan y cuántos no), y debajo mes por mes y, sin doctor elegido, doctor por doctor.
--}}
@php
    $share = fn (?int $percent) => $percent === null ? '—' : $percent.' %';
    $average = fn (?float $value) => $value === null ? '—' : number_format($value, 1);
@endphp
<x-filament-widgets::widget>
    <x-filament::section heading="Nota del período" :description="$period->label().', por el día de la atención.'">
        @unless ($isOn)
            <p class="followup-line">
                La encuesta está apagada: no se está enviando.
                @if ($settingsUrl)
                    Se enciende en <a href="{{ $settingsUrl }}" class="report-link">Ajustes › Avisos</a>.
                @endif
            </p>
        @endunless

        <dl class="followup-figures">
            <div>
                <dt>Respondieron</dt>
                <dd>{{ $summary['answered'] }} de {{ $summary['sent'] }}</dd>
            </div>
            <div>
                <dt>Nota promedio</dt>
                <dd>{{ $average($summary['average']) }}</dd>
            </div>
            <div>
                <dt>Nos recomiendan (9 o 10)</dt>
                <dd>{{ $share($summary['recommends']) }}</dd>
            </div>
            <div>
                <dt>No nos recomendarían (6 o menos)</dt>
                <dd>{{ $share($summary['low']) }}</dd>
            </div>
        </dl>

        {{-- Doctor por doctor (sin doctor elegido) y mes por mes, si ya hay más de un mes. --}}
        @foreach (array_filter(['Doctor' => $doctors, 'Mes' => count($months) > 1 ? $months : []]) as $by => $rows)
            <div class="earnings-scroll" tabindex="0" role="region" aria-label="Nota de la encuesta por {{ mb_strtolower($by) }}">
                <table class="report-table">
                    <thead>
                        <tr>
                            <th scope="col">{{ $by }}</th>
                            <th scope="col" class="num">Respondieron</th>
                            <th scope="col" class="num">Nota promedio</th>
                            <th scope="col" class="num">9 o 10</th>
                            <th scope="col" class="num">6 o menos</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row" class="is-lead">{{ $row['doctor'] ?? $row['label'] }}</th>
                                <td class="num">{{ $row['answered'] }} de {{ $row['sent'] }}</td>
                                <td class="num">{{ $average($row['average']) }}</td>
                                <td class="num">{{ $share($row['recommends']) }}</td>
                                <td class="num">{{ $share($row['low']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    </x-filament::section>
</x-filament-widgets::widget>
