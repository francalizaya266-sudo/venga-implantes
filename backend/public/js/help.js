/*
 * Ayuda (resources/views/livewire/panel-help.blade.php): qué video se está viendo y desde qué segundo.
 *
 * El video se carga recién al tocarlo: YouTube o Drive no se llaman en cada pantalla, solo cuando alguien quiere
 * verlo. Al cerrar la ayuda se quita el reproductor, y con eso el video se detiene.
 * Se carga en el <head> del panel (antes que Alpine) y el navegador lo guarda en caché.
 */
(() => {
    const calm = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const panelHelp = (config) => ({
        videos: config.videos ?? {},
        current: config.main,
        at: 0,
        playing: false,

        get video() {
            return this.videos[this.current] ?? { title: '', length: '', chapters: [], player: null };
        },

        /** Desde el segundo "at" si el video salta solo a esa parte; si no, desde el inicio. */
        play(key, at = 0) {
            const player = this.videos[key]?.player;

            if (! player) return;

            if (player.kind === 'link') {
                window.open(player.src, '_blank', 'noopener');

                return;
            }

            this.current = key;
            this.at = player.seekable ? at : 0;
            this.playing = true;
            this.$nextTick(() => this.$refs.screen?.scrollIntoView({ block: 'nearest', behavior: calm() ? 'auto' : 'smooth' }));
        },

        stop() {
            this.playing = false;
        },

        /** La parte que se está viendo, para marcarla en la lista. */
        isAt(chapter) {
            return this.playing && this.video.player?.seekable && this.at === chapter.at;
        },

        src() {
            const { kind, src } = this.video.player ?? {};

            if (kind === 'youtube') return `${src}?autoplay=1&rel=0&playsinline=1&start=${this.at}`;
            if (kind === 'file') return this.at ? `${src}#t=${this.at}` : src;

            return src;
        },
    });

    const register = () => window.Alpine.data('panelHelp', panelHelp);

    window.Alpine ? register() : document.addEventListener('alpine:init', register);
})();
