/*
 * Un enlace del panel puede llevar a una parte de la pantalla que está dentro de una pestaña ("…?tab=google#opiniones").
 * El navegador busca esa parte apenas carga la página, cuando la pestaña todavía no se abrió, y se queda arriba.
 * Aquí se espera a que la parte se vea y recién entonces se baja hasta ella (el margen de arriba lo pone panel.css).
 * Se carga en el <head> del panel.
 */
(() => {
    const bringTarget = () => {
        const id = decodeURIComponent(location.hash.slice(1));

        if (! id) {
            return;
        }

        let tries = 0;

        const look = () => {
            const target = document.getElementById(id);

            if (target && target.offsetParent !== null) {
                target.scrollIntoView({ block: 'start' });

                return;
            }

            if (++tries < 20) {
                setTimeout(look, 100);
            }
        };

        look();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bringTarget);
    } else {
        bringTarget();
    }

    document.addEventListener('livewire:navigated', bringTarget);
})();
