@use('App\Filament\Resources\Patients\PatientResource')
@use('App\Support\Money')
{{--
    Seguimiento del período, en Dinero en espera: cuántos contactos, cuántos volvieron y lo que pagaron desde entonces;
    qué pasó y por qué no les interesa; y cada contacto con su nombre y lo que hizo después. Con un doctor elegido no
    se muestra: el seguimiento es de todo el consultorio.
--}}
<x-filament-widgets::widget>
    @if ($rows !== null)
        <x-filament::section heading="Seguimiento" :description="$period->label().': a quién se contactó desde «Por hacer hoy», qué pasó y cuánto volvió.'">
            <dl class="followup-figures">
                <div>
                    <dt>Contactos</dt>
                    <dd>{{ $summary['contacted'] }}</dd>
                </div>
                <div>
                    <dt>Volvieron</dt>
                    <dd>{{ $summary['came_back'] }}</dd>
                </div>
                <div>
                    <dt>Pagaron desde el contacto</dt>
                    <dd>{{ Money::format($summary['recovered']) }}</dd>
                </div>
            </dl>

            @if ($summary['results'] !== [])
                <p class="followup-line">Qué pasó: {{ collect($summary['results'])->map(fn (int $count, string $label) => mb_strtolower($label).' ('.$count.')')->join(', ', ' y ') }}.</p>
            @endif
            @if ($summary['reasons'] !== [])
                <p class="followup-line">Por qué no les interesa: {{ collect($summary['reasons'])->map(fn (int $count, string $label) => mb_strtolower($label).' ('.$count.')')->join(', ', ' y ') }}.</p>
            @endif

            <div class="earnings-scroll" tabindex="0" role="region" aria-label="Contactos de seguimiento">
                <table class="report-table report-stack">
                    <thead>
                        <tr>
                            <th scope="col">Contacto</th>
                            <th scope="col">Paciente</th>
                            <th scope="col">Por</th>
                            <th scope="col">Qué pasó</th>
                            <th scope="col">Después</th>
                            <th scope="col" class="num">Pagó</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td>{{ $row['last_at']->format('d/m') }}</td>
                                <td class="is-lead"><a href="{{ PatientResource::getUrl('view', ['record' => $row['patient']]) }}" class="report-link">{{ $row['patient']->full_name }}</a></td>
                                <td>{{ $row['topic']->getLabel() }}</td>
                                <td>
                                    @if ($row['result'])
                                        {{ $row['result']->result->getLabel() }}{{ $row['result']->reason ? ': '.mb_strtolower($row['result']->reason->getLabel()) : '' }}
                                        @if ($row['result']->note)
                                            <br><small class="report-muted">{{ $row['result']->note }}</small>
                                        @endif
                                    @else
                                        Se le escribió por WhatsApp
                                    @endif
                                </td>
                                <td>{{ $row['came_back'] ?? 'Todavía no volvió' }}</td>
                                <td class="num">{{ $row['paid'] > 0 ? Money::format($row['paid']) : '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="empty">Nadie se contactó en este período. Cada contacto se cierra con «Resultado» en «Por hacer hoy», y el WhatsApp de seguimiento cuenta solo.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
