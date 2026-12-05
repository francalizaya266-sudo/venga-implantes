<?php

namespace App\Filament\Support;

use Illuminate\Support\Js;

/**
 * Un botón que escribe un texto dentro del cuadro de su mismo campo, donde está el cursor (o al final, si todavía no
 * se tocó). Así un dato como {nombre} se agrega con un toque en vez de escribir las llaves a mano.
 */
final class InsertAtCursor
{
    /** Lo que hace el botón al tocarlo, para el alpineClickHandler() de la acción. */
    public static function js(string $text): string
    {
        $text = Js::from($text);

        // Se avisa con "input" para que el panel tome el texto nuevo, igual que si se hubiera escrito.
        return "(() => { const box = \$el.closest('[data-field-wrapper]')?.querySelector('textarea'); if (! box) { return; }"
            ." box.setRangeText({$text}, box.selectionStart ?? box.value.length, box.selectionEnd ?? box.value.length, 'end');"
            ." box.dispatchEvent(new Event('input', { bubbles: true })); box.focus(); })()";
    }
}
