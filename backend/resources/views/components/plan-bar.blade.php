@props(['segments', 'label' => null])
{{--
    La barra de avance del plan, en tramos (PlanBar): hecho en azul, en curso o el de esta cita en celeste, por hacer
    en gris. El texto ($label) dice lo mismo para quien no ve los colores.
--}}
<span {{ $attributes->class('plan-bar') }}>
    <span class="plan-bar-track" aria-hidden="true">
        @foreach ($segments as $segment)
            <i class="is-{{ $segment }}"></i>
        @endforeach
    </span>
    @if ($label)
        <span class="plan-bar-label">{{ $label }}</span>
    @endif
</span>
