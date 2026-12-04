/**
 * "Ver en 3D" (resources/views/filament/patients/mouth-3d.blade.php): la boca del paciente armada con su último
 * odontograma, para girarla delante de él, y su implante paso a paso. Las piezas, la encía y el implante se arman
 * aquí mismo con medidas promedio (no hay modelos para descargar): rojo es lo que hay que tratar, azul lo tratado y el
 * contorno claro, la pieza que falta, como en el odontograma.
 *
 * Usa Three.js (public/js/vendor, licencia MIT). Se dibuja solo cuando algo cambia, para no gastar batería.
 */
import * as THREE from './vendor/three-r187.module.min.js';

const data = JSON.parse(document.getElementById('mouth-data').textContent);
const canvas = document.getElementById('scene');
const stage = document.getElementById('stage');
const note = document.getElementById('stage-note');
const side = document.getElementById('side');
const ui = {
    views: document.getElementById('views'),
    legend: document.getElementById('legend'),
    hint: document.getElementById('hint'),
    stepControls: document.getElementById('step-controls'),
    stepTitle: document.getElementById('step-title'),
    timeChip: document.getElementById('time-chip'),
    tabs: [...document.querySelectorAll('[role="tab"]')],
};
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const touch = window.matchMedia('(pointer: coarse)').matches;
const { MathUtils } = THREE;
const smooth = (x, a, b) => MathUtils.smoothstep(x, a, b);
const ease = (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2);
const easeOut = (t) => 1 - Math.pow(1 - t, 3);

const COLOR = {
    enamel: new THREE.Color('#f5f1e8'),
    enamelNeck: new THREE.Color('#ebe0c9'),
    enamelTip: new THREE.Color('#fafaf7'),
    root: new THREE.Color('#e1cba6'),
    bad: new THREE.Color('#e3343a'),
    good: new THREE.Color('#2f6fe4'),
    stump: new THREE.Color('#b98a5e'),
    gum: new THREE.Color('#dc7f8a'),
    gumEdge: new THREE.Color('#f0a2a8'),
    gumDeep: new THREE.Color('#b25466'),
    bone: new THREE.Color('#eadbbd'),
    ghost: new THREE.Color('#8fc7ff'),
    sky: new THREE.Color('#8fc7ff'),
};

/* ---------- Medidas de cada pieza ---------- */

// Promedios en mm: ancho (mesio-distal), grosor (vestíbulo-lingual), alto de la corona, largo de la raíz y forma.
const ADULT = {
    upper: { 1: [8.5, 7, 10.5, 13, 'incisor'], 2: [6.5, 6, 9, 13, 'incisor'], 3: [7.5, 8, 10, 17, 'canine'], 4: [7, 9, 8.5, 14, 'premolar'], 5: [6.5, 9, 8, 14, 'premolar'], 6: [10, 11, 7.5, 12.5, 'molar'], 7: [9, 11, 7, 11.5, 'molar'], 8: [8.5, 10, 6.5, 11, 'molar'] },
    lower: { 1: [5, 6, 9, 12.5, 'incisor'], 2: [5.5, 6.5, 9.5, 14, 'incisor'], 3: [7, 7.5, 11, 16, 'canine'], 4: [7, 7.5, 8.5, 14, 'premolar'], 5: [7, 8, 8, 14.5, 'premolar'], 6: [11, 10.5, 7.5, 14, 'molar'], 7: [10.5, 10, 7, 13, 'molar'], 8: [10, 9.5, 7, 11, 'molar'] },
};
const CHILD = {
    upper: { 1: [6.5, 5, 6, 10, 'incisor'], 2: [5.1, 4, 5.6, 11, 'incisor'], 3: [7, 7, 6.5, 13, 'canine'], 4: [7.3, 8.5, 5.1, 10, 'molar'], 5: [8.2, 10, 5.7, 11, 'molar'] },
    lower: { 1: [4.2, 4, 5, 9, 'incisor'], 2: [4.1, 4, 5.2, 10, 'incisor'], 3: [5, 5, 6, 11.5, 'canine'], 4: [7.7, 7, 6, 10, 'molar'], 5: [9.9, 8.7, 5.5, 11, 'molar'] },
};

function dims(n) {
    const quadrant = Math.floor(n / 10);
    const position = n % 10;
    const upper = [1, 2, 5, 6].includes(quadrant);
    const primary = quadrant >= 5;
    const [md, bl, hc, hr, kind] = (primary ? CHILD : ADULT)[upper ? 'upper' : 'lower'][position];

    return { n, md, bl, hc, hr, kind, upper, primary, position, right: [1, 4, 5, 8].includes(quadrant), quadrant };
}

/** Donde se pone un implante si la pieza falta: una de adulto que no sea la muela del juicio. */
const takesImplant = (n) => Math.floor(n / 10) <= 4 && n % 10 !== 8;

/* ---------- Cada pieza, armada como un torno: anillos de la raíz a la corona ---------- */

// Perfil de la corona de abajo (0) arriba (1): ancho, grosor y alto, en proporción a sus medidas.
const PROFILES = {
    molar: { s: [0, 0.12, 0.25, 0.4, 0.55, 0.68, 0.78, 0.86, 0.93, 1], a: [0.8, 0.9, 0.98, 1, 0.98, 0.92, 0.8, 0.62, 0.38, 0], c: [0.82, 0.92, 0.99, 1, 0.97, 0.9, 0.78, 0.6, 0.36, 0], y: [0, 0.16, 0.34, 0.55, 0.74, 0.88, 0.96, 0.99, 0.95, 0.9], p: 2.7 },
    premolar: { s: [0, 0.12, 0.25, 0.4, 0.55, 0.68, 0.78, 0.86, 0.93, 1], a: [0.78, 0.9, 0.98, 1, 0.97, 0.9, 0.78, 0.6, 0.36, 0], c: [0.82, 0.93, 1, 1, 0.96, 0.88, 0.76, 0.58, 0.34, 0], y: [0, 0.16, 0.34, 0.55, 0.74, 0.88, 0.96, 0.99, 0.95, 0.9], p: 2.35 },
    canine: { s: [0, 0.15, 0.3, 0.45, 0.6, 0.72, 0.82, 0.9, 0.96, 1], a: [0.74, 0.88, 0.97, 1, 0.95, 0.82, 0.62, 0.4, 0.18, 0], c: [0.84, 0.95, 1, 0.98, 0.9, 0.76, 0.58, 0.38, 0.17, 0], y: [0, 0.18, 0.38, 0.56, 0.72, 0.84, 0.92, 0.97, 0.995, 1], p: 2.15 },
    incisor: { s: [0, 0.15, 0.3, 0.45, 0.6, 0.75, 0.86, 0.94, 0.985, 1], a: [0.74, 0.86, 0.95, 0.99, 1, 0.99, 0.96, 0.9, 0.7, 0], c: [0.86, 0.98, 1, 0.92, 0.78, 0.58, 0.4, 0.24, 0.12, 0], y: [0, 0.16, 0.33, 0.5, 0.66, 0.81, 0.91, 0.975, 0.995, 1], p: 2.3 },
};

// Las cúspides de las muelas, en proporción a la corona: [ancho, grosor, alto].
const CUSPS = {
    molar: [[0.42, 0.4, 1], [-0.42, 0.4, 0.95], [0.4, -0.42, 0.9], [-0.42, -0.4, 0.8]],
    premolar: [[0, 0.42, 1], [0, -0.42, 0.75]],
};

/** Interpola un canal del perfil (Catmull-Rom) en s, de 0 a 1. */
function profileAt(profile, channel, s) {
    const xs = profile.s;
    const ys = profile[channel];
    let i = 0;

    while (i < xs.length - 2 && s > xs[i + 1]) {
        i++;
    }

    const t = (s - xs[i]) / (xs[i + 1] - xs[i]);
    const p0 = ys[Math.max(0, i - 1)];
    const p1 = ys[i];
    const p2 = ys[i + 1];
    const p3 = ys[Math.min(ys.length - 1, i + 2)];

    return 0.5 * (2 * p1 + (-p0 + p2) * t + (2 * p0 - 5 * p1 + 4 * p2 - p3) * t * t + (-p0 + 3 * p1 - 3 * p2 + p3) * t * t * t);
}

const SEGMENTS = 40;
const geometryCache = new Map();

/**
 * La pieza con la unión de corona y raíz en y = 0, la corona hacia +y, el ancho en x y la cara de afuera hacia +z.
 * Guarda en userData en qué parte está cada vértice, para pintar las caras como en el odontograma.
 */
