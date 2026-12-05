/*
 * Odontograma (resources/views/livewire/odontogram-chart.blade.php): la ficha de la pieza, el pincel (el hallazgo
 * elegido), el buscador que también entiende «36 MO caries», los filtros, la pantalla completa y los atajos.
 * También su vista en 3D (public/js/mouth-3d.js, se carga al abrirla): tocar una pieza abre su ficha y, con un
 * hallazgo elegido, tocar la cara que se ve la marca, como en el dibujo. Al lado, la foto de su boca que se elija.
 *
 * Todo eso vive en el navegador y cada toque se pinta al instante: al servidor va solo la marca. Mientras no
 * responde, cada vez que el dibujo se vuelve a armar se repinta lo pendiente; al responder, manda lo que guardó.
 * Se carga en el <head> del panel (antes que Alpine) y el navegador lo guarda en caché.
 */
(() => {
    const plain = (text) => (text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
    const remembered = (key, fallback) => {
        try {
            return localStorage.getItem(key) ?? fallback;
        } catch (error) {
            return fallback;
        }
    };
    const remember = (key, value) => {
        try {
            localStorage.setItem(key, value);
        } catch (error) {}
    };
    const coarse = () => window.matchMedia('(pointer: coarse)').matches;
    // Una tablet: se toca con el dedo y el dibujo entra entero, pero achicado (de 42 a 48 px por pieza).
    const onTablet = () => coarse() && window.matchMedia('(min-width: 40rem) and (min-height: 40rem)').matches;
    const typing = (el) => el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
    const ZONES = ['top', 'right', 'bottom', 'left', 'center'];
    // La boca en 3D de cada odontograma de la página: fuera de Alpine, para que no la vuelva reactiva.
    const mouths = new WeakMap();

    const odontogram = (config) => ({
        // "Dictar" en el buscador (dictation.js): lo dictado se suma a lo escrito, separado por comas.
        ...(window.dictation?.({ separator: ', ', field() { return this.$refs.omni; } }) ?? {}),

        editable: config.editable,
        catalog: config.catalog ?? {},
        frequent: config.frequent ?? [],
        favorites: config.favorites ?? [],
        quick: config.quick ?? { anterior: [], posterior: [] },
        surfaceNames: config.surfaceNames ?? {},
        mouth3d: config.mouth3d ?? null,

        // Lo que manda el servidor en cada respuesta: filas y, por pieza, su nombre y sus marcas.
        rows: [],
        teeth: {},

        // El pincel: hallazgo, color y sigla elegidos.
        tool: null,
        state: 'bad',
        abbreviation: null,
        spanStart: null,
        states: {},
        pending: {},

        // La pieza abierta en la ficha (y si muestra los demás hallazgos, "Otro…"), el filtro, la pantalla completa.
        focus: null,
        faces: {},
        restOpen: false,
        filter: null,
        expanded: false,
        enlargedItself: false,

        // El buscador: un hallazgo por nombre, o lo escrito o dictado («36 MO caries»).
        query: '',
        searching: false,
        highlighted: 0,
        sendTimer: null,
        digits: '',
        digitsTimer: null,

        planTotal: 0,
        picked: 0,
        stopListening: null,

        // La vista (el dibujo de la norma o la boca en 3D), cómo va la boca en 3D y la foto que se ve a su lado.
        view: remembered('odontograma.vista', '2d') === '3d' ? '3d' : '2d',
        mouthState: 'idle',
        photos: [],
        photo: null,

        init() {
            this.readState();
            this.stopListening = Livewire.hook('morphed', ({ component }) => {
                if (component.id === this.$wire.$id) {
                    this.readState();
                    this.paint();
                    this.refresh3d();
                }
            });
            this.$nextTick(() => {
                this.paint();
                this.centerSheet();

                if (this.view === '3d') {
                    this.load3d();
                }
            });
            // La pieza abierta se ilumina y se acerca en 3D; al cerrarla, vuelve la boca entera.
            this.$watch('focus', (tooth) => mouths.get(this.$root)?.select(tooth ?? null));
        },

        destroy() {
            this.stopListening?.();
            this.stopVoice?.();
            this.lockPage(false);
            mouths.get(this.$root)?.destroy();
            mouths.delete(this.$root);
        },

        readState() {
            const el = this.$root.querySelector('[data-odv-state]');

            try {
                const data = JSON.parse(el?.dataset.odvState || '{}');
                this.rows = data.rows ?? [];
                this.teeth = data.teeth ?? {};
            } catch (error) {
                this.rows = [];
                this.teeth = {};
            }

            if (this.focus !== null && ! this.teeth[this.focus]) {
                this.focus = null;
            }

            try {
                this.photos = JSON.parse(this.$root.querySelector('[data-odv-photos]')?.dataset.odvPhotos || '[]');
            } catch (error) {
                this.photos = [];
            }

            if (this.photo && ! this.photos.some((photo) => photo.id === this.photo.id)) {
                this.photo = null;
            }
        },

        // ---------- La boca en 3D ----------

        // La boca que manda el servidor en cada respuesta (App\Services\Clinical\Mouth3d::of): se lee al usarla.
        mouthData() {
            try {
                return JSON.parse(this.$root.querySelector('[data-odv-mouth]')?.dataset.odvMouth || 'null');
            } catch (error) {
                return null;
            }
        },

        setView(view) {
            this.view = view === '3d' ? '3d' : '2d';
            remember('odontograma.vista', this.view);

            if (this.view === '3d') {
                this.$nextTick(() => this.load3d());
            } else {
                this.$nextTick(() => this.reveal(this.focus));
            }
        },

        // La primera vez que se abre la vista 3D se carga su programa (es pesado: no se baja si nunca se abre).
        load3d() {
            const data = this.mouthData();

            if (mouths.has(this.$root) || this.mouthState === 'loading' || ! data || ! this.mouth3d || ! this.$refs.canvas3d) {
                return;
            }

            const note = this.$refs.note3d;
            this.mouthState = 'loading';
            note.hidden = false;
            note.textContent = 'Armando la boca en 3D…';
            import(this.mouth3d)
                .then(({ mount }) => {
                    const mouth = mount({
                        data,
                        canvas: this.$refs.canvas3d,
                        stage: this.$refs.stage3d,
                        note,
                        views: this.$refs.views3d,
                        hint: this.$refs.hint3d,
                        hintText: `${this.editable ? 'Toca una pieza o una de sus caras.' : 'Toca una pieza para ver su ficha.'} ${coarse() ? 'Arrastra para girarla y usa dos dedos para acercar.' : 'Arrastra para girarla y usa la rueda para acercar.'}`,
                        fallback: 'Este equipo no puede mostrar la boca en 3D. Usa el dibujo.',
                        onTap: (tooth, surface) => this.tap3d(tooth, surface),
                    });

                    mouths.set(this.$root, mouth);
                    this.mouthState = 'ready';

                    if (this.focus !== null) {
                        mouth.select(this.focus);
                    }
                })
                // Sin conexión (o si algo falla al armarla): se dice, y tocar «3D» otra vez lo vuelve a intentar.
                .catch(() => {
                    this.mouthState = 'error';
                    note.textContent = 'No se pudo abrir la boca en 3D. Revisa la conexión y toca «3D» otra vez, o usa el dibujo.';
                });
        },

        // Con cada marca guardada, la boca se vuelve a armar con lo nuevo.
        refresh3d() {
            const mouth = mouths.get(this.$root);
            const data = mouth ? this.mouthData() : null;

            if (data) {
                mouth.update(data);
            }
        },

        // Un toque en la boca: como en el dibujo, pero aquí se sabe también la cara tocada. Fuera de las piezas, se
        // cierra la ficha abierta.
        tap3d(tooth, surface) {
            if (tooth === null) {
                if (this.focus !== null && ! this.current) {
                    this.closeTooth();
                }

                return;
            }

            if (! this.teeth[tooth]) {
                return;
            }

            if (! this.editable || ! this.current) {
                this.focus === tooth ? this.closeTooth() : this.openTooth(tooth);

                return;
            }

            if (this.current.appliesTo === 'surface') {
                surface ? this.mark(tooth, surface) : this.openTooth(tooth);

                return;
            }

            if (this.focus !== null) {
                this.focus = tooth;
            }

            this.mark(tooth);
        },

        // La foto de su boca al lado del 3D; tocar la misma la saca.
        showPhoto(id) {
            this.photo = this.photo?.id === id ? null : (this.photos.find((photo) => photo.id === id) ?? null);
        },

        // La foto que se acaba de tomar se pone sola al lado del 3D.
        photoSaved(id) {
            this.$nextTick(() => {
                this.readState();
                this.photo = this.photos.find((photo) => photo.id === id) ?? this.photo;
            });
        },

        // ---------- El pincel ----------

        get current() {
            return this.tool ? this.catalog[this.tool] : null;
        },

        get hint() {
            if (! this.current) {
                return '';
            }

            const where = {
                surface: coarse() ? 'Toca la pieza y marca sus caras en grande.' : 'Toca la cara de la pieza (o la pieza, para verla en grande).',
                span: this.spanStart === null ? 'Toca la primera pieza y luego la última.' : `Ahora toca la última pieza (desde la ${this.spanStart}).`,
            }[this.current.appliesTo] ?? 'Toca la pieza.';

            return `${where} Tocar de nuevo la quita.`;
        },

        meaning(option) {
            return this.current?.meanings[option]?.[1] ?? null;
        },

        word(option) {
            const word = this.current?.meanings[option]?.[0];

            return word && plain(word) !== plain(option) ? word : null;
        },

        select(code) {
            const condition = code && code !== this.tool ? this.catalog[code] : null;

            this.tool = condition ? code : null;
            // Lo que se puede tener sano o tratado (restauración, corona…) empieza en azul; lo demás, en rojo.
            this.state = ! condition ? 'bad' : (condition.good && condition.bad ? (this.states[code] ?? 'good') : (condition.good ? 'good' : 'bad'));
            this.abbreviation = condition ? this.savedAbbreviation(code) : null;
            this.spanStart = null;
            this.paint();

            if (condition) {
                this.enlargeOnTablet();
            }

            // Al aparecer o irse el pincel, el dibujo se mueve: que la pieza abierta siga a la vista.
            if (this.focus !== null) {
                this.$nextTick(() => this.reveal(this.focus));
            }
        },

        setState(state) {
            if (this.current?.[state]) {
                this.state = state;
                this.states[this.tool] = state;
            }
        },

        setAbbreviation(option) {
            this.abbreviation = this.abbreviation === option ? null : option;
            remember(`odontograma.sigla.${this.tool}`, this.abbreviation ?? '');
        },

        savedAbbreviation(code) {
            const saved = remembered(`odontograma.sigla.${code}`, null);

            return this.catalog[code]?.abbreviations.includes(saved) ? saved : null;
        },

        // ---------- Tocar el dibujo ----------

        onSheetClick(event) {
            const face = event.target.closest('[data-surface]');
            const group = event.target.closest('[data-tooth-group]');

            if (! group) {
                return;
            }

            const tooth = Number(group.dataset.toothGroup);
            const surface = face?.dataset.surface ?? null;
            const appliesTo = this.current?.appliesTo;

            // En tablet, el primer toque amplía el dibujo y abre la ficha de esa pieza. Con un pincel de toda la pieza ya
            // elegido solo amplía: la marca se pone en el toque siguiente, con la pieza en grande.
            if (this.enlargeOnTablet()) {
                if (! this.editable || ! this.current || appliesTo === 'surface') {
                    this.openTooth(tooth);
                }

                return;
            }

            // Sin pincel, o sin poder cambiar: el toque abre la ficha de la pieza (o la cierra).
            if (! this.editable || ! this.current) {
                this.focus === tooth ? this.closeTooth() : this.openTooth(tooth);

                return;
            }

            // Una cara se marca directo con el mouse; con el dedo (o tocando la pieza) se abre en grande.
            if (appliesTo === 'surface') {
                if (surface && ! coarse()) {
                    this.mark(tooth, surface);
                } else {
                    this.openTooth(tooth);
                }

                return;
            }

            if (this.focus !== null) {
                this.focus = tooth;
            }

            this.mark(tooth);
        },

        mark(tooth, surface = null) {
            const condition = this.current;

            if (! condition || ! this.editable) {
                return;
            }

            if (condition.appliesTo === 'span' && this.spanStart === null) {
                this.spanStart = tooth;
                this.paint();

                return;
            }

            const onSurface = condition.appliesTo === 'surface';
            const from = condition.appliesTo === 'span' ? this.spanStart : tooth;
            const to = condition.appliesTo === 'span' ? tooth : null;
            const call = () => this.$wire.mark(from, onSurface ? surface : null, this.tool, this.state, this.abbreviation, to);
            this.spanStart = null;

            // Sin superficie no hay qué pintar: el servidor avisa qué falta.
            if (onSurface && ! surface) {
                call();

                return;
            }

            const key = onSurface ? `${tooth}-${surface}` : `${from}`;
            const shown = onSurface ? this.surfaceEl(tooth, surface)?.getAttribute('class').match(/\bis-(bad|good)\b/)?.[1] : null;
            this.pending[key] = {
                tooth: from,
                surface: onSurface ? surface : null,
                paint: shown === this.state ? 'none' : this.state,
                count: (this.pending[key]?.count ?? 0) + 1,
            };
            this.paint();

            call().finally(() => {
                if (--this.pending[key].count === 0) {
                    delete this.pending[key];
                }

                this.paint();
            });
        },

        // ---------- La ficha de la pieza ----------

        get tooth() {
            return this.focus !== null ? this.teeth[this.focus] ?? null : null;
        },

        get quickList() {
            const codes = this.tooth?.posterior ? this.quick.posterior : this.quick.anterior;

            return codes.filter((code) => this.catalog[code]);
        },

        // Lo demás del catálogo, por nombre: lo que "Otro…" abre en la misma ficha.
        get restList() {
            const name = (code) => this.catalog[code].short;

            return Object.keys(this.catalog)
                .filter((code) => ! this.quickList.includes(code))
                .sort((a, b) => name(a).localeCompare(name(b), 'es'));
        },

        // El hallazgo del pincel que no está entre los frecuentes de la pieza: se ve apretado junto a "Otro…", para
        // saber cuál es y poder soltarlo sin volver a abrir la lista.
        get otherTool() {
            return this.tool && ! this.quickList.includes(this.tool) ? this.tool : null;
        },

        toggleRest() {
            this.restOpen = ! this.restOpen;

            if (this.restOpen) {
                this.$nextTick(() => this.revealRest());
            }
        },

        // La lista se abre al final de la ficha: se trae a la vista. En la ficha que sale desde abajo sube hasta
        // quedar debajo de su cabecera fija (mida lo que mida), o hasta donde llegue si entra entera.
        revealRest() {
            const list = this.$refs.rest;
            const card = list?.closest('.odv-card');

            if (card && getComputedStyle(card).position === 'fixed') {
                card.scrollBy({ top: list.getBoundingClientRect().top - card.querySelector('.odv-card-head').getBoundingClientRect().bottom });
            } else {
                list?.scrollIntoView({ block: 'nearest' });
            }
        },

        // Elegido uno, la lista se cierra y la ficha vuelve arriba: ahí está lo que quedó marcado o, si falta tocar
        // una cara o la otra pieza, las caras y la pista. En la ficha angosta la fila de botones se desliza hasta
        // el final, donde queda el elegido.
        pickRest(code) {
            this.addHere(code);
            this.closeRest();
            this.$nextTick(() => {
                const row = this.otherTool ? this.$refs.other?.parentElement : null;

                this.$root.querySelector('.odv-card')?.scrollTo({ top: 0 });
                row?.scrollTo({ left: row.scrollWidth });
            });
        },

        // Al cerrarse, el foco que estaba en la lista vuelve a "Otro…": en un botón que ya no se ve se perdería, y con
        // él las flechas y los atajos.
        closeRest() {
            if (this.$refs.rest?.contains(document.activeElement)) {
                this.$refs.restToggle?.focus({ preventScroll: true });
            }

            this.restOpen = false;
        },

        get facesHint() {
            if (! this.editable) {
                return '';
            }

            if (this.current?.appliesTo === 'span') {
                return this.hint;
            }

            if (this.current?.appliesTo === 'surface') {
                const sigla = this.abbreviation ? ` ${this.abbreviation}` : '';

                return `${this.current.short ?? this.current.name}${sigla}, ${this.state === 'good' ? 'tratado' : 'por tratar'}: toca una cara.`;
            }

            return 'Para marcar caras, elige caries o restauración.';
        },

        openTooth(tooth) {
            if (tooth === undefined || ! this.teeth[tooth]) {
                return;
            }

            // Otra pieza: su ficha empieza sin la lista de "Otro…" (los frecuentes cambian con el tipo de diente).
            if (tooth !== this.focus) {
                this.closeRest();
            }

            this.focus = tooth;
            this.paint();
            this.$nextTick(() => this.reveal(tooth));
        },

        // Que la pieza abierta se vea: dentro del dibujo (que en el celular se desliza) y, si la ficha sale
        // desde abajo, por encima de ella.
        reveal(tooth, attempt = 0) {
            // En 3D la pieza se acerca sola, en la boca: lo que hay que tener a la vista es la boca y su ficha.
            if (this.view === '3d') {
                this.reveal3d();

                return;
            }

            if (tooth === null || tooth === undefined) {
                return;
            }

            const group = this.$root.querySelector(`[data-tooth-group="${tooth}"]`);
            const scroller = this.$root.querySelector('.odv-scroll');

            if (! group || ! scroller) {
                return;
            }

            // La ficha cuenta solo si está abierta (después de escribir «47 O caries», por ejemplo, no lo está). Recién
            // abierta, todavía no se dibuja: se mide en el cuadro siguiente. Medida sin dibujar, la pieza se iba arriba.
            const opened = this.tooth ? this.$root.querySelector('.odv-card') : null;

            if (opened && ! opened.getClientRects().length && attempt < 3) {
                requestAnimationFrame(() => this.reveal(tooth, attempt + 1));

                return;
            }

            const box = group.getBoundingClientRect();
            const view = scroller.getBoundingClientRect();

            if (box.left < view.left || box.right > view.right) {
                scroller.scrollLeft += box.left - view.left - (view.width - box.width) / 2;
            }

            this.scrollToTooth(box, tooth, opened?.getClientRects().length ? opened : null);
        },

        // Sube o baja la página lo justo para ver la pieza y, si va debajo del dibujo, su ficha.
        scrollToTooth(box, tooth, card) {
            const floating = card && getComputedStyle(card).position === 'fixed';
            // Encima de la ficha que sale desde abajo, medida ya en su lugar (sin su animación de entrada).
            const bottom = floating ? window.innerHeight - parseFloat(getComputedStyle(card).bottom) - card.offsetHeight - 8 : window.innerHeight - 8;
            const covered = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--cb-offset'));
            const top = this.expanded ? 8 : (covered || 72) + 8;

            const page = this.expanded ? this.$root.querySelector('.odv-frame') : window;

            if (box.height > bottom - top) {
                // No entra entera entre la barra y la ficha: queda a la vista lo de la mordida (la corona, sus caras y su
                // número), abajo en las piezas de arriba y arriba en las de abajo.
                const upper = [1, 2, 5, 6].includes(Math.floor(Number(tooth) / 10));
                page.scrollBy({ top: upper ? box.bottom - bottom : box.top - top });
            } else if (box.bottom > bottom) {
                page.scrollBy({ top: box.bottom - bottom });
            } else if (box.top < top) {
                page.scrollBy({ top: box.top - top });
            } else if (card && ! floating && card.getBoundingClientRect().top >= box.bottom) {
                // La ficha va debajo del dibujo: se sube lo justo para verla, sin perder de vista la pieza.
                const below = card.getBoundingClientRect().bottom - (window.innerHeight - 12);

                if (below > 0) {
                    page.scrollBy({ top: Math.min(below, box.top - top) });
                }
            }
        },

        // En 3D: la boca (que ya acercó la pieza) y, debajo o encima de ella, la ficha. Si la ficha sale desde abajo, la
        // boca queda arriba de ella; si va debajo de la boca, se sube lo justo para verla sin perder la boca de vista.
        reveal3d(attempt = 0) {
            const stage = this.$refs.stage3d;
            const opened = this.tooth ? this.$root.querySelector('.odv-card') : null;

            if (! stage || ! stage.getClientRects().length) {
                return;
            }

            if (opened && ! opened.getClientRects().length && attempt < 3) {
                requestAnimationFrame(() => this.reveal3d(attempt + 1));

                return;
            }

            const box = stage.getBoundingClientRect();
            const covered = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--cb-offset'));
            const top = this.expanded ? 8 : (covered || 72) + 8;
            const page = this.expanded ? this.$root.querySelector('.odv-frame') : window;
            const floating = opened && getComputedStyle(opened).position === 'fixed';

            if (floating) {
                const bottom = window.innerHeight - parseFloat(getComputedStyle(opened).bottom) - opened.offsetHeight - 8;

                if (box.top < top || box.bottom > bottom) {
                    page.scrollBy({ top: box.top - top });
                }
            } else if (opened) {
                const below = opened.getBoundingClientRect().bottom - (window.innerHeight - 12);

                if (below > 0) {
                    page.scrollBy({ top: Math.min(below, box.top - top) });
                }
            } else if (box.top < top) {
                page.scrollBy({ top: box.top - top });
            }
        },

        closeTooth() {
            // El foco que estaba en la ficha pasa al dibujo: con ella se perdería, y con él las flechas y los atajos.
            if (this.$root.querySelector('.odv-card')?.contains(document.activeElement)) {
                this.$refs.sheet?.focus({ preventScroll: true });
            }

            this.focus = null;
            this.restOpen = false;
            this.paint();
        },

        step(delta) {
            const order = this.rows.flat();
            const index = order.indexOf(this.focus);

            this.openTooth(order[(index + delta + order.length) % order.length]);
        },

        // Arriba y abajo: la pieza que está en la otra arcada, a la misma altura del dibujo.
        stepRow(delta) {
            const row = this.rows.findIndex((r) => r.includes(this.focus));
            const target = this.rows[row + delta];

            if (! target) {
                return;
            }

            const position = this.rows[row].indexOf(this.focus) / Math.max(1, this.rows[row].length - 1);
            this.openTooth(target[Math.round(position * (target.length - 1))]);
        },

        tapFace(zone) {
            const face = this.face(zone);

            if (! this.editable || ! face.surface) {
                return;
            }

            if (this.current?.appliesTo === 'surface') {
                this.mark(this.focus, face.surface);
            }
        },

        // Desde la ficha: lo de toda la pieza se marca en esta pieza y el pincel que había sigue igual (tocar otra
        // pieza no la marca); lo de una cara o de un tramo queda en el pincel, y tocarlo de nuevo lo suelta.
        addHere(code) {
            const condition = this.catalog[code];

            if (! condition || this.focus === null) {
                return;
            }

            if (condition.appliesTo === 'tooth') {
                const brush = [this.tool, this.state, this.abbreviation, this.spanStart];

                if (this.tool !== code) {
                    this.select(code);
                }

                this.mark(this.focus);
                [this.tool, this.state, this.abbreviation, this.spanStart] = brush;
                this.paint();

                return;
            }

            this.select(code);

            if (this.tool && condition.appliesTo === 'span') {
                this.spanStart = this.focus;
                this.paint();
            }
        },

        face(zone) {
            return this.faces[zone] ?? { surface: '', state: 'none' };
        },

        treat(ids, code) {
            this.$wire.markTreated(ids, this.savedAbbreviation(this.catalog[code]?.treatedAs));
        },

        // ---------- El buscador ----------

        get dictating() {
            return /\d/.test(this.query);
        },

        get matches() {
            const query = plain(this.query);
            const codes = Object.keys(this.catalog);

            if (! query) {
                return codes.filter((code) => ! this.frequent.includes(code) && ! this.favorites.includes(code));
            }

            return codes.filter((code) => {
                const condition = this.catalog[code];
                const words = [condition.name, ...condition.abbreviations, ...Object.values(condition.meanings).flat()].map(plain);

                return words.some((word) => word.includes(query) || word.split(' ').some((part) => part.startsWith(query)));
            }).slice(0, 8);
        },

        onQuery() {
            this.searching = true;
            this.highlighted = 0;
            clearTimeout(this.sendTimer);

            // Con un número de pieza es lo escrito o dictado: el servidor lo entiende y lo resalta en el dibujo.
            this.sendTimer = setTimeout(() => {
                const text = this.dictating ? this.query : '';

                if (text !== (this.$wire.dictation ?? '')) {
                    this.$wire.$set('dictation', text);
                }
            }, this.dictating ? 350 : 0);
        },

        moveMatch(delta) {
            const count = this.matches.length;

            if (count) {
                this.highlighted = (this.highlighted + delta + count) % count;
            }
        },

        submitQuery() {
            if (! this.query.trim()) {
                return;
            }

            if (this.dictating) {
                clearTimeout(this.sendTimer);
                this.closeMatches();
                // En el celular el dibujo se desliza de lado: al terminar se lleva a la vista la pieza marcada.
                const marked = this.$root.querySelector('.odv-svg [data-preview]')?.dataset.toothGroup;
                this.$wire.addDictated(this.query).then(() => {
                    this.query = this.$wire.dictation ?? '';

                    if (marked && coarse()) {
                        this.$nextTick(() => this.reveal(marked));
                    }
                });

                return;
            }

            this.pick(this.matches[this.highlighted]);
        },

        pick(code) {
            if (code) {
                this.select(code === this.tool ? null : code);
            }

            this.query = '';
            this.closeMatches();
        },

        // Al aceptar, la lista se cierra para ver lo marcado en el dibujo; se abre de nuevo al volver a escribir.
        // En el celular, además, se baja el teclado.
        closeMatches() {
            this.searching = false;

            if (coarse()) {
                this.$refs.omni?.blur();
            }
        },

        clearQuery() {
            this.query = '';
            this.searching = false;
            this.onQuery();
            this.$refs.omni?.blur();
        },

        // ---------- Filtros y pantalla completa ----------

        setFilter(filter) {
            this.filter = this.filter === filter ? null : filter;
        },

        // En tablet las piezas miden entre 34 y 48 px y sus caras, menos: la primera vez que se usa el dibujo (se toca una
        // pieza o se elige un hallazgo) se amplía solo. Si después se vuelve al tamaño normal, no se amplía solo otra vez.
        enlargeOnTablet() {
            if (! onTablet() || this.expanded || this.enlargedItself) {
                return false;
            }

            this.enlargedItself = true;
            this.toggleExpanded();

            return true;
        },

        toggleExpanded() {
            this.expanded = ! this.expanded;
            this.lockPage(this.expanded);
            this.$nextTick(() => {
                this.centerSheet();
                this.$refs.sheet?.focus({ preventScroll: true });
            });
        },

        lockPage(locked) {
            document.documentElement.classList.toggle('odv-locked', locked);
        },

        // En el celular el dibujo es más ancho que la pantalla: se abre centrado en la línea media.
        centerSheet() {
            const scroller = this.$root.querySelector('.odv-scroll');

            if (scroller && scroller.scrollWidth > scroller.clientWidth) {
                scroller.scrollLeft = (scroller.scrollWidth - scroller.clientWidth) / 2;
            }
        },

        // ---------- Teclado ----------

        onKey(event) {
            // Ctrl + Z (⌘ + Z en Mac) fuera de un campo de texto: deshace el último cambio del odontograma.
            if (this.editable && (event.ctrlKey || event.metaKey) && ! event.shiftKey && ! event.altKey && event.key.toLowerCase() === 'z' && ! typing(event.target)) {
                event.preventDefault();
                this.$wire.undoLast();

                return;
            }

            if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }

            const key = event.key;

            if (typing(event.target)) {
                return;
            }

            if (key === 'Escape') {
                if (this.focus !== null) {
                    this.closeTooth();
                } else if (this.tool) {
                    this.select(null);
                } else if (this.expanded) {
                    this.toggleExpanded();
                } else {
                    return;
                }
            } else if (key === '/') {
                this.$refs.omni?.focus();
            } else if (key === 'ArrowRight' || key === 'ArrowLeft') {
                this.focus === null ? this.openTooth(this.rows[0]?.[0]) : this.step(key === 'ArrowRight' ? 1 : -1);
            } else if (key === 'ArrowUp' || key === 'ArrowDown') {
                this.focus === null ? this.openTooth(this.rows[0]?.[0]) : this.stepRow(key === 'ArrowDown' ? 1 : -1);
            } else if (/^\d$/.test(key)) {
                // Dos números seguidos abren esa pieza: 3 y 6, la 36.
                this.digits = (this.digits + key).slice(-2);
                clearTimeout(this.digitsTimer);
                this.digitsTimer = setTimeout(() => (this.digits = ''), 900);

                if (this.digits.length === 2 && this.teeth[Number(this.digits)]) {
                    this.openTooth(Number(this.digits));
                    this.digits = '';
                }
            } else if (key === 'Enter' && this.focus !== null && this.current && this.current.appliesTo !== 'surface') {
                this.mark(this.focus);
            } else if (this.focus !== null && /^[mdvoilp]$/i.test(key)) {
                this.keyFace(key.toUpperCase());
            } else if (key === 'f' || key === 'F') {
                this.toggleExpanded();
            } else {
                return;
            }

            event.preventDefault();
        },

        // M, D, V, O o I, L o P: la cara de la pieza abierta, con el pincel de superficie.
        keyFace(letter) {
            if (this.current?.appliesTo !== 'surface') {
                return;
            }

            const surfaces = ZONES.map((zone) => this.face(zone).surface);
            const inner = surfaces.find((s) => s === 'P' || s === 'L');
            const center = surfaces.find((s) => s === 'O' || s === 'I');
            const surface = { L: inner, P: inner, O: center, I: center }[letter] ?? letter;

            if (surfaces.includes(surface)) {
                this.mark(this.focus, surface);
            }
        },

        // ---------- Sugerencias para el diagnóstico y el plan ----------

        recount() {
            const checked = [...this.$root.querySelectorAll('[data-suggestion]:checked:not(:disabled)')];

            this.picked = checked.length;
            this.planTotal = checked.reduce((total, el) => total + Number(el.dataset.price || 0), 0);
        },

        money(amount) {
            return `S/ ${amount.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        },

        applySuggestions() {
            const keys = [...this.$root.querySelectorAll('[data-suggestion]:checked:not(:disabled)')].map((el) => el.value);

            if (keys.length) {
                this.$wire.applySuggestions(keys);
            }
        },

        // ---------- Pintar ----------

        surfaceEl(tooth, surface) {
            return this.$root.querySelector(`.odv-surface[data-tooth="${tooth}"][data-surface="${surface}"]`);
        },

        paint() {
            const root = this.$root;

            root.querySelectorAll('[data-shown]').forEach((el) => {
                el.setAttribute('class', el.dataset.shown);
                el.removeAttribute('data-shown');
            });
            root.querySelectorAll('[data-busy], [data-span-start], [data-focus]').forEach((el) => {
                el.removeAttribute('data-busy');
                el.removeAttribute('data-span-start');
                el.removeAttribute('data-focus');
            });

            Object.values(this.pending).forEach(({ tooth, surface, paint }) => {
                if (! surface) {
                    root.querySelector(`[data-tooth-group="${tooth}"]`)?.setAttribute('data-busy', '');

                    return;
                }

                const el = this.surfaceEl(tooth, surface);

                if (el) {
                    el.dataset.shown = el.getAttribute('class');
                    el.setAttribute('class', el.dataset.shown.replace(/\bis-(bad|good|none)\b/, `is-${paint}`));
                }
            });

            if (this.spanStart !== null) {
                root.querySelector(`[data-tooth-group="${this.spanStart}"]`)?.setAttribute('data-span-start', '');
            }

            // La ficha copia los colores de las caras del dibujo, con lo pendiente ya pintado.
            if (this.focus !== null) {
                root.querySelector(`[data-tooth-group="${this.focus}"]`)?.setAttribute('data-focus', '');
                this.faces = Object.fromEntries(ZONES.map((zone) => {
                    const el = root.querySelector(`.odv-surface[data-tooth="${this.focus}"][data-zone="${zone}"]`);

                    return [zone, { surface: el?.dataset.surface ?? '', state: el?.getAttribute('class').match(/\bis-(bad|good|none)\b/)?.[1] ?? 'none' }];
                }));
            }

            this.recount();
        },
    });

    // Los botones de hallazgos en una sola fila: los que no caben quedan detrás de "Más" (primero los últimos
    // frecuentes, después los que el doctor marca seguido). El buscador encuentra todo.
    const chips = () => ({
        more: false,
        folded: [],

        init() {
            this.observer = new ResizeObserver(() => this.fit());
            this.observer.observe(this.$el);
            this.$nextTick(() => this.fit());
        },

        destroy() {
            this.observer?.disconnect();
        },

        toggleMore() {
            this.more = ! this.more;
            this.$nextTick(() => this.fit());
        },

        fit() {
            const toggle = this.$refs.more;
            const optional = [
                ...this.$el.querySelectorAll('[data-optional][data-favorite]'),
                ...this.$el.querySelectorAll('[data-optional]:not([data-favorite])'),
            ];
            optional.forEach((chip) => chip.classList.remove('is-folded'));
            toggle.classList.remove('is-folded');
            const folded = [];

            if (! this.more) {
                const firstRow = this.$el.firstElementChild?.offsetTop ?? 0;

                for (let i = optional.length - 1; i >= 0 && toggle.offsetTop > firstRow; i--) {
                    optional[i].classList.add('is-folded');
                    folded.push(optional[i].dataset.code);
                }

                toggle.classList.toggle('is-folded', folded.length === 0);
            }

            if (folded.join() !== this.folded.join()) {
                this.folded = folded;
            }
        },
    });

    const register = () => {
        Alpine.data('odontogram', odontogram);
        Alpine.data('odontogramChips', chips);
    };

    window.Alpine ? register() : document.addEventListener('alpine:init', register);
})();
