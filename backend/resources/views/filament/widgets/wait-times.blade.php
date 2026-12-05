{{--
    La espera para pasar a consulta: el período arriba (cuántas atenciones se midieron, la demora promedio, el rato en
    sala y cuántos esperaron de más), y debajo, sin doctor elegido, doctor por doctor, y día por día (mes por mes si el
    período es largo). Un día sin ninguna medida también sale: así se ve qué día no se marcó la llegada.
--}}
@php
    $minutes = fn (?int $value) => $value === null ? '—' : \App\Support\Dates::duration($value);
@endphp
<x-filament-widgets::widget>
    <x-filament::section heading="Espera del período" :description="$period->label().'. La demora se cuenta desde la hora de la cita, o desde que llegó si llegó tarde: quien llega temprano no suma demora.'">
        @if ($summary['attended'] === 0)
            <p class="followup-line">No hubo atenciones en este período.</p>
        @else
            <dl class="followup-figures">
                <div>
                    <dt>Atenciones medidas</dt>
                    <dd>{{ $summary['measured'] }} de {{ $summary['attended'] }}</dd>
                </div>
                <div>
                    <dt>Demora promedio</dt>
                    <dd>{{ $minutes($summary['delay']) }}</dd>
                </div>
                <div>
                    <dt>En sala, en promedio</dt>
                    <dd>{{ $minutes($summary['in_room']) }}</dd>
                </div>
                <div>
                    <dt>Esperaron {{ $longWait }} o más</dt>
                    <dd>{{ $summary['long'] }}</dd>
                </div>
            </dl>

            @if ($unmeasured)
                <p class="followup-line">{{ $unmeasured }}</p>
            @endif

            @foreach (array_filter(['Doctor' => $doctors, ($byMonth ? 'Mes' : 'Día') => $days]) as $by => $rows)
                @if ($by !== 'Doctor' && $longest)
                    <p class="followup-line">{{ $longest }}</p>
                @endif

                <div @class(['earnings-scroll', 'earnings-period' => $by !== 'Doctor']) tabindex="0" role="region" aria-label="Espera por {{ mb_strtolower($by) }}">
                    <table class="report-table">
                        <thead>
                            <tr>
                                <th scope="col">{{ $by }}</th>
                                <th scope="col" class="num">Medidas</th>
                                <th scope="col" class="num">Demora promedio</th>
                                <th scope="col" class="num">{{ $longWait }} o más</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <th scope="row" class="is-lead">{{ $row['doctor'] ?? $row['label'] }}</th>
                                    <td class="num">{{ $row['measured'] }} de {{ $row['attended'] }}</td>
                                    <td class="num">{{ $minutes($row['delay']) }}</td>
                                    <td class="num">{{ $row['long'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
