{{-- Día, mes y año en tres campos, como en la reserva de la página web. La fecha se arma sola cuando están los tres. --}}
@use('App\Filament\Forms\BirthDateInput')

@php
    $statePath = $getStatePath();
    $isDisabled = $isDisabled();
    $isValid = ! $errors->has($statePath);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field" label-tag="div">
    <div
        x-data="{
            state: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }},
            day: '',
            month: '',
            year: '',
            init() {
                this.read()
                this.$watch('state', () => this.read())
            },
            typed() {
                if (! this.day && ! this.month && ! this.year) {
                    return null
                }

                if (! this.day || ! this.month || this.year.length < 4) {
                    return @js(BirthDateInput::INCOMPLETE)
                }

                return this.year + '-' + String(this.month).padStart(2, '0') + '-' + this.day.padStart(2, '0')
            },
            read() {
                if ((this.state ?? null) === this.typed()) {
                    return
                }

                const parts = /^(\d{4})-(\d{2})-(\d{2})/.exec(this.state ?? '')

                if (! parts && this.state) {
                    return
                }

                this.year = parts ? parts[1] : ''
                this.month = parts ? String(Number(parts[2])) : ''
                this.day = parts ? String(Number(parts[3])) : ''
            },
            write(part = null) {
                if (part) {
                    this[part] = this[part].replace(/\D/g, '')
                }

                this.state = this.typed()
            },
        }"
        role="group"
        aria-labelledby="{{ $getId() }}-label"
        {{ $getExtraAttributeBag()->class(['date-parts']) }}
    >
        <x-filament::input.wrapper :disabled="$isDisabled" :valid="$isValid">
            <x-filament::input
                type="text"
                :id="$getId()"
                inputmode="numeric"
                maxlength="2"
                placeholder="Día"
                aria-label="Día"
                autocomplete="off"
                :disabled="$isDisabled"
                x-model="day"
                x-on:input="write('day')"
            />
        </x-filament::input.wrapper>

        <x-filament::input.wrapper :disabled="$isDisabled" :valid="$isValid">
            <x-filament::input.select aria-label="Mes" autocomplete="off" :disabled="$isDisabled" x-model="month" x-on:change="write()">
                <option value="">Mes</option>
                @foreach (BirthDateInput::MONTHS as $index => $month)
                    <option value="{{ $index + 1 }}">{{ $month }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>

        <x-filament::input.wrapper :disabled="$isDisabled" :valid="$isValid">
            <x-filament::input
                type="text"
                inputmode="numeric"
                maxlength="4"
                placeholder="Año"
                aria-label="Año"
                autocomplete="off"
                :disabled="$isDisabled"
                x-model="year"
                x-on:input="write('year')"
            />
        </x-filament::input.wrapper>
    </div>
</x-dynamic-component>
