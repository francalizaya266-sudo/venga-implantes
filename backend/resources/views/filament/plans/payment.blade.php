@use('App\Support\Money')
{{-- El pago de un plan aceptado: cuánto suma, cuánto lleva pagado, lo que ya debe y lo que falta; debajo, lo que firmó y su cronograma. --}}
<div class="plan-money">
    <dl class="plan-money-figures">
        <div>
            <dt>Total aceptado</dt>
            <dd>{{ Money::format($progress['total']) }}</dd>
        </div>
        <div>
            <dt>Pagó</dt>
            <dd @class(['is-paid' => $progress['paid'] > 0])>{{ Money::format($progress['paid']) }}</dd>
        </div>
        @if ($progress['owed'] > 0)
            <div>
                <dt>{{ $progress['late'] ? 'Debe (atrasado)' : 'Debe' }}</dt>
                <dd @class(['is-late' => $progress['late'], 'is-due' => ! $progress['late']])>{{ Money::format($progress['owed']) }}</dd>
            </div>
        @endif
        <div>
            <dt>Falta pagar del plan</dt>
            <dd>{{ $progress['remaining'] > 0 ? Money::format($progress['remaining']) : 'Nada' }}</dd>
        </div>
    </dl>
    {{-- "Debe" y "Falta pagar" juntos se leían como dos deudas: lo que debe ya está dentro de lo que falta. --}}
    @if ($progress['owed'] > 0 && $progress['remaining'] > $progress['owed'])
        <p class="plan-money-note">Lo que falta pagar del plan incluye los {{ Money::format($progress['owed']) }} que debe ahora; el resto todavía no le toca.</p>
    @endif

    @include('filament.clinical.plan-schedule', ['paymentText' => $paymentText, 'states' => $states, 'signatures' => $signatures])
</div>
