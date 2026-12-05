/*
 * En las listas del panel, lo que no entra en una celda termina en "…" (panel.css, "Dos alturas de fila"). Al pasar el
 * mouse por ese texto, el navegador lo muestra entero. El título se pone recién ahí y solo si de verdad está recortado:
 * así no se repite en cada celda lo que ya se lee, y sigue al día cuando la lista se vuelve a dibujar.
 * Se carga en el <head> del panel.
 */
(() => {
    const TEXT = '.fi-ta-table .fi-badge, .fi-ta-table .fi-ta-text-item, .fi-ta-table .fi-ta-text-description';

    const isCut = (text) => text.scrollHeight > text.clientHeight + 1 || text.scrollWidth > text.clientWidth + 1;

    document.addEventListener('mouseover', (event) => {
        const text = event.target instanceof Element ? event.target.closest(TEXT) : null;

        /* Un título que ya traía la celda (no puesto aquí) se respeta. */
        if (! text || (text.hasAttribute('title') && ! text.hasAttribute('data-cut-title'))) {
            return;
        }

        if (isCut(text)) {
            text.title = text.textContent.trim().replace(/\s+/g, ' ');
            text.setAttribute('data-cut-title', '');
        } else if (text.hasAttribute('data-cut-title')) {
            text.removeAttribute('title');
            text.removeAttribute('data-cut-title');
        }
    });
})();
