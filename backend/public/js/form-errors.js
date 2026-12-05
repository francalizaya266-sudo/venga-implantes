/*
 * Los errores de un formulario salen junto a cada campo, todos a la vez y en español, y no en el globo del navegador:
 * el globo marcaba solo el primer campo, se iba solo y, con una barra fija de "Guardar", quedaba tapado. Para eso el
 * formulario se envía sin la revisión del navegador: la hace el servidor, con las mismas reglas, y responde con el
 * mensaje debajo de cada campo. Después el cursor va al primer campo con error. Vale para todas las pantallas y
 * ventanas del panel, también las de entrar. Se carga en el <head> del panel.
 */
(() => {
    const formOf = (target) => {
        if (! (target instanceof Element)) {
            return null;
        }

        return target.closest('button, input, select, textarea')?.form ?? target.closest('form');
    };

    /*
     * Se marca justo antes de usar el formulario (al entrar a un campo, al tocar un botón, al apretar una tecla) y no
     * una sola vez al cargar: cada respuesta del servidor vuelve a dibujar el formulario y le quita la marca.
     */
    const skipBrowserCheck = (event) => {
        const form = formOf(event.target);

        if (form && ! form.noValidate) {
            form.noValidate = true;
        }
    };

    ['focusin', 'pointerdown', 'click', 'keydown'].forEach((type) => document.addEventListener(type, skipBrowserCheck, true));

    const FOCUSABLE = 'input:not([type="hidden"]), select, textarea, button, [contenteditable="true"], [tabindex]:not([tabindex="-1"])';

    const isShown = (element) => element.getClientRects().length > 0 && ! element.disabled;

    /* El primer campo con error de la ventana abierta (la de más arriba, si hay varias) o, si no hay ventana, de la página. */
    const firstFieldWithError = () => {
        const scope = [...document.querySelectorAll('.fi-modal.fi-modal-open')].pop() ?? document;
        const wrapper = scope.querySelector('[data-validation-error]')?.closest('[data-field-wrapper]');

        if (! wrapper) {
            return null;
        }

        return [...wrapper.querySelectorAll('[aria-invalid="true"]'), ...wrapper.querySelectorAll(FOCUSABLE)].find(isShown) ?? null;
    };

    /*
     * Filament avisa cuando el servidor rechaza un formulario, abre la sección o la pestaña del primer error y lo trae
     * a la vista. Eso tarda un momento: recién entonces va el cursor, sin mover otra vez la página.
     */
    window.addEventListener('form-validation-error', () => {
        setTimeout(() => firstFieldWithError()?.focus({ preventScroll: true }), 350);
    });
})();