function toothGeometry(tooth, { crownOnly = false, root = tooth.hr } = {}) {
    const key = [tooth.kind, tooth.md, tooth.bl, tooth.hc, root, crownOnly].join('|');

    if (geometryCache.has(key)) {
        return geometryCache.get(key).clone();
    }

    const profile = PROFILES[tooth.kind];
    const halfA = tooth.md / 2;
    const halfC = tooth.bl / 2;
    const rings = [];
    const rootRings = crownOnly ? 0 : 10;
    const crownRings = 26;

    for (let k = 1; k <= rootRings; k++) {
        const t = k / rootRings;
        const taper = 0.2 + 0.8 * (1 - Math.pow(1 - t, 2.2));
        rings.push({ part: 0, s: t, y: -root * (1 - t), a: 0.8 * halfA * taper, c: 0.84 * halfC * taper, p: 2.1 });
    }

    for (let k = crownOnly ? 0 : 1; k < crownRings; k++) {
        const s = k / crownRings;
        rings.push({ part: 1, s, y: profileAt(profile, 'y', s) * tooth.hc, a: profileAt(profile, 'a', s) * halfA, c: profileAt(profile, 'c', s) * halfC, p: profile.p });
    }

    const positions = [];
    const info = { s: [], theta: [], crown: [] };
    const bottomY = crownOnly ? -0.6 : -root - 0.5;
    positions.push(0, bottomY, 0);
    info.s.push(0);
    info.theta.push(0);
    info.crown.push(crownOnly ? 1 : 0);

    for (const ring of rings) {
        for (let u = 0; u < SEGMENTS; u++) {
            const theta = (u / SEGMENTS) * Math.PI * 2;
            const cos = Math.cos(theta);
            const sin = Math.sin(theta);
            let x = ring.a * Math.sign(cos) * Math.pow(Math.abs(cos), 2 / ring.p);
            let z = ring.c * Math.sign(sin) * Math.pow(Math.abs(sin), 2 / ring.p);
            let y = ring.y;

            if (ring.part === 1) {
                const nx = x / halfA;
                const nz = z / halfC;

                // Cúspides y fosa al centro, solo en la parte de arriba de las muelas.
                if (CUSPS[tooth.kind]) {
                    let bump = -0.07 * Math.exp(-(nx * nx + nz * nz) / 0.06);

                    for (const [cx, cz, height] of CUSPS[tooth.kind]) {
                        bump += 0.15 * height * Math.exp(-((nx - cx) ** 2 + (nz - cz) ** 2) / 0.09);
                    }
                    y += bump * tooth.hc * smooth(ring.s, 0.6, 0.9);
                }

                // Los dientes de adelante son cóncavos por dentro (forma de pala).
                if (tooth.kind === 'incisor' && z < 0) {
                    z += 0.22 * halfC * smooth(ring.s, 0.25, 0.55) * (1 - smooth(ring.s, 0.85, 1)) * (1 - nx * nx);
                }
            }

            positions.push(x, y, z);
            info.s.push(ring.s);
            info.theta.push(theta);
            info.crown.push(ring.part);
        }
    }

    const topY = profileAt(profile, 'y', 1) * tooth.hc + (CUSPS[tooth.kind] ? -0.07 * tooth.hc : 0);
    positions.push(0, topY, 0);
    info.s.push(1);
    info.theta.push(0);
    info.crown.push(1);

    const indices = [];
    const top = positions.length / 3 - 1;
    const ringStart = (r) => 1 + r * SEGMENTS;

    // Las caras miran hacia afuera: vistas desde afuera, sus vértices van en contra del reloj.
    for (let u = 0; u < SEGMENTS; u++) {
        const next = (u + 1) % SEGMENTS;
        indices.push(0, ringStart(0) + u, ringStart(0) + next);
    }

    for (let r = 0; r < rings.length - 1; r++) {
        for (let u = 0; u < SEGMENTS; u++) {
            const next = (u + 1) % SEGMENTS;
            const a = ringStart(r) + u;
            const b = ringStart(r) + next;
            const c = ringStart(r + 1) + u;
            const d = ringStart(r + 1) + next;
            indices.push(a, d, b, a, c, d);
        }
    }

    const last = rings.length - 1;

    for (let u = 0; u < SEGMENTS; u++) {
        const next = (u + 1) % SEGMENTS;
        indices.push(top, ringStart(last) + next, ringStart(last) + u);
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();
    geometry.userData = { s: Float32Array.from(info.s), theta: Float32Array.from(info.theta), crown: Uint8Array.from(info.crown), kind: tooth.kind };
    geometryCache.set(key, geometry);

    return geometry.clone();
}

/**
 * Pinta la pieza: el esmalte más amarillo en el cuello y más claro en el borde, la raíz, el tinte de lo que tiene
 * la pieza entera y cada cara marcada en el odontograma (rojo por tratar, azul tratada).
 */
function paintTooth(geometry, tooth, { tint = null, tintAmount = 0, surfaces = {} } = {}) {
    const { s, theta, crown } = geometry.userData;
    const count = s.length;
    const colors = new Float32Array(count * 3);
    const color = new THREE.Color();
    const posterior = tooth.kind === 'molar' || tooth.kind === 'premolar';
    const mesialSign = tooth.right ? 1 : -1;
    const marked = Object.entries(surfaces);

    for (let i = 0; i < count; i++) {
        if (crown[i]) {
            color.lerpColors(COLOR.enamelNeck, COLOR.enamel, smooth(s[i], 0, 0.45));
            color.lerp(COLOR.enamelTip, smooth(s[i], 0.8, 1) * 0.8);
        } else {
            color.copy(COLOR.root);
        }

        if (tint) {
            color.lerp(tint, tintAmount);
        }

        if (crown[i] && marked.length) {
            const top = posterior ? smooth(s[i], 0.66, 0.8) : smooth(s[i], 0.86, 0.95);
            const sides = (1 - top) * smooth(s[i], 0.04, 0.16);
            const cos = Math.cos(theta[i]);
            const sin = Math.sin(theta[i]);
            const weight = {
                O: top, I: top,
                V: sides * smooth(sin, 0.42, 0.72),
                L: sides * smooth(-sin, 0.42, 0.72),
                P: sides * smooth(-sin, 0.42, 0.72),
                M: sides * smooth(cos * mesialSign, 0.42, 0.72),
                D: sides * smooth(-cos * mesialSign, 0.42, 0.72),
            };

            for (const [surface, state] of marked) {
                const w = weight[surface] ?? 0;

                if (w > 0) {
                    color.lerp(state === 'bad' ? COLOR.bad : COLOR.good, 0.86 * w);
                }
            }
        }

        colors[i * 3] = color.r;
        colors[i * 3 + 1] = color.g;
        colors[i * 3 + 2] = color.b;
    }

    geometry.setAttribute('color', new THREE.BufferAttribute(colors, 3));

    return geometry;
}

/* ---------- Materiales ---------- */

const enamelMaterial = (gloss = false) => new THREE.MeshPhysicalMaterial({
    vertexColors: true,
    roughness: gloss ? 0.16 : 0.3,
    clearcoat: gloss ? 1 : 0.6,
    clearcoatRoughness: gloss ? 0.12 : 0.24,
    sheen: 0.25,
    sheenColor: new THREE.Color('#fff6e6'),
    sheenRoughness: 0.6,
});
const ghostMaterial = () => new THREE.MeshStandardMaterial({ color: COLOR.ghost, emissive: COLOR.ghost, emissiveIntensity: 0.35, roughness: 0.4, transparent: true, opacity: 0.2, depthWrite: false });
const gumMaterial = (opacity = 1) => new THREE.MeshPhysicalMaterial({
    vertexColors: true,
    roughness: 0.42,
    clearcoat: 0.45,
    clearcoatRoughness: 0.35,
    sheen: 0.6,
    sheenColor: new THREE.Color('#ffc9cf'),
    sheenRoughness: 0.45,
    transparent: opacity < 1,
    opacity,
    depthWrite: opacity >= 1,
});
const titanium = new THREE.MeshStandardMaterial({ color: '#b7c0ca', metalness: 1, roughness: 0.26 });
const goldTitanium = new THREE.MeshStandardMaterial({ color: '#d9b96c', metalness: 1, roughness: 0.3 });
const steel = new THREE.MeshStandardMaterial({ color: '#d9dee5', metalness: 1, roughness: 0.22 });

/* ---------- Escena, luz y cámara ---------- */

let renderer;

try {
    renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true, powerPreference: 'high-performance' });
} catch {
    note.textContent = 'Este equipo no puede mostrar el modelo en 3D. Al costado está lo que tiene cada pieza.';
    throw new Error('Sin WebGL');
}

renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
renderer.outputColorSpace = THREE.SRGBColorSpace;
renderer.toneMapping = THREE.ACESFilmicToneMapping;
renderer.toneMappingExposure = 1.05;
renderer.setClearColor(0x000000, 0);

/** Un estudio de fotos de mentira para los reflejos: arriba una luz grande, a la izquierda otra y a la derecha una suave. */
function studio() {
    const room = new THREE.Scene();
    const sphere = new THREE.SphereGeometry(60, 32, 16);
    const colors = [];
    const position = sphere.getAttribute('position');
    const top = new THREE.Color('#9fb6d6');
    const bottom = new THREE.Color('#0b1b33');
    const color = new THREE.Color();

    for (let i = 0; i < position.count; i++) {
        color.lerpColors(bottom, top, smooth(position.getY(i), -40, 50));
        colors.push(color.r, color.g, color.b);
    }

    sphere.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
    room.add(new THREE.Mesh(sphere, new THREE.MeshBasicMaterial({ side: THREE.BackSide, vertexColors: true })));

    const softbox = (width, height, x, y, z, intensity) => {
        const panel = new THREE.Mesh(new THREE.PlaneGeometry(width, height), new THREE.MeshBasicMaterial({ color: new THREE.Color(intensity, intensity, intensity), side: THREE.DoubleSide }));
        panel.position.set(x, y, z);
        panel.lookAt(0, 0, 0);
        room.add(panel);
    };
    softbox(40, 22, 0, 45, 20, 5);
    softbox(22, 30, -45, 12, 30, 3.2);
    softbox(18, 26, 45, 4, -12, 1.6);

    const pmrem = new THREE.PMREMGenerator(renderer);
    const texture = pmrem.fromScene(room, 0.03).texture;
    pmrem.dispose();

    return texture;
}

const environment = studio();

function lights(scene) {
    scene.environment = environment;
    scene.environmentIntensity = 0.9;
    const key = new THREE.DirectionalLight('#ffffff', 1.6);
    key.position.set(-35, 60, 70);
    const rim = new THREE.DirectionalLight('#9cc8ff', 1.1);
    rim.position.set(50, 25, -70);
    // Una luz que va con la cámara, para que se vea bien desde donde se mire (también desde abajo).
    const head = new THREE.DirectionalLight('#fff8ef', 0.7);
    scene.userData.head = head;
    scene.add(key, rim, head, new THREE.HemisphereLight('#ffffff', '#1b3357', 0.35));
}

const camera = new THREE.PerspectiveCamera(30, 1, 1, 2000);

/* ---------- Girar, acercar y mover con el dedo, el mouse o el teclado ---------- */

class Orbit {
    constructor(element, onInput) {
        this.element = element;
        this.onInput = onInput;
        this.goal = { theta: 0, phi: 1.3, radius: 150, target: new THREE.Vector3() };
        this.now = { theta: 0, phi: 1.3, radius: 150, target: new THREE.Vector3() };
        this.limits = { min: 30, max: 500 };
        this.pointers = new Map();
        this.moved = 0;

        element.addEventListener('pointerdown', (event) => this.down(event));
        element.addEventListener('pointermove', (event) => this.move(event));
        element.addEventListener('pointerup', (event) => this.up(event));
        element.addEventListener('pointercancel', (event) => this.up(event, true));
        element.addEventListener('wheel', (event) => {
            event.preventDefault();
            this.zoom(Math.exp(event.deltaY * 0.0012));
        }, { passive: false });
        element.addEventListener('keydown', (event) => this.key(event));
        element.addEventListener('contextmenu', (event) => event.preventDefault());
    }

