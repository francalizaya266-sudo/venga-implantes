<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\TextInput;
use Illuminate\Support\Js;

/**
 * Un monto en soles. Es un campo de texto con teclado numérico y no uno de tipo número: así la rueda del mouse y
 * las flechas no cambian la cifra sin querer (al cobrar, 4148 pasaba a 4147). Al salir del campo se ve con separador
 * de miles, "4,148.00", como en el resto del panel (public/js/number-fields.js); eso es solo lo que se ve: el valor
 * del formulario sigue siendo el número, sin comas, y los cálculos de cada pantalla lo leen igual que antes.
 */
class MoneyInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix('S/');
        $this->numeric();
        $this->type('text');
        $this->autocomplete(false);
        $this->rule('decimal:0,2');
        $this->validationMessages([
            'numeric' => 'Escribe el monto solo con números y sin separador de miles, por ejemplo 1500.50.',
            'decimal' => 'Escribe el monto con dos decimales como máximo, por ejemplo 1500.50.',
        ]);
    }

    /**
     * La marca que busca number-fields.js, con los decimales que se muestran: 2, o 0 si el monto va en soles enteros.
     *
     * @return array<string, mixed>
     */
    public function getExtraInputAttributes(): array
    {
        return [...parent::getExtraInputAttributes(), 'data-money' => $this->isInteger() ? '0' : '2'];
    }

    /**
     * Cuando el valor cambia sin que nadie escriba (lo llena la pantalla o lo recalcula el servidor), se vuelve a
     * mostrar con el separador.
     *
     * @return array<string, mixed>
     */
    public function getExtraAlpineAttributes(): array
    {
        return [
            ...parent::getExtraAlpineAttributes(),
            'x-effect' => '$wire.$get('.Js::from($this->getStatePath()).'); $nextTick(() => window.moneyField.show($el))',
        ];
    }
}
