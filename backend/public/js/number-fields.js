/*
 * Los campos de números del panel.
 *
 * La rueda del mouse no cambia la cifra de un campo de número (una cantidad, unos minutos): al usarla sobre el campo
 * donde está el cursor, el campo lo suelta y la página se mueve como en cualquier otro lugar.
 *
 * Los montos (App\Filament\Forms\MoneyInput) son campos de texto con teclado numérico: ni la rueda ni las flechas los
 * cambian. Mientras se escribe solo entran números y un punto decimal; la coma del teclado vale como punto ("25,50" es
 * 25.50) y un monto pegado con separador de miles ("S/ 1,500.50") entra limpio. Al salir del campo se ve como en el
 * resto del panel, "1,500.50"; al volver a entrar, como se escribió. El separador es solo lo que se ve: el valor del
 * formulario es siempre el número sin comas.
 *
 * Se carga en el <head> del panel, antes que Alpine: MoneyInput llama a window.moneyField.show().
 */
(() => {
    document.addEventListener('wheel', (event) => {
        const field = document.activeElement;

        if (field instanceof HTMLInputElement && field.type === 'number' && field === event.target) {
            field.blur();
        }
    }, { capture: true, passive: true });

    const isMoney = (target) => target instanceof HTMLInputElement && target.hasAttribute('data-money');

    /* Lo escrito o pegado, limpio: solo números, un punto decimal y, si acaso, el signo menos adelante. */
    const clean = (text) => {
        let value = text.replace(/S\/\.?|\s/gi, '');

        if (/^-?\d{1,3}(,\d{3})+(\.\d*)?$/.test(value)) {
            value = value.replace(/,/g, '');
        } else if (/^[^,.]*,[^,.]*$/.test(value)) {
            value = value.replace(',', '.');
        }

        const [whole, ...decimals] = value.replace(/[^\d.-]/g, '').replace(/(?!^)-/g, '').split('.');

        return decimals.length ? `${whole}.${decimals.join('')}` : whole;
    };

    /*
     * "1500.5" como se lee: "1,500.50". Si no es un número completo, o trae más decimales de los que van, devuelve
     * null y el campo se deja como está: así el mensaje de error habla de lo que la persona escribió.
     */
    const format = (value, decimals) => {
        const [, sign, whole, fraction = ''] = /^(-?)(\d+)(?:\.(\d*))?$/.exec(value) ?? [];

        if (whole === undefined || fraction.length > decimals) {
            return null;
        }

        const grouped = whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+$)/g, ',');

        return sign + grouped + (decimals ? `.${fraction.padEnd(decimals, '0')}` : '');
    };

    /* Campo → lo que se escribió, mientras se ve con el separador. */
    const typed = new WeakMap();

    const show = (field) => {
        if (! isMoney(field) || field === document.activeElement) {
            return;
        }

        const text = format(field.value, Number(field.dataset.money));

        if (text !== null && text !== field.value) {
            typed.set(field, field.value);
            field.value = text;
        }
    };

    /* Al entrar al campo vuelve lo que se escribió. Si llegó con el tabulador, queda todo marcado, como siempre. */
    const edit = (field) => {
        const value = typed.get(field);

        typed.delete(field);

        if (value === undefined || field.value !== format(value, Number(field.dataset.money))) {
            return;
        }

        const wasAllSelected = field.selectionStart === 0 && field.selectionEnd === field.value.length;

        field.value = value;

        if (wasAllSelected) {
            field.select();
        }
    };

    document.addEventListener('focusin', (event) => {
        if (isMoney(event.target)) {
            edit(event.target);
        }
    });

    /* "focusout" llega después de "blur" y de "change": el formulario ya tomó el número antes de que se le ponga el separador. */
    document.addEventListener('focusout', (event) => show(event.target));

    /* Antes de que el formulario lea lo escrito (por eso en la fase de captura). */
    document.addEventListener('input', (event) => {
        const field = event.target;

        if (! isMoney(field)) {
            return;
        }

        typed.delete(field);

        const value = clean(field.value);

        if (value === field.value) {
            return;
        }

        const caret = Math.max(0, (field.selectionStart ?? field.value.length) - (field.value.length - value.length));

        field.value = value;
        field.setSelectionRange(caret, caret);
    }, true);

    window.moneyField = { show };
})();