    set(view, instant = false) {
        Object.assign(this.goal, { theta: view.theta, phi: view.phi, radius: view.radius });
        this.goal.target.copy(view.target);
        // El ángulo va por el camino corto.
        this.goal.theta = this.now.theta + MathUtils.euclideanModulo(this.goal.theta - this.now.theta + Math.PI, Math.PI * 2) - Math.PI;

        if (instant || reduceMotion) {
            Object.assign(this.now, { theta: this.goal.theta, phi: this.goal.phi, radius: this.goal.radius });
            this.now.target.copy(this.goal.target);
        }
    }

    rotate(dx, dy) {
        this.goal.theta -= dx;

        // El corte del implante se mira de frente: no se da toda la vuelta.
        if (this.limits.theta) {
            this.goal.theta = MathUtils.clamp(this.goal.theta, -this.limits.theta, this.limits.theta);
        }

        this.goal.phi = MathUtils.clamp(this.goal.phi - dy, 0.08, Math.PI - 0.08);
    }

    zoom(factor) {
        this.goal.radius = MathUtils.clamp(this.goal.radius * factor, this.limits.min, this.limits.max);
        this.onInput();
    }

    pan(dx, dy) {
        const offset = new THREE.Vector3();
        const right = new THREE.Vector3().setFromMatrixColumn(camera.matrix, 0);
        const up = new THREE.Vector3().setFromMatrixColumn(camera.matrix, 1);
        const scale = this.now.radius * 0.0016;
        offset.addScaledVector(right, -dx * scale).addScaledVector(up, dy * scale);
        this.goal.target.add(offset);
    }

    down(event) {
        this.element.setPointerCapture(event.pointerId);
        this.pointers.set(event.pointerId, { x: event.clientX, y: event.clientY, startX: event.clientX, startY: event.clientY, time: performance.now(), button: event.button, shift: event.shiftKey });
        this.moved = 0;
        this.element.classList.add('is-dragging');
    }

    move(event) {
        const pointer = this.pointers.get(event.pointerId);

        if (!pointer) {
            this.onHover?.(event);

            return;
        }

        const dx = event.clientX - pointer.x;
        const dy = event.clientY - pointer.y;
        pointer.x = event.clientX;
        pointer.y = event.clientY;
        this.moved += Math.abs(dx) + Math.abs(dy);

        if (this.pointers.size === 2) {
            const [a, b] = [...this.pointers.values()];
            const distance = Math.hypot(a.x - b.x, a.y - b.y);

            if (this.pinch) {
                this.zoom(this.pinch.distance / Math.max(distance, 1));
                this.pan((a.x + b.x) / 2 - this.pinch.cx, (a.y + b.y) / 2 - this.pinch.cy);
            }

            this.pinch = { distance, cx: (a.x + b.x) / 2, cy: (a.y + b.y) / 2 };
        } else if (pointer.button === 2 || pointer.shift) {
            this.pan(dx, dy);
        } else {
            this.rotate(dx * 0.0085, dy * 0.0085);
        }

        this.onInput();
    }

    up(event, cancelled = false) {
        const pointer = this.pointers.get(event.pointerId);
        this.pointers.delete(event.pointerId);
        this.pinch = null;

        if (this.pointers.size === 0) {
            this.element.classList.remove('is-dragging');
        }

        if (pointer && !cancelled && this.moved < 8 && performance.now() - pointer.time < 600) {
            this.onTap?.(event);
        }
    }

    key(event) {
        const step = { ArrowLeft: [0.16, 0], ArrowRight: [-0.16, 0], ArrowUp: [0, 0.12], ArrowDown: [0, -0.12] }[event.key];

        if (step) {
            event.preventDefault();
            this.rotate(-step[0], -step[1]);
            this.onInput();
        } else if (event.key === '+' || event.key === '=') {
            this.zoom(0.85);
        } else if (event.key === '-') {
            this.zoom(1.18);
        }
    }

    /** Acerca lo de ahora a lo pedido, suave. Dice si todavía se mueve. */
    update(dt) {
        const k = 1 - Math.exp(-dt * 9);
        const now = this.now;
        const goal = this.goal;
        now.theta += (goal.theta - now.theta) * k;
        now.phi += (goal.phi - now.phi) * k;
        now.radius += (goal.radius - now.radius) * k;
        now.target.lerp(goal.target, k);
        const moving = Math.abs(goal.theta - now.theta) > 1e-4 || Math.abs(goal.phi - now.phi) > 1e-4 || Math.abs(goal.radius - now.radius) > 0.02 || now.target.distanceToSquared(goal.target) > 1e-4;
        const sinPhi = Math.sin(now.phi);
        camera.position.set(now.target.x + now.radius * sinPhi * Math.sin(now.theta), now.target.y + now.radius * Math.cos(now.phi), now.target.z + now.radius * sinPhi * Math.cos(now.theta));
        camera.lookAt(now.target);

        return moving;
    }
}

/* ---------- La boca: dos arcos con sus piezas y su encía ---------- */

// La forma del arco (mitad izquierda del paciente; la derecha es su espejo), en mm.
const ARCH = {
    upper: [[0, 0], [8, -2.5], [15, -7.5], [20, -14], [23.5, -21], [25.5, -29], [27, -38], [28.5, -48], [29.5, -57], [30, -66]],
    lower: [[0, -1.8], [6, -3.8], [12, -7.8], [17, -13.3], [20.5, -20.3], [22.8, -28.3], [24.5, -37.8], [25.8, -47.3], [26.8, -56.5], [27.3, -65.5]],
};
const OCCLUSION = 0.5;
const GUM_DEPTH = 11.5;
const CONTACT = 0.25;
const allPrimary = data.teeth.length > 0 && data.teeth.every((tooth) => tooth.primary);

function archCurve(which) {
    const scale = allPrimary ? [0.8, 0.72] : [1, 1];
    const half = ARCH[which].map(([x, z]) => new THREE.Vector3(x * scale[0], 0, z * scale[1]));
    const points = [...half.slice(1).reverse().map((p) => new THREE.Vector3(-p.x, 0, p.z)), ...half];

    return new THREE.CatmullRomCurve3(points, false, 'centripetal');
}

const SPAN_CODES = ['protesis_fija', 'protesis_removible', 'protesis_total', 'ortodoncia_fija'];

/** Lo que cubre cada pieza: puente, prótesis o brackets, con su estado. */
function spansByTooth() {
    const result = new Map();

    for (const span of data.spans) {
        if (!SPAN_CODES.includes(span.code)) {
            continue;
        }

        for (const n of span.teeth) {
            result.set(n, [...(result.get(n) ?? []), span]);
        }
    }

    return result;
}

const toothMeshes = [];
const spanOf = spansByTooth();

/** Cómo se ve una pieza según lo que tiene: tinte, brillo, si falta, si está hundida o girada. */
function lookOf(tooth) {
    const marks = tooth.marks ?? {};
    const spans = spanOf.get(tooth.n) ?? [];
    const bad = Object.entries(marks).filter(([, state]) => state === 'bad').map(([code]) => code);
    const good = Object.entries(marks).filter(([, state]) => state === 'good').map(([code]) => code);
    const spanBad = spans.some((span) => span.state === 'bad' && span.code !== 'ortodoncia_fija');
    const spanGood = spans.some((span) => span.state === 'good' && span.code !== 'ortodoncia_fija');
    const prosthesis = spans.some((span) => span.code.startsWith('protesis'));
    const look = { tint: null, amount: 0, gloss: false, missing: tooth.missing, pontic: false, stump: false, sink: 0, lift: 0, turn: 0, scale: 1, brackets: spans.some((span) => span.code === 'ortodoncia_fija') };

    // Con el implante ya colocado y sin la corona (pasos 3 y 4 de su plan), se ve la tapita sobre la encía.
    const implant = data.implant;

    if (implant && implant.tooth === tooth.n && implant.current !== null && !implant.done && implant.current >= 3 && implant.current <= 4) {
        look.healing = true;
        look.missing = false;
    }

    if (tooth.missing && prosthesis) {
        look.missing = false;
        look.pontic = true;
        look.gloss = true;
    }

    if (bad.includes('remanente_radicular')) {
        look.stump = true;
    }

    if (bad.length > 0 || spanBad) {
        look.tint = COLOR.bad;
        look.amount = bad.includes('extraccion_indicada') ? 0.6 : 0.45;
    } else if (good.some((code) => ['corona', 'implante', 'tratamiento_pulpar'].includes(code)) || spanGood) {
        look.tint = COLOR.good;
        look.amount = 0.3;
    }

    if ('corona' in marks || 'corona_temporal' in marks || 'implante' in marks || look.pontic) {
        look.gloss = true;
    }

    look.sink = ('erupcion' in marks ? 0.45 : 0) + ('intruida' in marks ? 0.2 : 0) + ('impactacion' in marks ? 0.75 : 0);
    look.lift = 'extruida' in marks ? 1.6 : 0;
    look.turn = 'giroversion' in marks ? 0.45 : 0;
    look.scale = 'macrodoncia' in marks ? 1.15 : ('microdoncia' in marks ? 0.8 : 1);

    return look;
}

/**
 * Un arco armado hacia arriba (la corona hacia +y, la unión con la raíz bajo el plano en que se muerden): el de arriba
 * es el mismo, dado vuelta. Cada pieza va en su lugar del arco según su ancho, de la línea del medio hacia atrás.
 */
function buildArch(which) {
    const group = new THREE.Group();
    const teeth = data.teeth.filter((tooth) => tooth.upper === (which === 'upper')).map((tooth) => ({ ...tooth, ...dims(tooth.n), look: lookOf(tooth) }));
    const curve = archCurve(which);
    const length = curve.getLength();
    const placed = [];

    for (const right of [true, false]) {
        let distance = 0;

        for (const tooth of teeth.filter((t) => t.right === right).sort((a, b) => a.position - b.position)) {
            const center = distance + tooth.md / 2 + CONTACT / 2;
            distance += tooth.md + CONTACT;
            const u = MathUtils.clamp(0.5 + (right ? -center : center) / length, 0, 1);
            placed.push({ ...tooth, u, from: (right ? -1 : 1) * (center - tooth.md / 2), to: (right ? -1 : 1) * (center + tooth.md / 2), arc: right ? -center : center });
        }
    }

    const brackets = [];

    for (const tooth of placed) {
        const point = curve.getPointAt(tooth.u);
        const tangent = curve.getTangentAt(tooth.u);
        const buccal = new THREE.Vector3().crossVectors(tangent, new THREE.Vector3(0, 1, 0)).normalize();
        const xAxis = new THREE.Vector3().crossVectors(new THREE.Vector3(0, 1, 0), buccal).normalize();
        const basis = new THREE.Matrix4().makeBasis(xAxis, new THREE.Vector3(0, 1, 0), buccal);
        const tilt = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), tooth.kind === 'incisor' ? (which === 'upper' ? 0.2 : 0.12) : tooth.kind === 'canine' ? 0.08 : 0);
        const turn = new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), tooth.look.turn);
        const quaternion = new THREE.Quaternion().setFromRotationMatrix(basis).multiply(tilt).multiply(turn);
        const cej = -(OCCLUSION + tooth.hc) - tooth.look.sink * tooth.hc + tooth.look.lift - (tooth.look.stump ? tooth.hc * 0.92 : 0);
        tooth.cej = -(OCCLUSION + tooth.hc);
        tooth.buccal = buccal;

        let mesh;

        if (tooth.look.healing) {
            // La tapita de cicatrización: lo único que se ve del implante mientras el hueso lo abraza.
            mesh = new THREE.Mesh(new THREE.CylinderGeometry(2.3, 2.5, 2.6, 32), titanium.clone());
            mesh.position.set(point.x, tooth.cej + 1.6, point.z);
            mesh.userData.tooth = tooth;
            group.add(mesh);
            toothMeshes.push(mesh);
            continue;
        }

        if (tooth.look.missing) {
            const geometry = toothGeometry(tooth, { crownOnly: true });
            mesh = new THREE.Mesh(geometry, ghostMaterial());
            mesh.renderOrder = 4;
        } else {
            // En la boca la raíz queda dentro de la encía: más corta, para que no la atraviese.
            const geometry = paintTooth(toothGeometry(tooth, { crownOnly: tooth.look.pontic, root: Math.min(tooth.hr, GUM_DEPTH - 4) }), tooth, {
                tint: tooth.look.stump ? COLOR.stump : tooth.look.tint,
                tintAmount: tooth.look.stump ? 0.6 : tooth.look.amount,
                surfaces: tooth.surfaces,
            });
            mesh = new THREE.Mesh(geometry, enamelMaterial(tooth.look.gloss));
        }

        mesh.position.set(point.x, cej, point.z);
        mesh.quaternion.copy(quaternion);
        mesh.scale.setScalar(tooth.look.scale);
        mesh.userData.tooth = tooth;
        group.add(mesh);
        toothMeshes.push(mesh);

        if (tooth.look.brackets && !tooth.look.missing) {
            const bracket = new THREE.Mesh(new THREE.BoxGeometry(Math.min(3, tooth.md * 0.45), 2.6, 1.1), steel);
            bracket.position.set(0, tooth.hc * 0.5, tooth.bl / 2 * 0.98 + 0.45);
            mesh.add(bracket);
            brackets.push(bracket);
        }
    }

    group.add(buildGum(curve, length, placed));

    if (brackets.length > 1) {
        group.updateMatrixWorld(true);
        const points = brackets.map((bracket) => group.worldToLocal(bracket.getWorldPosition(new THREE.Vector3()).add(new THREE.Vector3())));
        const wire = new THREE.Mesh(new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), points.length * 8, 0.32, 8), steel);
        group.add(wire);
    }

    group.userData.placed = placed;

    return group;
}

/**
 * La encía: un tubo a lo largo del arco que abraza el cuello de cada pieza, sube entre pieza y pieza (papila) y queda
 * como reborde liso donde falta una.
 */
function buildGum(curve, length, placed) {
    const ordered = [...placed].sort((a, b) => a.arc - b.arc);
    const first = ordered[0];
    const last = ordered[ordered.length - 1];
    const start = (first?.from ?? -10) - 5;
    const end = (last?.to ?? 10) + 5;
    const samples = Math.max(60, Math.round((end - start) * 2.2));
    const toothAt = (d) => ordered.find((t) => Math.min(t.from, t.to) - CONTACT <= d && d <= Math.max(t.from, t.to) + CONTACT) ?? (d < 0 ? first : last);
    const boundaries = [];

    for (let i = 0; i < ordered.length - 1; i++) {
        if (!ordered[i].look.missing && !ordered[i + 1].look.missing) {
            boundaries.push((Math.max(ordered[i].from, ordered[i].to) + Math.min(ordered[i + 1].from, ordered[i + 1].to)) / 2);
        }
    }

    const positions = [];
    const colors = [];
    const ringSize = 44;
    const color = new THREE.Color();
    const shape = new THREE.CatmullRomCurve3([], true, 'centripetal');
    let rings = 0;

    for (let i = 0; i <= samples; i++) {
        const d = start + ((end - start) * i) / samples;
        const u = MathUtils.clamp(0.5 + d / length, 0.001, 0.999);
        const point = curve.getPointAt(u);
        const tangent = curve.getTangentAt(u);
        const buccal = new THREE.Vector3().crossVectors(tangent, new THREE.Vector3(0, 1, 0)).normalize();
        const tooth = toothAt(d);
        const width = (tooth?.bl ?? 8) * 0.5 * 0.88;
        const cej = -(OCCLUSION + (tooth?.hc ?? 8));
        let papilla = 0;

        for (const boundary of boundaries) {
            papilla = Math.max(papilla, Math.exp(-(((d - boundary) / 1.5) ** 2)));
        }

        // Detrás de la última muela y donde falta una pieza la encía baja y queda lisa.
        const outside = d < (first?.from ?? 0) ? smooth((first?.from ?? 0) - d, 0, 4) : d > (last?.to ?? 0) ? smooth(d - (last?.to ?? 0), 0, 4) : 0;
        const ridge = tooth?.look.missing ? 1 : 0;
        const margin = cej + 0.6 + papilla * 2.2 - ridge * 1.8 - outside * 2.5;
        const bottom = margin - GUM_DEPTH;
        const end01 = Math.min(smooth(i, 0, 3), smooth(samples - i, 0, 3));
        const w = width * (0.55 + 0.45 * end01);
        const outline = [
            [w * 0.86, margin], [w + 0.9, margin - 1.3], [w + 1.5, margin - 4.5], [w + 1.7, margin - 8.5], [w + 1.1, bottom + 2], [w * 0.6, bottom],
            [-w * 0.6, bottom], [-(w + 1.1), bottom + 2], [-(w + 1.5), margin - 8.5], [-(w + 1.3), margin - 4.5], [-(w + 0.8), margin - 1.3], [-w * 0.86, margin],
            [-w * 0.35, margin + 0.4], [w * 0.35, margin + 0.4],
        ];
        shape.points = outline.map(([n, y]) => new THREE.Vector3(n, y, 0));

        for (let k = 0; k < ringSize; k++) {
            const p = shape.getPoint(k / ringSize);
            const squeeze = end01 < 1 ? MathUtils.lerp(0.35, 1, end01) : 1;
            const y = MathUtils.lerp(margin - GUM_DEPTH / 2, p.y, squeeze);
            positions.push(point.x + buccal.x * p.x * squeeze, y, point.z + buccal.z * p.x * squeeze);
            const depth = margin - y;
            color.lerpColors(COLOR.gumEdge, COLOR.gum, smooth(depth, 0, 2.5)).lerp(COLOR.gumDeep, smooth(depth, 4, 13) * 0.7);
            colors.push(color.r, color.g, color.b);
        }

        rings++;
    }

    const indices = [];

    for (let r = 0; r < rings - 1; r++) {
        for (let k = 0; k < ringSize; k++) {
            const next = (k + 1) % ringSize;
            const a = r * ringSize + k;
            const b = r * ringSize + next;
            const c = (r + 1) * ringSize + k;
            const d = (r + 1) * ringSize + next;
            indices.push(a, b, d, a, d, c);
        }
    }

    // Las puntas, cerradas.
    for (const [r, flip] of [[0, false], [rings - 1, true]]) {
        const center = new THREE.Vector3();

        for (let k = 0; k < ringSize; k++) {
            center.add(new THREE.Vector3(positions[(r * ringSize + k) * 3], positions[(r * ringSize + k) * 3 + 1], positions[(r * ringSize + k) * 3 + 2]));
        }

        center.divideScalar(ringSize);
        const index = positions.length / 3;
        positions.push(center.x, center.y, center.z);
        colors.push(COLOR.gum.r, COLOR.gum.g, COLOR.gum.b);

        for (let k = 0; k < ringSize; k++) {
            const next = (k + 1) % ringSize;
            indices.push(...(flip ? [index, r * ringSize + k, r * ringSize + next] : [index, r * ringSize + next, r * ringSize + k]));
        }
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();

    return new THREE.Mesh(geometry, gumMaterial());
}

const mouth = { scene: new THREE.Scene(), upper: null, lower: null, jaw: new THREE.Group(), open: false };
const HINGE = new THREE.Vector3(0, 10, -62);
const JAW = { closed: 0.07, open: 0.36 };
lights(mouth.scene);
mouth.upper = buildArch('upper');
mouth.upper.scale.y = -1;
mouth.lower = buildArch('lower');
mouth.jaw.position.copy(HINGE);
mouth.lower.position.copy(HINGE).negate();
mouth.jaw.add(mouth.lower);
mouth.scene.add(mouth.upper, mouth.jaw);
mouth.jaw.rotation.x = JAW.closed;

/* ---------- El implante, paso a paso ---------- */

/** El implante: cuerpo de titanio con su rosca, la plataforma arriba (y = 0) y la punta abajo. */
function implantModel(diameter = 4.1, length = 10) {
    const r = diameter / 2;
    const profile = [[0, -length], [r * 0.5, -length + 0.12], [r * 0.76, -length + 0.55], [r * 0.86, -length + 1.6], [r * 0.95, -length * 0.55], [r, -1.3], [r, -0.3], [r * 0.9, 0], [r * 0.42, 0], [r * 0.42, -0.05], [0, -0.05]];
    const radiusAt = (y) => {
        for (let i = 0; i < profile.length - 1; i++) {
            const [r0, y0] = profile[i];
            const [r1, y1] = profile[i + 1];

            if (y >= y0 && y <= y1) {
                return MathUtils.lerp(r0, r1, (y - y0) / Math.max(y1 - y0, 1e-6));
            }
        }

        return r;
    };
    const group = new THREE.Group();
    group.add(new THREE.Mesh(new THREE.LatheGeometry(profile.map(([x, y]) => new THREE.Vector2(x, y)), 48), titanium));
    const top = -0.9;
    const bottom = -length + 1.1;
    const turns = (top - bottom) / 0.8;

    class Thread extends THREE.Curve {
        getPoint(t, target = new THREE.Vector3()) {
            const y = top - t * (top - bottom);
            const angle = t * turns * Math.PI * 2;
            const radius = radiusAt(y) + 0.05;

            return target.set(Math.cos(angle) * radius, y, Math.sin(angle) * radius);
        }
    }

    group.add(new THREE.Mesh(new THREE.TubeGeometry(new Thread(), Math.round(turns * 40), 0.24, 7, false), titanium));
    group.add(new THREE.Mesh(new THREE.CylinderGeometry(0.75, 0.75, 0.06, 6), new THREE.MeshStandardMaterial({ color: '#56606b', metalness: 1, roughness: 0.5 })));
    group.userData = { radius: r, length };

    return group;
}

/** El pilar: la pieza dorada que va sobre el implante y sostiene la corona. */
function abutmentModel() {
    const profile = [[0, 0], [1.85, 0], [2.05, 0.35], [2.05, 1.35], [1.65, 1.7], [1.5, 2.2], [1.25, 5.6], [1, 5.95], [0, 6]];

    return new THREE.Mesh(new THREE.LatheGeometry(profile.map(([x, y]) => new THREE.Vector2(x, y)), 48), goldTitanium);
}

/** Textura del hueso por dentro (esponjoso): poros de varios tamaños sobre un fondo marfil. Se repite cada 12 mm. */
function boneTexture() {
    const size = 256;
    const canvasTexture = document.createElement('canvas');
    canvasTexture.width = size;
    canvasTexture.height = size;
    const context = canvasTexture.getContext('2d');
    context.fillStyle = '#f2e6cc';
    context.fillRect(0, 0, size, size);

    // Cada poro se dibuja también corrido un tamaño de la textura, para que no se note el borde al repetirse.
    const pore = (x, y, rx, ry, angle, fill) => {
        context.fillStyle = fill;

        for (const dx of [-size, 0, size]) {
            for (const dy of [-size, 0, size]) {
                context.beginPath();
                context.ellipse(x + dx, y + dy, rx, ry, angle, 0, Math.PI * 2);
                context.fill();
            }
        }
    };

    for (let i = 0; i < 260; i++) {
        const radius = 2.5 + Math.random() * 7;
        pore(Math.random() * size, Math.random() * size, radius, radius * (0.55 + Math.random() * 0.5), Math.random() * Math.PI, `rgba(${196 + Math.random() * 20}, ${150 + Math.random() * 20}, ${112 + Math.random() * 18}, ${0.22 + Math.random() * 0.22})`);
    }

    for (let i = 0; i < 160; i++) {
        pore(Math.random() * size, Math.random() * size, 0.8 + Math.random() * 1.6, 0.8 + Math.random() * 1.4, 0, 'rgba(255, 250, 238, 0.55)');
    }

    const texture = new THREE.CanvasTexture(canvasTexture);
    texture.colorSpace = THREE.SRGBColorSpace;
    texture.wrapS = THREE.RepeatWrapping;
    texture.wrapT = THREE.RepeatWrapping;
    texture.anisotropy = 4;

    return texture;
}

/**
 * Medio bloque del arco, de z = 0 hacia adentro, a lo largo de x: como una maqueta cortada por la mitad para ver el
 * interior. El perfil (z, y) va de un punto en z = 0, por atrás, hasta otro en z = 0; el corte los une. Grupo 0: la
 * superficie de afuera; grupo 1: el corte y los dos extremos, con las coordenadas de textura en mm / 12.
 */
function sectionBlock(outline, length) {
    const curve = new THREE.SplineCurve(outline.map(([z, y]) => new THREE.Vector2(z, y)));
    const profile = curve.getSpacedPoints(64);
    const half = length / 2;
    const positions = [];
    const normals = [];
    const uvs = [];
    const indices = [];
    const geometry = new THREE.BufferGeometry();

    // Por fuera: el perfil barrido a lo largo de x, con normales suaves.
    for (let i = 0; i < profile.length; i++) {
        const before = profile[Math.max(0, i - 1)];
        const after = profile[Math.min(profile.length - 1, i + 1)];
        const tangent = new THREE.Vector2().subVectors(after, before).normalize();

        for (const x of [-half, half]) {
            positions.push(x, profile[i].y, profile[i].x);
            normals.push(0, tangent.x, -tangent.y);
            uvs.push(x / 12, i / 12);
        }
    }

    for (let i = 0; i < profile.length - 1; i++) {
        const a = i * 2;
        indices.push(a, a + 2, a + 1, a + 1, a + 2, a + 3);
    }

    geometry.addGroup(0, indices.length, 0);
    const outside = indices.length;

    // El corte (z = 0) y los extremos (x = ±mitad), planos.
    const flat = (points, normal) => {
        const base = positions.length / 3;

        for (const [x, y, z] of points) {
            positions.push(x, y, z);
            normals.push(...normal);
            uvs.push((normal[0] !== 0 ? z : x) / 12, y / 12);
        }

        return base;
    };
    const first = profile[0];
    const last = profile[profile.length - 1];
    const cut = flat([[-half, last.y, 0], [half, last.y, 0], [half, first.y, 0], [-half, first.y, 0]], [0, 0, 1]);
    indices.push(...(first.y > last.y ? [cut, cut + 1, cut + 2, cut, cut + 2, cut + 3] : [cut, cut + 2, cut + 1, cut, cut + 3, cut + 2]));

    const triangles = THREE.ShapeUtils.triangulateShape(profile, []);

    for (const side of [-1, 1]) {
        const base = flat(profile.map((point) => [side * half, point.y, point.x]), [side, 0, 0]);
        const clockwise = THREE.ShapeUtils.isClockWise(profile);

        for (const [a, b, c] of triangles) {
            // Que la cara mire hacia afuera del bloque en cada extremo.
            indices.push(...((side === 1) !== clockwise ? [base + a, base + b, base + c] : [base + a, base + c, base + b]));
        }
    }

    geometry.addGroup(outside, indices.length - outside, 1);
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('normal', new THREE.Float32BufferAttribute(normals, 3));
    geometry.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
    geometry.setIndex(indices);

    return geometry;
}

/** Un brillo redondo que se desvanece hacia los bordes. */
function glowTexture() {
    const size = 128;
    const canvasTexture = document.createElement('canvas');
    canvasTexture.width = size;
    canvasTexture.height = size;
    const context = canvasTexture.getContext('2d');
    const gradient = context.createRadialGradient(size / 2, size / 2, 0, size / 2, size / 2, size / 2);
    gradient.addColorStop(0, 'rgba(255, 255, 255, 1)');
    gradient.addColorStop(0.55, 'rgba(255, 255, 255, 0.45)');
    gradient.addColorStop(1, 'rgba(255, 255, 255, 0)');
    context.fillStyle = gradient;
    context.fillRect(0, 0, size, size);
    const texture = new THREE.CanvasTexture(canvasTexture);
    texture.colorSpace = THREE.SRGBColorSpace;

    return texture;
}

/** La raíz de una pieza vecina, dibujada sobre el corte: su contorno y el conducto al medio. */
function rootSection(tooth, top) {
    const outline = [];
    const canal = [];

    for (let k = 0; k <= 16; k++) {
        const t = k / 16;
        const taper = 0.2 + 0.8 * (1 - Math.pow(1 - t, 2.2));
        outline.push([0.8 * (tooth.md / 2) * taper, -tooth.hr * (1 - t)]);
        canal.push([0.16 * (tooth.md / 2) * taper + 0.05, -tooth.hr * (1 - t) + 0.9]);
    }

    const shape = (points, upTo) => new THREE.Shape([
        ...points.map(([x, y]) => new THREE.Vector2(-x, y)),
        new THREE.Vector2(-points[points.length - 1][0], upTo),
        new THREE.Vector2(points[points.length - 1][0], upTo),
        ...[...points].reverse().map(([x, y]) => new THREE.Vector2(x, y)),
    ]);
    const group = new THREE.Group();
    const root = new THREE.Mesh(new THREE.ShapeGeometry(shape(outline, top), 4), new THREE.MeshStandardMaterial({ color: COLOR.root, roughness: 0.55 }));
    const pulp = new THREE.Mesh(new THREE.ShapeGeometry(shape(canal, top - 0.6), 4), new THREE.MeshStandardMaterial({ color: '#d99a8f', roughness: 0.7 }));
    pulp.position.z = 0.02;
    group.add(root, pulp);

    return group;
}

const implantView = { scene: new THREE.Scene(), group: null, tooth: null, step: 1, parts: null, clock: null };
lights(implantView.scene);

/** Arma el corte de la boca en esa pieza: las vecinas, el hueso y la encía transparentes, y el implante. */
function buildImplantScene(n) {
    if (implantView.group) {
        implantView.scene.remove(implantView.group);
    }

    const site = dims(n);
    const group = new THREE.Group();
    const neighborOf = (position) => {
        if (position < 1) {
            return dims((site.quadrant % 2 === 1 ? site.quadrant + 1 : site.quadrant - 1) * 10 + 1);
        }

        return position <= (site.primary ? 5 : 8) ? dims(site.quadrant * 10 + position) : null;
    };
    const mesial = neighborOf(site.position - 1);
    const distal = neighborOf(site.position + 1);
    // De frente se ve como en la boca: el lado derecho del paciente a la izquierda.
    const mesialSide = site.right ? 1 : -1;
    let reach = site.md / 2 + 3;

    for (const [neighbor, sideSign] of [[mesial, mesialSide], [distal, -mesialSide]]) {
        if (!neighbor) {
            continue;
        }

        // La corona entera y la raíz dibujada sobre el corte, como en una maqueta cortada.
        const x = sideSign * (site.md / 2 + neighbor.md / 2 + 0.6);
        const mesh = new THREE.Mesh(paintTooth(toothGeometry(neighbor, { crownOnly: true }), neighbor), enamelMaterial());
        mesh.position.set(x, 0, 0);
        const root = rootSection(neighbor, 0.4);
        root.position.set(x, 0, 0.03);
        group.add(mesh, root);
        reach = Math.max(reach, Math.abs(x) + neighbor.md / 2 + 2.5);
    }

    const length = reach * 2;
    const crest = -2.1;
    const boneInside = new THREE.MeshStandardMaterial({ map: boneTexture(), roughness: 0.9 });
    const bone = new THREE.Mesh(sectionBlock([[0, crest], [-2.6, -2.3], [-4.6, -2.9], [-6.1, -5.4], [-6.7, -10], [-6.5, -16], [-5.2, -19.2], [-2.6, -20.3], [0, -20.5]], length), [
        new THREE.MeshPhysicalMaterial({ color: '#f4ead6', roughness: 0.55, clearcoat: 0.2 }),
        boneInside,
    ]);
    // La capa dura del hueso, arriba del corte.
    const cortical = new THREE.Mesh(new THREE.PlaneGeometry(length, 0.8), new THREE.MeshStandardMaterial({ color: '#fbf5e8', roughness: 0.6 }));
    cortical.position.set(0, crest - 0.4, 0.01);
    const gumOutside = gumMaterial();
    gumOutside.vertexColors = false;
    gumOutside.color = COLOR.gum.clone();
    const gum = new THREE.Mesh(sectionBlock([[0, 1.3], [-2.7, 0.95], [-5.4, -0.5], [-6.9, -4.2], [-7.2, -7.6], [-6.3, -8], [-5.9, -5.6], [-4.3, -3.2], [-2.4, -2.6], [0, -2.4]], length), [
        gumOutside,
        new THREE.MeshStandardMaterial({ color: '#cf6f7d', roughness: 0.6 }),
    ]);
    group.add(bone, cortical, gum);

    const implant = implantModel(site.kind === 'molar' ? 4.8 : site.kind === 'incisor' && !site.upper ? 3.3 : 4.1, site.kind === 'molar' ? 10 : 11.5);
    const abutment = abutmentModel();
    const crown = new THREE.Mesh(paintTooth(toothGeometry(site, { crownOnly: true }), site), enamelMaterial(true));
    const seat = -2.4;

    // El escaneo de la evaluación y la medida del hueso.
    const scan = new THREE.Mesh(new THREE.BoxGeometry(length + 2, 0.25, 15), new THREE.MeshBasicMaterial({ color: COLOR.sky, transparent: true, opacity: 0, blending: THREE.AdditiveBlending, depthWrite: false }));
    const ruler = new THREE.Group();
    const rulerMaterial = new THREE.MeshBasicMaterial({ color: COLOR.sky, transparent: true, opacity: 0, depthWrite: false });
    ruler.add(new THREE.Mesh(new THREE.CylinderGeometry(0.12, 0.12, 15, 8), rulerMaterial));
    ruler.children[0].position.y = crest - 7.5;

    for (let mm = 0; mm <= 15; mm += 5) {
        const tick = new THREE.Mesh(new THREE.BoxGeometry(mm % 15 === 0 ? 2.4 : 1.2, 0.18, 0.18), rulerMaterial);
        tick.position.y = crest - mm;
        ruler.add(tick);
    }

    ruler.position.set(0, 0, 0.4);
    ruler.renderOrder = 6;

    // El hueso que abraza al implante: puntos que llegan hasta su superficie.
    const grains = 160;
    const grain = new THREE.InstancedMesh(new THREE.SphereGeometry(0.3, 10, 8), new THREE.MeshStandardMaterial({ color: '#fff1cf', emissive: '#f0c46e', emissiveIntensity: 0.6, roughness: 0.6, transparent: true, opacity: 0 }), grains);
    const paths = [];
    const implantRadius = implant.userData.radius;

    for (let i = 0; i < grains; i++) {
        paths.push({ side: i % 2 ? 1 : -1, y: seat - 0.6 - Math.random() * (implant.userData.length - 1.2), from: implantRadius + 1.4 + Math.random() * 3.2, to: implantRadius + 0.1 + Math.random() * 0.35, delay: Math.random() * 0.35 });
    }

    // Recién colocado, queda un espacio fino entre el hueso y el implante; el hueso nuevo lo va llenando.
    const gapWidth = implantRadius + 0.6;
    const gapDepth = implant.userData.length + 0.4;
    const gapShape = new THREE.Shape();
    gapShape.moveTo(-gapWidth, 0.2);
    gapShape.lineTo(-gapWidth, -gapDepth + gapWidth * 0.7);
    gapShape.quadraticCurveTo(-gapWidth, -gapDepth, 0, -gapDepth);
    gapShape.quadraticCurveTo(gapWidth, -gapDepth, gapWidth, -gapDepth + gapWidth * 0.7);
    gapShape.lineTo(gapWidth, 0.2);
    gapShape.closePath();
    const gap = new THREE.Mesh(new THREE.ShapeGeometry(gapShape, 12), new THREE.MeshBasicMaterial({ color: '#a7835d', transparent: true, opacity: 0, depthWrite: false }));
    gap.position.set(0, seat, 0.05);

    // Un brillo tibio sobre el corte, alrededor del implante, mientras el hueso se une a él.
    const halo = new THREE.Mesh(new THREE.PlaneGeometry(implantRadius * 2 + 5, implant.userData.length + 3), new THREE.MeshBasicMaterial({ map: glowTexture(), color: '#ffd98a', transparent: true, opacity: 0, blending: THREE.AdditiveBlending, depthWrite: false }));
    halo.position.set(0, seat - implant.userData.length / 2, 0.06);

    const shine = new THREE.PointLight('#ffffff', 0, 30);
    group.add(implant, abutment, crown, scan, ruler, gap, grain, halo, shine);

    if (site.upper) {
        group.scale.y = -1;
    }

    implantView.scene.add(group);
    Object.assign(implantView, { group, tooth: site, parts: { implant, abutment, crown, scan, ruler, rulerMaterial, gap, grain, paths, halo, shine, seat }, length });
}

/** Cómo queda cada paso al terminar (t = 1) y cómo se llega a él (t de 0 a 1). */
const STEPS = [
    // 1. Evaluación: el escaneo baja por el hueso y queda la medida.
    (p, t) => {
        hide(p, ['implant', 'abutment', 'crown']);
        grains(p, 0);
        p.scan.visible = t < 1;
        p.scan.position.y = MathUtils.lerp(2, -26, ease(t));
        p.scan.material.opacity = Math.sin(Math.PI * t) * 0.6;
        p.rulerMaterial.opacity = smooth(t, 0.45, 0.9) * 0.95;
        p.halo.material.opacity = 0;
        p.gap.material.opacity = 0;
        p.shine.intensity = 0;
    },
    // 2. Colocación del implante: baja y se atornilla en el hueso.
    (p, t) => {
        hide(p, ['abutment', 'crown']);
        grains(p, 0);
        p.scan.visible = false;
        p.rulerMaterial.opacity = (1 - smooth(t, 0, 0.3)) * 0.95;
        p.halo.material.opacity = 0;
        p.gap.material.opacity = smooth(t, 0.85, 1) * 0.45;
        p.implant.visible = true;
        const fall = smooth(t, 0, 0.4);
        const screw = smooth(t, 0.4, 1);
        p.implant.position.y = MathUtils.lerp(16, 1.5, easeOut(fall)) - (1.5 - p.seat) * ease(screw);
        p.implant.rotation.y = -ease(screw) * Math.PI * 5;
        p.shine.intensity = 0;
    },
    // 3. El hueso lo abraza: los puntos de hueso llegan al implante.
    (p, t) => {
        seat(p);
        hide(p, ['abutment', 'crown']);
        p.rulerMaterial.opacity = 0;
        grains(p, t);
        p.halo.material.opacity = Math.sin(Math.PI * Math.min(1, t * 1.1)) * 0.45 + smooth(t, 0.6, 1) * 0.14;
        p.gap.material.opacity = (1 - smooth(t, 0.15, 0.85)) * 0.45;
        p.shine.intensity = 0;
    },
    // 4. Pilar: baja y se enrosca sobre el implante.
    (p, t) => {
        seat(p);
        grains(p, 1);
        hide(p, ['crown']);
        p.abutment.visible = true;
        p.abutment.position.y = MathUtils.lerp(14, p.seat, easeOut(t));
        p.abutment.rotation.y = -(1 - easeOut(t)) * Math.PI * 2;
        p.shine.intensity = 0;
    },
    // 5. Corona: se asienta sobre el pilar.
    (p, t) => {
        seat(p);
        grains(p, 1);
        p.abutment.visible = true;
        p.abutment.position.y = p.seat;
        p.abutment.rotation.y = 0;
        p.crown.visible = true;
        const drop = easeOut(t);
        p.crown.position.y = MathUtils.lerp(16, 0, drop) + Math.sin(Math.PI * smooth(t, 0.82, 1)) * 0.35;
        p.shine.intensity = 0;
    },
    // 6. Controles: el diente nuevo, con un brillo que lo recorre.
    (p, t) => {
        STEPS[4](p, 1);
        p.shine.intensity = Math.sin(Math.PI * t) * 260;
        p.shine.position.set(MathUtils.lerp(-14, 14, t), 10, 9);
    },
];

function hide(p, names) {
    for (const name of names) {
        p[name].visible = false;
    }
}

function seat(p) {
    p.scan.visible = false;
    p.implant.visible = true;
    p.implant.position.y = p.seat;
    p.implant.rotation.y = 0;
}

const matrix = new THREE.Matrix4();

function grains(p, t) {
    p.grain.visible = t > 0;
    p.grain.material.opacity = smooth(t, 0, 0.25);
    p.halo.material.opacity = t >= 1 ? 0.14 : p.halo.material.opacity;

    for (let i = 0; i < p.paths.length; i++) {
        const path = p.paths[i];
        const local = MathUtils.clamp((t - path.delay) / (1 - path.delay), 0, 1);
        const radius = MathUtils.lerp(path.from, path.to, ease(local));
        matrix.makeTranslation(path.side * radius, path.y, 0.12);
        p.grain.setMatrixAt(i, matrix);
    }

    p.grain.instanceMatrix.needsUpdate = true;
}

const STEP_TIME = [2.4, 2.6, 2.8, 1.8, 1.8, 2.2];
const STEP_CHIP = { 3: 'De 2 a 6 meses', 6: 'Control cada año' };

/** Muestra un paso: deja los anteriores terminados y anima el que toca. */
function showStep(step, animate = true) {
    const p = implantView.parts;

    for (let i = 0; i < step - 1; i++) {
        STEPS[i](p, 1);
    }

    implantView.step = step;
    implantView.clock = animate && !reduceMotion ? { start: performance.now(), duration: STEP_TIME[step - 1] * 1000 } : null;
    STEPS[step - 1](p, implantView.clock ? 0 : 1);
    renderSteps();
    requestRender();
}

/* ---------- Dibujar ---------- */

const state = { mode: 'mouth', shown: false, selected: null, autoOpened: false, view: 'front', playing: false, needsRender: true, last: performance.now(), pulse: 0 };
const orbit = new Orbit(canvas, () => {
    hideHint();
    requestRender();
});
const raycaster = new THREE.Raycaster();
const pointer = new THREE.Vector2();
const cameraMemory = {};

function requestRender() {
    state.needsRender = true;
}

function activeScene() {
    return state.mode === 'mouth' ? mouth.scene : implantView.scene;
}

function frame(now) {
    const dt = Math.min((now - state.last) / 1000, 0.1);
    state.last = now;
    let moving = orbit.update(dt);

    // La boca se abre y se cierra despacio.
    const jawGoal = mouth.open ? JAW.open : JAW.closed;

    if (Math.abs(mouth.jaw.rotation.x - jawGoal) > 1e-4) {
        mouth.jaw.rotation.x += (jawGoal - mouth.jaw.rotation.x) * (reduceMotion ? 1 : 1 - Math.exp(-dt * 6));
        moving = true;
    }

    // La pieza tocada brilla un momento.
    if (state.selected && state.pulse < 1) {
        state.pulse = Math.min(1, state.pulse + dt / 1.6);
        state.selected.material.emissiveIntensity = 0.05 + 0.14 * Math.sin(state.pulse * Math.PI * 3) ** 2;
        moving = true;
    }

    if (state.mode === 'implant' && implantView.clock) {
        const t = Math.min(1, (now - implantView.clock.start) / implantView.clock.duration);
        STEPS[implantView.step - 1](implantView.parts, t);
        moving = true;

        if (t >= 1) {
            implantView.clock = null;

            if (state.playing) {
                if (implantView.step < STEPS.length) {
                    setTimeout(() => state.playing && showStep(implantView.step + 1), 700);
                } else {
                    stopPlaying();
                }
            }
        }
    }

    if (moving || state.needsRender) {
        activeScene().userData.head?.position.copy(camera.position);
        renderer.render(activeScene(), camera);
        state.needsRender = false;
    }

    requestAnimationFrame(frame);
}

function resize() {
    const { width, height } = stage.getBoundingClientRect();
    renderer.setSize(width, height, false);
    camera.aspect = width / Math.max(height, 1);
    camera.updateProjectionMatrix();
    requestRender();
}

/** A qué distancia poner la cámara para que entre algo de ese radio, en pantallas anchas o angostas. */
function fit(radius) {
    const vertical = MathUtils.degToRad(camera.fov);
    const horizontal = 2 * Math.atan(Math.tan(vertical / 2) * camera.aspect);

    return radius / Math.sin(Math.min(vertical, horizontal) / 2);
}

/** A qué distancia poner la cámara para que entre un rectángulo de ese ancho y alto (en mm, desde el centro). */
function fitBox(halfWidth, halfHeight) {
    const vertical = Math.tan(MathUtils.degToRad(camera.fov) / 2);

    return Math.max(halfHeight / vertical, halfWidth / (vertical * camera.aspect));
}

const childScale = allPrimary ? 0.78 : 1;
const VIEWS = {
    front: () => (mouth.open
        ? { theta: 0.32, phi: 1.38, radius: fitBox(44 * childScale, 42 * childScale), target: new THREE.Vector3(3 * childScale, -7, -20 * childScale) }
        : { theta: 0.32, phi: 1.46, radius: fitBox(42 * childScale, 36 * childScale), target: new THREE.Vector3(3 * childScale, -1.5, -20 * childScale) }),
    upper: () => ({ theta: 0, phi: Math.PI - 0.32, radius: fit(allPrimary ? 30 : 41), target: new THREE.Vector3(0, 8, allPrimary ? -17 : -25) }),
    lower: () => ({ theta: 0, phi: 0.32, radius: fit(allPrimary ? 30 : 41), target: new THREE.Vector3(0, -8, allPrimary ? -20 : -30) }),
};

function setView(view, instant = false) {
    state.view = view;
    mouth.upper.visible = view !== 'lower';
    mouth.jaw.visible = view !== 'upper';
    orbit.limits = { min: 25, max: fit(90) };
    orbit.set(VIEWS[view](), instant);

    for (const button of ui.views.querySelectorAll('[data-view]')) {
        button.setAttribute('aria-pressed', String(button.dataset.view === view));
    }

    requestRender();
}

/* ---------- Tocar una pieza ---------- */

function pick(event) {
    if (state.mode !== 'mouth') {
        return null;
    }

    const rect = canvas.getBoundingClientRect();
    pointer.set(((event.clientX - rect.left) / rect.width) * 2 - 1, -((event.clientY - rect.top) / rect.height) * 2 + 1);
    raycaster.setFromCamera(pointer, camera);
    const hit = raycaster.intersectObjects(toothMeshes.filter((mesh) => mesh.parent.visible && mesh.parent.parent?.visible !== false), false)[0];

    return hit?.object ?? null;
}

orbit.onTap = (event) => {
    const mesh = pick(event);

    if (mesh) {
        select(mesh.userData.tooth.n);
    } else if (state.selected) {
        select(null);
    }
};

let hoverQueued = false;
orbit.onHover = (event) => {
    if (hoverQueued || touch) {
        return;
    }

    hoverQueued = true;
    requestAnimationFrame(() => {
        hoverQueued = false;
        canvas.classList.toggle('is-over-tooth', Boolean(pick(event)));
    });
};

function select(n, moveCamera = true) {
    state.selected = n === null ? null : toothMeshes.find((mesh) => mesh.userData.tooth.n === n) ?? null;
    state.pulse = 0;

    // La pieza elegida queda a la luz y las demás, un poco más oscuras.
    for (const mesh of toothMeshes) {
        const base = (mesh.userData.base ??= { color: mesh.material.color.clone(), emissive: mesh.material.emissive.clone(), intensity: mesh.material.emissiveIntensity });
        mesh.material.color.copy(base.color).multiplyScalar(state.selected && mesh !== state.selected ? 0.55 : 1);
        mesh.material.emissive.copy(mesh === state.selected ? new THREE.Color('#ffffff') : base.emissive);
        mesh.material.emissiveIntensity = mesh === state.selected ? 0.05 : base.intensity;
    }

    // Para ver bien una pieza, la boca se abre sola; se vuelve a cerrar al dejar de mirarla.
    if (state.selected && !mouth.open) {
        setOpen(true);
        state.autoOpened = true;
    } else if (!state.selected && state.autoOpened) {
        setOpen(false);
    }

    if (state.selected) {
        const tooth = state.selected.userData.tooth;

        if (state.view !== 'front' && ((state.view === 'upper') !== tooth.upper)) {
            setView('front', true);
        }

        if (moveCamera) {
            // Dónde queda la pieza con la boca ya abierta, aunque todavía se esté abriendo.
            const now = mouth.jaw.rotation.x;
            mouth.jaw.rotation.x = mouth.open ? JAW.open : JAW.closed;
            mouth.scene.updateMatrixWorld(true);
            const center = new THREE.Box3().setFromObject(state.selected).getCenter(new THREE.Vector3());
            mouth.jaw.rotation.x = now;
            mouth.scene.updateMatrixWorld(true);
            const outward = tooth.buccal.clone();

            if (tooth.upper) {
                outward.applyQuaternion(mouth.upper.quaternion);
            }

            orbit.set({ theta: Math.atan2(outward.x, outward.z), phi: tooth.upper ? 2.0 : 1.08, radius: fit(17), target: center });
        }
    } else if (moveCamera) {
        setView(state.view);
    }

    renderMouthPanel();
    requestRender();
}

/** Abre o cierra la boca (se anima en cada cuadro) y deja el botón con lo que hará al tocarlo. */
function setOpen(open) {
    mouth.open = open;
    state.autoOpened = false;
    ui.views.querySelector('[data-open]').textContent = open ? 'Cerrar la boca' : 'Abrir la boca';
}

/* ---------- Lo que se lee al costado ---------- */

function el(tag, attributes = {}, ...children) {
    const node = document.createElement(tag);

    for (const [name, value] of Object.entries(attributes)) {
        if (name === 'class') {
            node.className = value;
        } else if (name.startsWith('on')) {
            node.addEventListener(name.slice(2), value);
        } else if (value !== null && value !== false) {
            node.setAttribute(name, value === true ? '' : value);
        }
    }

    node.append(...children.flat().filter((child) => child !== null && child !== false && child !== undefined));

    return node;
}

/** Cambia el contenido de un nodo por estos hijos, sin los que quedaron en false o null. */
function fill(node, ...children) {
    node.replaceChildren(...children.flat().filter((child) => child !== null && child !== false && child !== undefined));
}

const toothState = (tooth) => (tooth.findings.length ? 'bad' : tooth.missing ? 'gap' : tooth.treated.length ? 'good' : null);

function renderMouthPanel() {
    const tooth = state.selected?.userData.tooth;

    if (!tooth) {
        const listed = data.teeth.filter((t) => toothState(t));
        const bad = data.teeth.filter((t) => t.findings.length).length;
        const good = data.teeth.filter((t) => !t.findings.length && t.treated.length && !t.missing).length;
        const missing = data.teeth.filter((t) => t.missing).length;
        fill(side, 
            el('h2', {}, 'Toque una pieza'),
            el('p', { class: 'sub' }, 'Le decimos qué tiene y qué haremos.'),
            !data.hasOdontogram && el('p', { class: 'clean' }, 'Todavía no hay odontograma: es una boca de ejemplo.'),
            data.hasOdontogram && el('div', { class: 'counts' },
                el('span', { class: 'count is-bad' }, el('b', {}, String(bad)), bad === 1 ? 'pieza por tratar' : 'piezas por tratar'),
                good > 0 && el('span', { class: 'count is-good' }, el('b', {}, String(good)), good === 1 ? 'ya tratada' : 'ya tratadas'),
                missing > 0 && el('span', { class: 'count' }, el('b', {}, String(missing)), missing === 1 ? 'pieza que falta' : 'piezas que faltan'),
            ),
            listed.length > 0 && el('ul', { class: 'tooth-list' }, listed.map((t) => el('li', {}, el('button', { type: 'button', onclick: () => select(t.n) },
                el('span', { class: `tooth-num${toothState(t) === 'good' ? ' is-good' : toothState(t) === 'gap' ? ' is-gap' : ''}` }, String(t.n)),
                el('span', {}, t.place),
            )))),
            data.hasOdontogram && listed.length === 0 && el('p', { class: 'clean' }, 'Su odontograma no tiene nada anotado.'),
        );

        return;
    }

    const replaceable = tooth.missing && takesImplant(tooth.n) && data.implant;
    const ownImplant = data.implant && data.implant.tooth === tooth.n && data.implant.current !== null;
    fill(side, 
        el('p', { class: 'kicker' }, `Pieza ${tooth.n}`),
        el('h2', {}, tooth.place),
        el('p', { class: 'sub' }, tooth.name),
        tooth.findings.map((finding) => el('div', { class: 'finding' },
            el('p', { class: 'what' }, finding.what),
            el('dl', {},
                finding.risk && el('div', { class: 'is-risk' }, el('dt', {}, 'Si no se trata'), el('dd', {}, finding.risk)),
                el('div', { class: 'is-fix' }, el('dt', {}, 'Qué haremos'), el('dd', {}, finding.fix)),
            ),
        )),
        tooth.treated.length > 0 && el('div', { class: 'treated' }, tooth.treated.map((line) => el('p', {}, line))),
        !tooth.findings.length && !tooth.treated.length && el('p', { class: 'clean' }, 'Sin hallazgos en su odontograma.'),
        el('div', { class: 'side-actions' },
            ownImplant && el('button', { type: 'button', class: 'is-primary', onclick: () => setMode('implant', tooth.n) }, 'Ver su implante, paso a paso'),
            replaceable && !ownImplant && el('button', { type: 'button', class: 'is-primary', onclick: () => setMode('implant', tooth.n) }, 'Cómo se repone con un implante'),
            el('button', { type: 'button', onclick: () => select(null) }, 'Ver toda la boca'),
        ),
    );
}

function renderSteps() {
    if (state.mode !== 'implant') {
        return;
    }

    const implant = data.implant;
    const ownTooth = implantView.tooth.n === implant.tooth;
    const current = ownTooth ? implant.current : null;
    const done = ownTooth && implant.done;
    const step = implantView.step;
    const title = implant.steps[step - 1].title;

    ui.stepTitle.hidden = false;
    ui.stepTitle.replaceChildren(el('small', {}, `Paso ${step} de ${implant.steps.length}`), title);
    ui.timeChip.hidden = !STEP_CHIP[step];
    ui.timeChip.textContent = STEP_CHIP[step] ?? '';
    ui.stepControls.querySelector('[data-step="prev"]').disabled = step === 1;
    ui.stepControls.querySelector('[data-step="next"]').disabled = step === implant.steps.length;
    ui.stepControls.querySelector('[data-step="play"]').textContent = state.playing ? 'Detener' : 'Verlo de corrido';

    fill(side, 
        el('p', { class: 'kicker' }, `Pieza ${implantView.tooth.n}`),
        el('h2', {}, current === null ? 'Cómo se repone con un implante' : 'Su implante, paso a paso'),
        el('p', { class: 'sub' }, data.teeth.find((t) => t.n === implantView.tooth.n)?.place ?? ''),
        el('ol', { class: 'steps' }, implant.steps.map((item, index) => {
            const number = index + 1;
            const isDone = done || (current !== null && number < current);

            return el('li', { class: [isDone && 'is-done', number === step && 'is-shown'].filter(Boolean).join(' ') },
                el('button', { type: 'button', 'aria-current': number === step ? 'step' : null, onclick: () => { stopPlaying(); showStep(number); } },
                    el('span', { class: 'num', 'aria-hidden': 'true' }, isDone ? '✓' : String(number)),
                    el('span', { class: 'title' }, item.title, number === current && !done && implant.badge ? el('span', { class: 'badge' }, implant.badge) : null),
                    el('span', { class: 'text' }, item.text),
                ),
            );
        })),
        el('div', { class: 'side-actions' },
            el('button', { type: 'button', onclick: () => setMode('mouth') }, 'Ver toda la boca'),
        ),
    );
}

/* ---------- Las dos vistas ---------- */

function setMode(mode, tooth = null) {
    // Al arrancar todavía no se mostró nada: no hay vista que recordar.
    if (state.shown) {
        cameraMemory[state.mode] = { ...orbit.goal, target: orbit.goal.target.clone() };
    }

    stopPlaying();
    state.mode = mode;
    state.shown = true;

    for (const tab of ui.tabs) {
        tab.setAttribute('aria-selected', String(tab.dataset.mode === mode));
    }

    ui.views.hidden = mode !== 'mouth';
    ui.legend.hidden = mode !== 'mouth' || !data.hasOdontogram;
    ui.stepControls.hidden = mode !== 'implant';
    ui.stepTitle.hidden = mode !== 'implant';
    ui.timeChip.hidden = true;
    canvas.setAttribute('aria-label', mode === 'mouth' ? 'Su boca en 3D. Use las flechas para girarla y los botones + y - para acercar.' : 'El implante paso a paso, en 3D.');

    if (mode === 'implant') {
        const n = tooth ?? implantView.tooth?.n ?? data.implant.tooth;

        if (!implantView.group || implantView.tooth.n !== n) {
            buildImplantScene(n);
        }

        const flip = implantView.tooth.upper ? -1 : 1;
        orbit.limits = { min: 20, max: fit(60), theta: 1.2 };
        orbit.set({ theta: 0.34, phi: flip === 1 ? 1.4 : Math.PI - 1.46, radius: fit(Math.max(17, implantView.length / 2 + 1)), target: new THREE.Vector3(0, flip === 1 ? -5.5 : 4.5, 0) }, true);
        const own = n === data.implant.tooth && data.implant.current !== null;
        showStep(own && !data.implant.done ? data.implant.current : 1);
    } else {
        if (cameraMemory.mouth) {
            orbit.limits = { min: 25, max: fit(90) };
            orbit.set(cameraMemory.mouth, true);
        } else {
            setView('front', true);
        }

        renderMouthPanel();
    }

    requestRender();
}

function stopPlaying() {
    state.playing = false;
    ui.stepControls.querySelector('[data-step="play"]').textContent = 'Verlo de corrido';
}

function hideHint() {
    ui.hint.hidden = true;
}

/* ---------- Arranque ---------- */

for (const tab of ui.tabs) {
    tab.addEventListener('click', () => setMode(tab.dataset.mode));
    tab.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            const next = ui.tabs[(ui.tabs.indexOf(tab) + 1) % ui.tabs.length];
            next.focus();
            setMode(next.dataset.mode);
        }
    });
}

ui.views.addEventListener('click', (event) => {
    const button = event.target.closest('button');

    if (!button) {
        return;
    }

    if (button.hasAttribute('data-open')) {
        setOpen(!mouth.open);

        // De frente, la cámara baja un poco para que entre la boca abierta.
        if (state.view === 'front' && !state.selected) {
            orbit.set(VIEWS.front());
        }

        requestRender();

        return;
    }

    select(null, false);
    setView(button.dataset.view);
});

ui.stepControls.addEventListener('click', (event) => {
    const action = event.target.closest('button')?.dataset.step;

    if (action === 'prev') {
        stopPlaying();
        showStep(Math.max(1, implantView.step - 1));
    } else if (action === 'next') {
        stopPlaying();
        showStep(Math.min(STEPS.length, implantView.step + 1));
    } else if (action === 'play') {
        if (state.playing) {
            stopPlaying();
            renderSteps();
        } else {
            state.playing = true;
            showStep(1);
        }
    }
});

ui.hint.textContent = touch ? 'Arrastre con un dedo para girarla y use dos dedos para acercar.' : 'Arrastre para girarla y use la rueda del mouse para acercar.';
ui.hint.hidden = false;
new ResizeObserver(resize).observe(stage);
resize();
ui.views.hidden = false;
ui.legend.hidden = !data.hasOdontogram;
setMode(data.openImplant && data.implant ? 'implant' : 'mouth');
note.hidden = true;
requestAnimationFrame(frame);
