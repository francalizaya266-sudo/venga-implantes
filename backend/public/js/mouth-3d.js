/**
 * La boca del paciente en 3D, armada con su odontograma. Se usa en dos lugares:
 * - "Ver en 3D" (resources/views/filament/patients/mouth-3d.blade.php): para girarla delante del paciente, con lo que
 *   tiene cada pieza dicho en sus palabras y su implante paso a paso. Arranca sola al cargar esa página.
 * - El odontograma de la atención y de la historia (public/js/odontogram.js), en su vista "3D": ahí el doctor toca la
 *   pieza o la cara y marca lo que ve, y la boca cambia con cada marca (mount() con onTap y update()).
 * Las piezas, la encía y el implante se arman aquí mismo con medidas promedio (no hay modelos para descargar): rojo es
 * lo que hay que tratar, azul lo tratado y el contorno claro, la pieza que falta, como en el odontograma.
 *
 * Usa Three.js (public/js/vendor, licencia MIT). Se dibuja solo cuando algo cambia, para no gastar batería.
 */
import * as THREE from './vendor/three-r187.module.min.js';
import { GRID, TEETH } from './mouth-3d-teeth.js?v=1';

/** Lo que dibuja (las piezas, sus marcas y lo que se dice de cada una) y dónde: se llenan al montarla (mount). */
let data = { teeth: [], spans: [], implant: null, hasOdontogram: false };
let canvas;
let stage;
let note;
let side = null;
let ui = {};
/** En el odontograma, el toque va a quien la montó (la ficha de la pieza o el pincel); en "Ver en 3D", al costado. */
let onTapTooth = null;
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const touch = window.matchMedia('(pointer: coarse)').matches;
const { MathUtils } = THREE;
const smooth = (x, a, b) => MathUtils.smoothstep(x, a, b);
const ease = (t) => (t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2);
const easeOut = (t) => 1 - Math.pow(1 - t, 3);

const COLOR = {
    enamel: new THREE.Color('#f2ead9'),
    enamelNeck: new THREE.Color('#e2cfa6'),
    enamelTip: new THREE.Color('#f7f4ec'),
    // El borde de los incisivos deja pasar la luz: se ve gris azulado.
    translucent: new THREE.Color('#c4cbd0'),
    milk: new THREE.Color('#f7f5ee'),
    root: new THREE.Color('#dcc39a'),
    stain: new THREE.Color('#8a6a48'),
    bad: new THREE.Color('#df3b3b'),
    caries: new THREE.Color('#3d2418'),
    good: new THREE.Color('#2f6fe4'),
    resin: new THREE.Color('#6f9cf2'),
    amalgam: new THREE.Color('#7c8692'),
    ceramic: new THREE.Color('#f6f4ee'),
    metal: new THREE.Color('#b8b6b0'),
    acrylic: new THREE.Color('#efe6cf'),
    stump: new THREE.Color('#9a7048'),
    chalk: new THREE.Color('#fbfaf3'),
    dentin: new THREE.Color('#b98d5c'),
    crack: new THREE.Color('#4a1a1a'),
    gumMargin: new THREE.Color('#eaa29e'),
    gum: new THREE.Color('#e2928f'),
    mucosa: new THREE.Color('#c75b66'),
    gumBase: new THREE.Color('#a9404f'),
    palate: new THREE.Color('#e7a4a2'),
    rugae: new THREE.Color('#f0b8b3'),
    bone: new THREE.Color('#eadbbd'),
    ghost: new THREE.Color('#8fc7ff'),
    sky: new THREE.Color('#8fc7ff'),
};

/* ---------- Cada pieza: su anatomía viene armada en mouth-3d-teeth.js ---------- */

// Promedios en mm (Wheeler), los mismos con que se armó cada pieza: ancho (mesio-distal), grosor (vestíbulo-lingual),
// alto de la corona, largo de la raíz y forma.
const ADULT = {
    upper: { 1: [8.6, 7.1, 10.6, 13, 'incisor'], 2: [6.6, 6.1, 9.2, 13, 'incisor'], 3: [7.6, 8.1, 10.2, 17, 'canine'], 4: [7.1, 9.1, 8.6, 14, 'premolar'], 5: [6.9, 9.1, 8, 14, 'premolar'], 6: [10.4, 11.2, 7.6, 13, 'molar'], 7: [9.2, 11.1, 7.1, 12, 'molar'], 8: [8.6, 10.4, 6.6, 11, 'molar'] },
    lower: { 1: [5.2, 6, 9.1, 12.5, 'incisor'], 2: [5.7, 6.4, 9.6, 14, 'incisor'], 3: [7, 7.7, 11, 16, 'canine'], 4: [7, 7.7, 8.6, 14, 'premolar'], 5: [7.1, 8.1, 8.1, 14.5, 'premolar'], 6: [11.2, 10.4, 7.6, 14, 'molar'], 7: [10.6, 10, 7.1, 13, 'molar'], 8: [10.1, 9.6, 6.9, 11, 'molar'] },
};
const CHILD = {
    upper: { 1: [6.5, 5, 6, 10, 'incisor'], 2: [5.1, 4, 5.6, 11, 'incisor'], 3: [7, 7, 6.5, 13, 'canine'], 4: [7.3, 8.5, 5.1, 10, 'molar'], 5: [8.8, 10, 5.7, 11, 'molar'] },
    lower: { 1: [4.2, 4, 5, 9, 'incisor'], 2: [4.4, 4, 5.2, 10, 'incisor'], 3: [5, 5, 6, 11.5, 'canine'], 4: [7.7, 7, 6, 9.5, 'molar'], 5: [9.9, 8.7, 5.5, 10, 'molar'] },
};

function dims(n) {
    const quadrant = Math.floor(n / 10);
    const position = n % 10;
    const upper = [1, 2, 5, 6].includes(quadrant);
    const primary = quadrant >= 5;
    const [md, bl, hc, hr, kind] = (primary ? CHILD : ADULT)[upper ? 'upper' : 'lower'][position];
    const key = primary ? (upper ? 'u' : 'l') + 'ABCDE'[position - 1] : (upper ? 'U' : 'L') + position;

    return { n, md, bl, hc, hr, kind, upper, primary, position, right: [1, 4, 5, 8].includes(quadrant), quadrant, key };
}

/** Donde se pone un implante si la pieza falta: una de adulto que no sea la muela del juicio. */
const takesImplant = (n) => Math.floor(n / 10) <= 4 && n % 10 !== 8;

/** La distancia del centro de la pieza a su superficie en cada punto de la grilla, en mm. */
function radii(key) {
    const deltas = TEETH[key].d.split(',');
    const theta = GRID.theta;
    const units = new Int32Array(deltas.length);

    for (let i = 0; i < deltas.length; i++) {
        units[i] = Number(deltas[i]) + (i < theta ? (i === 0 ? 0 : units[i - 1]) : units[i - theta]);
    }

    return Float32Array.from(units, (value) => value / 100);
}

const geometryCache = new Map();

/**
 * La pieza con el cuello (la unión de esmalte y cemento por vestibular) en y = 0, la corona hacia +y, mesial hacia +x
 * y la cara de afuera hacia +z, como una pieza del lado derecho (las del izquierdo se reflejan al ponerlas en la boca).
 * La raíz llega 4,5 mm bajo el cuello, tapada por la encía; crownOnly la aplana en una base, como una corona suelta.
 * Guarda en userData qué tan hundido está cada punto (surcos y fosas), para pintarlos.
 */
function toothGeometry(tooth, { crownOnly = false, stump = false } = {}) {
    const cacheKey = `${tooth.key}|${crownOnly}|${stump}`;

    if (geometryCache.has(cacheKey)) {
        return geometryCache.get(cacheKey).clone();
    }

    const T = GRID.theta;
    const phis = GRID.phi;
    const P = phis.length;
    const r = radii(tooth.key);
    const [cx, cy, cz] = TEETH[tooth.key].c;
    const count = 2 + (P - 2) * T;
    const positions = new Float32Array(count * 3);
    const ring = (p, t) => 1 + (p - 1) * T + ((t + T) % T);
    positions.set([cx, cy + r[0], cz], 0);

    for (let p = 1; p < P - 1; p++) {
        const sin = Math.sin(phis[p]);
        const cos = Math.cos(phis[p]);

        for (let t = 0; t < T; t++) {
            const theta = (t / T) * Math.PI * 2;
            const rr = r[p * T + t];
            positions.set([cx + rr * sin * Math.cos(theta), cy + rr * cos, cz + rr * sin * Math.sin(theta)], ring(p, t) * 3);
        }
    }

    positions.set([cx, cy - r[(P - 1) * T], cz], (count - 1) * 3);

    // En un resto de raíz, qué tan lejos del centro de la superficie rota está cada punto (0 al centro, 1 al borde).
    const cap = new Float32Array(count).fill(-1);

    if (stump) {
        // Lo que queda de una pieza rota: la raíz y un borde irregular apenas sobre la encía, con la superficie plana.
        cap[0] = 0;

        for (let t = 0; t < T; t++) {
            const angle = (t / T) * Math.PI * 2;
            const cut = 1.1 + 0.55 * Math.sin(angle * 2 + 0.6) + 0.3 * Math.sin(angle * 5 + 1.3);
            let edge = 1;

            while (edge < P - 2 && positions[ring(edge, t) * 3 + 1] > cut) {
                edge++;
            }

            const rim = ring(edge, t) * 3;

            for (let p = 1; p <= edge; p++) {
                const k = p / edge;
                const i = ring(p, t) * 3;
                cap[ring(p, t)] = k;

                if (p === edge) {
                    break;
                }

                positions[i] = cx + (positions[rim] - cx) * k;
                positions[i + 1] = positions[rim + 1] - 0.35 * (1 - k) ** 2;
                positions[i + 2] = cz + (positions[rim + 2] - cz) * k;
            }
        }

        const top = positions.slice(3, 3 + T * 3).filter((_, i) => i % 3 === 1);
        positions.set([cx, Math.min(...top) - 0.1, cz], 0);
    }

    if (crownOnly) {
        for (let i = 0; i < count; i++) {
            const y = positions[i * 3 + 1];

            if (y < -0.2) {
                const k = Math.max(0, 1 - (-0.2 - y) / 4.5);
                positions[i * 3] = cx + (positions[i * 3] - cx) * k;
                positions[i * 3 + 2] = cz + (positions[i * 3 + 2] - cz) * k;
                positions[i * 3 + 1] = -0.2;
            }
        }
    }

    const index = [];

    for (let t = 0; t < T; t++) {
        index.push(0, ring(1, t + 1), ring(1, t));
    }

    for (let p = 1; p < P - 2; p++) {
        for (let t = 0; t < T; t++) {
            const a = ring(p, t);
            const b = ring(p, t + 1);
            const c = ring(p + 1, t);
            const d = ring(p + 1, t + 1);
            index.push(a, b, d, a, d, c);
        }
    }

    for (let t = 0; t < T; t++) {
        index.push(count - 1, ring(P - 2, t), ring(P - 2, t + 1));
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.BufferAttribute(positions, 3));
    geometry.setIndex(index);
    geometry.computeVertexNormals();

    // Qué tan hundido está cada punto respecto de sus vecinos, a lo largo de su normal: los surcos dan positivo.
    const normals = geometry.getAttribute('normal').array;
    const cavity = new Float32Array(count);

    for (let p = 1; p < P - 1; p++) {
        for (let t = 0; t < T; t++) {
            const i = ring(p, t);
            const neighbors = [ring(p, t - 1), ring(p, t + 1), p > 1 ? ring(p - 1, t) : 0, p < P - 2 ? ring(p + 1, t) : count - 1];
            let dot = 0;
            let spread = 0;

            for (const j of neighbors) {
                const dx = positions[j * 3] - positions[i * 3];
                const dy = positions[j * 3 + 1] - positions[i * 3 + 1];
                const dz = positions[j * 3 + 2] - positions[i * 3 + 2];
                dot += dx * normals[i * 3] + dy * normals[i * 3 + 1] + dz * normals[i * 3 + 2];
                spread += Math.sqrt(dx * dx + dy * dy + dz * dz);
            }

            cavity[i] = dot / Math.max(spread, 1e-6);
        }
    }

    geometry.userData = { key: tooth.key, cavity, cej: TEETH[tooth.key].j, cap };
    geometryCache.set(cacheKey, geometry);

    return geometry.clone();
}

/** Ruido suave y fijo por posición, para que una caries tenga borde irregular. */
function noise(x, y, z) {
    const s = Math.sin(x * 1.7 + y * 0.6) * Math.cos(z * 1.9 - x * 0.5) + Math.sin(y * 2.3 + z * 1.1) * 0.5;

    return 0.5 + 0.5 * Math.max(-1, Math.min(1, s / 1.5));
}

/**
 * Qué tanto cae un punto de la pieza en una de sus caras (de 0 a 1), en el marco de la pieza, con z medida desde su
 * eje. En las muelas, la oclusal es la mesa del medio, entre las cúspides; mesial y distal, la zona del contacto con su
 * reborde; vestibular y lingual, el tercio del cuello, donde suelen estar la caries y la restauración de esa cara. En
 * los dientes de adelante, la incisal es el borde.
 */
function surfaceMask(surface, tooth, x, y, z, ny, nz) {
    const across = x / (tooth.md / 2);
    const s = y / tooth.hc;
    const toward = surface === 'M' ? across : -across;
    const face = surface === 'V' ? nz : -nz;
    const cervical = smooth(s, 0.06, 0.14) * (1 - smooth(s, 0.38, 0.48)) * (1 - smooth(Math.abs(across), 0.42, 0.58));

    if (tooth.kind === 'molar' || tooth.kind === 'premolar') {
        if (surface === 'O') {
            const reach = Math.hypot(x / (tooth.md * 0.3), z / (tooth.bl * 0.21));

            return smooth(ny, 0.25, 0.5) * smooth(s, 0.6, 0.75) * (1 - smooth(reach, 0.8, 1));
        }

        if (surface === 'M' || surface === 'D') {
            return smooth(toward, 0.48, 0.64) * smooth(s, 0.36, 0.48) * (1 - smooth(Math.abs(z) / (tooth.bl / 2), 0.5, 0.7));
        }

        return smooth(face, 0.3, 0.55) * cervical;
    }

    if (surface === 'I' || surface === 'O') {
        return smooth(s, 0.84, 0.9);
    }

    if (surface === 'M' || surface === 'D') {
        return smooth(toward, 0.5, 0.68) * smooth(s, 0.3, 0.42) * (1 - smooth(s, 0.8, 0.9));
    }

    return smooth(face, 0.25, 0.45) * cervical;
}

/**
 * Lo marcado en una cara, como se ve: la caries oscura con su contorno rojo (por tratar), que en la oclusal sigue los
 * surcos; la amalgama gris metal; la resina y lo demás tratado en azul; el sellante solo en los surcos; la restauración
 * temporal color crema; el defecto del esmalte, manchas blanco tiza. El contorno va del color de su estado.
 */
function paintMark(color, look, state, w, surface, x, y, z, cavity) {
    const outline = state === 'bad' ? COLOR.bad : COLOR.good;
    const ragged = (k) => w * (0.6 + 0.8 * noise(x * k, y * k, z * k));

    if (look === 'caries' || look === 'defect') {
        const spot = ragged(look === 'defect' ? 2.2 : 1.5) * (surface === 'O' ? 0.8 + 0.4 * smooth(cavity, 0, 0.12) : 1);
        color.lerp(COLOR.bad, smooth(spot, 0.22, 0.42) * 0.92);
        color.lerp(look === 'defect' ? COLOR.chalk : COLOR.caries, smooth(spot, 0.62, 0.9) * 0.85);

        return;
    }

    if (look === 'sealant') {
        color.lerp(state === 'bad' ? COLOR.bad : COLOR.resin, w * smooth(cavity, 0, 0.12) * 0.85);

        return;
    }

    const fill = smooth(w, 0.45, 0.6);
    const material = look === 'amalgam' ? COLOR.amalgam : look === 'temporary' ? COLOR.acrylic : outline;
    color.lerp(outline, smooth(w, 0.2, 0.4) * (1 - fill) * 0.9);
    color.lerp(material, fill * (look === 'resin' ? 0.82 : 0.95));
}

/**
 * Pinta la pieza como se ve en la boca: el esmalte más amarillo en el cuello y más claro arriba, el borde de los
 * incisivos translúcido, los surcos de las muelas algo teñidos y la raíz color cemento. Encima, cada cara marcada en
 * el odontograma: la caries roja con su centro oscuro, la resina azul y la amalgama gris metal; y lo que tiene la
 * pieza entera (corona, implante, conducto, extracción, fractura).
 */
function paintTooth(geometry, tooth, { tint = null, tintAmount = 0, surfaces = {}, looks = {}, crown = null, fracture = null } = {}) {
    const position = geometry.getAttribute('position');
    const normal = geometry.getAttribute('normal');
    const { cavity, cej, cap } = geometry.userData;
    const count = position.count;
    const colors = new Float32Array(count * 3);
    const color = new THREE.Color();
    const posterior = tooth.kind === 'molar' || tooth.kind === 'premolar';
    const marked = Object.entries(surfaces);
    const hc = tooth.hc;
    const zc = TEETH[tooth.key].c[2];

    for (let i = 0; i < count; i++) {
        const x = position.getX(i);
        const y = position.getY(i);
        const z = position.getZ(i);
        const nx = normal.getX(i);
        const ny = normal.getY(i);
        const nz = normal.getZ(i);
        const s = y / hc;
        const angle = Math.atan2(z, x);
        const neck = cej * Math.cos(angle) ** 2;
        const enamel = smooth(y, neck - 0.15, neck + 0.25);

        color.lerpColors(COLOR.enamelNeck, COLOR.enamel, smooth(s, 0.04, 0.5));
        color.lerp(COLOR.enamelTip, smooth(s, 0.75, 1) * 0.6);

        if (tooth.primary) {
            color.lerp(COLOR.milk, 0.55);
        } else if (!posterior) {
            color.lerp(COLOR.translucent, smooth(s, 0.86, 1.01) * 0.42);
        }

        if (cap[i] >= 0) {
            // La superficie rota: dentina amarillo oscuro, más oscura al centro (el conducto), con el borde rojo de lo
            // que hay que tratar.
            color.copy(COLOR.dentin).lerp(COLOR.caries, (1 - smooth(cap[i], 0.08, 0.4)) * 0.7);
            color.lerp(COLOR.bad, smooth(cap[i], 0.72, 0.98) * 0.8);
            colors.set([color.r, color.g, color.b], i * 3);
            continue;
        }

        const groove = posterior ? smooth(cavity[i], 0.04, 0.22) * smooth(s, 0.55, 0.8) : 0;
        color.lerp(COLOR.stain, groove * 0.5);
        color.multiplyScalar(1 - 0.22 * smooth(cavity[i], 0.02, 0.25));
        color.lerp(COLOR.root, 1 - enamel);

        if (crown) {
            const base = crown === 'metal' ? COLOR.metal : crown === 'temporary' ? COLOR.acrylic : COLOR.ceramic;
            color.lerp(base, enamel * 0.8);
        }

        if (tint) {
            color.lerp(tint, tintAmount * (0.35 + 0.65 * enamel));
        }

        for (const [surface, state] of marked) {
            const w = enamel * surfaceMask(surface, tooth, x, y, z - zc, ny, nz);

            if (w > 0.002) {
                paintMark(color, looks[surface] ?? (state === 'bad' ? 'caries' : 'resin'), state, w, surface, x, y, z, cavity[i]);
            }
        }

        if (fracture && enamel > 0.5) {
            // La línea de la fractura cruza la corona en diagonal.
            const d = Math.abs(x * 0.55 + (y - hc * 0.6) * 0.8 + z * 0.2 + 0.4 * Math.sin(z * 2 + y));
            color.lerp(fracture === 'bad' ? COLOR.crack : COLOR.good, (1 - smooth(d, 0.12, 0.32)) * 0.9);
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
    roughness: gloss ? 0.14 : 0.26,
    clearcoat: gloss ? 1 : 0.55,
    clearcoatRoughness: gloss ? 0.08 : 0.2,
    specularIntensity: 0.6,
    sheen: 0.3,
    sheenColor: new THREE.Color('#fff1dc'),
    sheenRoughness: 0.55,
});
/** Una corona de metal: brilla como metal pero conserva el color pintado (por si está marcada). */
const metalMaterial = () => new THREE.MeshPhysicalMaterial({ vertexColors: true, metalness: 0.85, roughness: 0.25, clearcoat: 0.4, clearcoatRoughness: 0.2 });
const ghostMaterial = () => new THREE.MeshStandardMaterial({ color: COLOR.ghost, emissive: COLOR.ghost, emissiveIntensity: 0.35, roughness: 0.4, transparent: true, opacity: 0.16, depthWrite: false });
const gumMaterial = (opacity = 1) => new THREE.MeshPhysicalMaterial({
    vertexColors: true,
    roughness: 0.36,
    clearcoat: 0.55,
    clearcoatRoughness: 0.3,
    sheen: 0.6,
    sheenColor: new THREE.Color('#ffb8b8'),
    sheenRoughness: 0.45,
    transparent: opacity < 1,
    opacity,
    depthWrite: opacity >= 1,
});
const titanium = new THREE.MeshStandardMaterial({ color: '#b7c0ca', metalness: 1, roughness: 0.26 });
const goldTitanium = new THREE.MeshStandardMaterial({ color: '#d9b96c', metalness: 1, roughness: 0.3 });
const steel = new THREE.MeshStandardMaterial({ color: '#d9dee5', metalness: 1, roughness: 0.22 });
// Los brackets y el arco: acero satinado, que de frente no se ve negro como un espejo.
const bracketSteel = new THREE.MeshStandardMaterial({ color: '#e3e8ee', metalness: 0.72, roughness: 0.3 });
const archWire = new THREE.MeshStandardMaterial({ color: '#eef1f5', metalness: 0.8, roughness: 0.2 });
// Las ligas de cada bracket, del color de su estado como en el odontograma: azul si está bien, rojo si hay que tratarlo.
const ligatures = {
    good: new THREE.MeshPhysicalMaterial({ color: '#7fa6e8', roughness: 0.42, clearcoat: 0.6, clearcoatRoughness: 0.3 }),
    bad: new THREE.MeshPhysicalMaterial({ color: '#e24c4c', roughness: 0.42, clearcoat: 0.6, clearcoatRoughness: 0.3 }),
};
/** Los materiales que usan muchas piezas a la vez: no se sueltan al rearmar la boca. */
const SHARED = new Set([titanium, goldTitanium, steel, bracketSteel, archWire, ligatures.good, ligatures.bad]);

/* ---------- Escena, luz y cámara ---------- */

let renderer;
let environment;

/** El dibujante, sobre el lienzo de la página. Sin WebGL en el equipo, lo dice en el escenario y no sigue. */
function makeRenderer(fallback) {
    try {
        renderer = new THREE.WebGLRenderer({ canvas, antialias: true, alpha: true, powerPreference: 'high-performance' });
    } catch {
        if (note) {
            note.textContent = fallback;
            note.hidden = false;
        }

        throw new Error('Sin WebGL');
    }

    renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.05;
    renderer.setClearColor(0x000000, 0);
    environment = studio();
}

/** Un estudio de fotos de mentira para los reflejos: arriba una luz grande, a la izquierda otra y a la derecha una suave. */
function studio() {
    const room = new THREE.Scene();
    const sphere = new THREE.SphereGeometry(60, 32, 16);
    const colors = [];
    const position = sphere.getAttribute('position');
    const top = new THREE.Color('#f2f0ea');
    const bottom = new THREE.Color('#3b2f2a');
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

function lights(scene) {
    scene.environment = environment;
    scene.environmentIntensity = 0.9;
    const key = new THREE.DirectionalLight('#ffffff', 1.6);
    key.position.set(-35, 60, 70);
    const rim = new THREE.DirectionalLight('#ffe9d6', 0.9);
    rim.position.set(50, 25, -70);
    // Una luz que va con la cámara, para que se vea bien desde donde se mire (también desde abajo).
    const head = new THREE.DirectionalLight('#fff8ef', 0.7);
    scene.userData.head = head;
    scene.add(key, rim, head, new THREE.HemisphereLight('#ffffff', '#5a4038', 0.35));
}

const camera = new THREE.PerspectiveCamera(30, 1, 1, 2000);

/* ---------- Girar, acercar y mover con el dedo, el mouse o el teclado ---------- */

class Orbit {
    constructor(element, onInput, signal) {
        this.element = element;
        this.onInput = onInput;
        this.goal = { theta: 0, phi: 1.3, radius: 150, target: new THREE.Vector3() };
        this.now = { theta: 0, phi: 1.3, radius: 150, target: new THREE.Vector3() };
        this.limits = { min: 30, max: 500 };
        this.pointers = new Map();
        this.moved = 0;

        element.addEventListener('pointerdown', (event) => this.down(event), { signal });
        element.addEventListener('pointermove', (event) => this.move(event), { signal });
        element.addEventListener('pointerup', (event) => this.up(event), { signal });
        element.addEventListener('pointercancel', (event) => this.up(event, true), { signal });
        element.addEventListener('wheel', (event) => {
            event.preventDefault();
            this.zoom(Math.exp(event.deltaY * 0.0012));
        }, { passive: false, signal });
        element.addEventListener('keydown', (event) => this.key(event), { signal });
        element.addEventListener('contextmenu', (event) => event.preventDefault(), { signal });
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

/* ---------- La boca: dos arcos con sus piezas, su encía y el paladar ---------- */

// La forma del arco por el centro de las piezas (mitad izquierda del paciente; la derecha es su espejo), en mm.
const ARCH = {
    upper: [[0, 0], [8, -2.5], [15, -7.5], [20, -14], [23.5, -21], [25.5, -29], [27, -38], [28.5, -48], [29.5, -57], [30, -66]],
    lower: [[0, -2.6], [6, -4.5], [12, -8.5], [17, -14], [20.5, -21], [22.8, -29], [24.5, -38.5], [25.8, -48], [26.8, -57.2], [27.3, -66.2]],
};
const OCCLUSION = 0.5;
const CONTACT = 0.2;
/** Solo dientes de leche: el arco es más chico. Se vuelve a ver con cada odontograma (buildMouth). */
let allPrimary = false;

/*
 * Cómo se para cada pieza en la boca (posición 1 a 8): inclinación de la corona hacia afuera (+) o hacia adentro (-),
 * inclinación hacia mesial, y cuánto baja (+) o sube del plano en que se muerden. Así los incisivos de arriba tapan un
 * poco a los de abajo y las muelas siguen la curva de la mordida.
 */
const POSE = {
    upper: { 1: [0.3, 0.07, 1.9], 2: [0.27, 0.12, 1.2], 3: [0.12, 0.15, 1.6], 4: [0.04, 0.04, 0.6], 5: [0.04, 0.04, 0.45], 6: [0.06, 0.07, 0.2], 7: [0.08, 0.07, -0.25], 8: [0.1, 0.05, -0.8] },
    lower: { 1: [0.18, 0.03, 0], 2: [0.16, 0.03, 0], 3: [0.06, 0.08, 0.25], 4: [-0.08, 0.03, -0.35], 5: [-0.13, 0.03, -0.5], 6: [-0.2, 0.05, -0.3], 7: [-0.26, 0.05, 0.15], 8: [-0.3, 0.03, 0.6] },
};

function archCurve(which) {
    const scale = allPrimary ? [0.8, 0.72] : [1, 1];
    const half = ARCH[which].map(([x, z]) => new THREE.Vector3(x * scale[0], 0, z * scale[1]));
    const points = [...half.slice(1).reverse().map((p) => new THREE.Vector3(-p.x, 0, p.z)), ...half];

    return new THREE.CatmullRomCurve3(points, false, 'centripetal');
}

const SPAN_CODES = ['protesis_fija', 'protesis_removible', 'protesis_total', 'ortodoncia_fija', 'ortodoncia_removible'];
const ORTHODONTICS = ['ortodoncia_fija', 'ortodoncia_removible'];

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
let spanOf = new Map();

/** Cómo se ve una pieza según lo que tiene: corona, tinte, brillo, si falta, si está hundida o girada. */
function lookOf(tooth) {
    const marks = tooth.marks ?? {};
    const spans = spanOf.get(tooth.n) ?? [];
    const bad = Object.entries(marks).filter(([, state]) => state === 'bad').map(([code]) => code);
    const good = Object.entries(marks).filter(([, state]) => state === 'good').map(([code]) => code);
    // Los aparatos de ortodoncia se ven en la pieza (brackets o el arco del removible), sin teñirla.
    const spanBad = spans.some((span) => span.state === 'bad' && !ORTHODONTICS.includes(span.code));
    const spanGood = spans.some((span) => span.state === 'good' && !ORTHODONTICS.includes(span.code));
    const prosthesis = spans.some((span) => span.code.startsWith('protesis'));
    const fixed = spans.find((span) => span.code === 'ortodoncia_fija');
    const removable = spans.find((span) => span.code === 'ortodoncia_removible');
    const look = { tint: null, amount: 0, gloss: false, crown: null, fracture: marks.fractura ?? null, missing: tooth.missing, pontic: false, stump: false, sink: 0, lift: 0, turn: 0, scale: 1, brackets: fixed?.state ?? null, bow: removable?.state ?? null };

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
        look.crown = 'ceramic';
    }

    if (bad.includes('remanente_radicular')) {
        look.stump = true;
    }

    // La corona se ve como es: de porcelana, de metal o provisional; el implante lleva una de porcelana.
    if ('corona' in marks || 'corona_temporal' in marks || 'implante' in marks) {
        look.crown = tooth.crown ?? ('corona_temporal' in marks ? 'temporary' : 'ceramic');
        look.gloss = look.crown !== 'temporary';
    }

    if (bad.length > 0 || spanBad) {
        look.tint = COLOR.bad;
        look.amount = bad.includes('extraccion_indicada') ? 0.62 : bad.some((code) => ['corona', 'implante', 'remanente_radicular'].includes(code)) ? 0.45 : 0;
    } else if (good.some((code) => ['corona', 'implante', 'tratamiento_pulpar'].includes(code)) || spanGood) {
        look.tint = COLOR.good;
        look.amount = look.crown === 'metal' ? 0.12 : 0.2;
    }

    look.sink = ('erupcion' in marks ? 0.45 : 0) + ('intruida' in marks ? 0.2 : 0) + ('impactacion' in marks ? 0.75 : 0);
    look.lift = 'extruida' in marks ? 1.6 : 0;
    look.turn = 'giroversion' in marks ? 0.45 : 0;
    look.scale = 'macrodoncia' in marks ? 1.15 : ('microdoncia' in marks ? 0.8 : 1);

    return look;
}

/**
 * Un bracket como los de verdad, pegado a la cara de afuera de la pieza (+z): la base, las aletas de arriba y de abajo
 * con su ranura en el medio, por donde pasa el arco, y la liga que las abraza, del color de su estado. En userData.slot,
 * el punto de la ranura por donde pasa el arco.
 */
function bracketModel(width, state) {
    const bracket = new THREE.Group();
    const height = 2.7;
    const part = (w, h, d, x, y, z, material = bracketSteel) => {
        const mesh = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), material);
        mesh.position.set(x, y, z);
        bracket.add(mesh);

        return mesh;
    };

    part(width + 0.35, height + 0.35, 0.28, 0, 0, 0.14);
    part(width * 0.5, height * 0.86, 0.72, 0, 0, 0.6);
    // Las cuatro aletas, dos arriba y dos abajo de la ranura.
    for (const y of [1, -1]) {
        for (const x of [1, -1]) {
            part(width * 0.36, height * 0.3, 1.05, x * width * 0.29, y * height * 0.33, 0.75);
        }
    }

    const ring = new THREE.Mesh(new THREE.TorusGeometry(1, 0.2, 8, 24), ligatures[state === 'bad' ? 'bad' : 'good']);
    ring.scale.set(width * 0.5, height * 0.44, 1);
    ring.position.z = 1.08;
    bracket.add(ring);

    const slot = new THREE.Object3D();
    slot.position.z = 1.0;
    bracket.add(slot);
    bracket.userData.slot = slot;

    return bracket;
}

/**
 * Un arco armado hacia arriba (la corona hacia +y, el borde de las piezas en el plano en que se muerden): el de arriba
 * es el mismo, dado vuelta. Cada pieza va en su lugar del arco según su ancho, de la línea del medio hacia atrás, con
 * la inclinación que tiene en la boca.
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

    // Cada pieza conoce a sus vecinas: la encía sube entre dos piezas y queda baja junto a un espacio vacío.
    const ordered = [...placed].sort((a, b) => a.arc - b.arc);
    ordered.forEach((tooth, i) => {
        tooth.mesialTooth = (tooth.right ? ordered[i + 1] : ordered[i - 1]) ?? null;
        tooth.distalTooth = (tooth.right ? ordered[i - 1] : ordered[i + 1]) ?? null;
    });

    const brackets = [];
    const bow = [];

    for (const tooth of placed) {
        const point = curve.getPointAt(tooth.u);
        const tangent = curve.getTangentAt(tooth.u);
        const buccal = new THREE.Vector3().crossVectors(tangent, new THREE.Vector3(0, 1, 0)).normalize();
        const xAxis = new THREE.Vector3().crossVectors(new THREE.Vector3(0, 1, 0), buccal).normalize();
        const basis = new THREE.Matrix4().makeBasis(xAxis, new THREE.Vector3(0, 1, 0), buccal);
        const [torque, tip, reach] = tooth.primary ? [0.05, 0, 0] : POSE[which][tooth.position];
        // En el marco de la pieza, mesial es +x a la derecha del paciente y -x a la izquierda.
        const mesial = tooth.right ? 1 : -1;
        const pose = new THREE.Quaternion().setFromRotationMatrix(basis)
            .multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(1, 0, 0), torque))
            .multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 0, 1), -mesial * tip));
        const quaternion = pose.clone().multiply(new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), tooth.look.turn));
        // El arco pasa por los puntos de contacto: una pieza inclinada hacia afuera tiene el cuello más adentro.
        const lean = tooth.hc * 0.62 * Math.sin(torque);
        tooth.cej = -(OCCLUSION + tooth.hc * Math.cos(torque)) + reach;
        const origin = new THREE.Vector3(point.x - buccal.x * lean, tooth.cej, point.z - buccal.z * lean);
        const size = tooth.look.scale;
        // Dónde está la pieza sin lo que la mueve de su lugar (hundida, salida, girada): de ahí sale su encía.
        tooth.frame = new THREE.Matrix4().compose(origin, pose, new THREE.Vector3(mesial * size, size, size));
        const cej = tooth.cej - tooth.look.sink * tooth.hc + tooth.look.lift;
        tooth.buccal = buccal;
        tooth.reach = reach;

        let mesh;

        if (tooth.look.healing) {
            // La tapita de cicatrización: lo único que se ve del implante mientras el hueso lo abraza.
            mesh = new THREE.Mesh(new THREE.CylinderGeometry(2.3, 2.5, 2.6, 32), titanium.clone());
            mesh.position.set(origin.x, tooth.cej + 0.7, origin.z);
            mesh.userData.tooth = tooth;
            group.add(mesh);
            toothMeshes.push(mesh);
            continue;
        }

        if (tooth.look.missing) {
            mesh = new THREE.Mesh(toothGeometry(tooth, { crownOnly: true }), ghostMaterial());
            mesh.renderOrder = 4;
        } else {
            const geometry = paintTooth(toothGeometry(tooth, { crownOnly: tooth.look.pontic, stump: tooth.look.stump }), tooth, {
                tint: tooth.look.stump ? null : tooth.look.tint,
                tintAmount: tooth.look.stump ? 0 : tooth.look.amount,
                surfaces: tooth.surfaces,
                looks: tooth.looks ?? {},
                crown: tooth.look.crown,
                fracture: tooth.look.fracture,
            });
            mesh = new THREE.Mesh(geometry, tooth.look.crown === 'metal' ? metalMaterial() : enamelMaterial(tooth.look.gloss));
        }

        mesh.position.set(origin.x, cej, origin.z);
        mesh.quaternion.copy(quaternion);
        mesh.scale.set(mesial * size, size, size);
        mesh.userData.tooth = tooth;
        group.add(mesh);
        toothMeshes.push(mesh);

        if (tooth.look.brackets && !tooth.look.missing) {
            brackets.push(addBracket(mesh, tooth));
        }

        // El removible: su arco de alambre por delante de las piezas, a la altura del cuello.
        if (tooth.look.bow && !tooth.look.missing) {
            bow.push({ anchor: addBowAnchor(mesh, tooth), state: tooth.look.bow });
        }
    }

    const gum = buildGum(placed, which);
    group.add(gum);

    if (which === 'upper' && placed.length) {
        group.add(buildPalate(gum.userData.rim));
    }

    // El arco pasa por la ranura de cada bracket, de una punta del tramo a la otra; el del removible, rojo si está mal.
    if (brackets.length > 1) {
        wireThrough(group, brackets, 0.28, archWire);
    }

    if (bow.length > 1) {
        wireThrough(group, bow.map(({ anchor }) => anchor), 0.36, bow.some(({ state }) => state === 'bad') ? ligatures.bad : archWire);
    }

    group.userData.placed = placed;

    return group;
}

/** El bracket de una pieza, pegado a la mitad de su cara de afuera. Devuelve su ranura: por ahí pasa el arco. */
function addBracket(mesh, tooth) {
    const bracket = bracketModel(Math.min(3.2, tooth.md * 0.42), tooth.look.brackets);
    bracket.position.set(0, tooth.hc * 0.5, toothShape(tooth.key).side(0, tooth.hc * 0.5, 1) ?? tooth.bl / 2);
    mesh.add(bracket);

    return bracket.userData.slot;
}

/** Por dónde pasa el arco del removible frente a una pieza: un poco por delante de su cara, a la altura del cuello. */
function addBowAnchor(mesh, tooth) {
    const anchor = new THREE.Object3D();
    anchor.position.set(0, tooth.hc * 0.32, (toothShape(tooth.key).side(0, tooth.hc * 0.32, 1) ?? tooth.bl / 2) + 0.45);
    mesh.add(anchor);

    return anchor;
}

/** Un alambre que pasa por cada punto dado (en el orden de la arcada), dentro del grupo de la arcada. */
function wireThrough(group, anchors, radius, material) {
    group.updateMatrixWorld(true);
    const points = anchors.map((anchor) => group.worldToLocal(anchor.getWorldPosition(new THREE.Vector3())));
    group.add(new THREE.Mesh(new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), points.length * 10, radius, 8), material));
}

/** Cuánto abulta la encía sobre la raíz de cada pieza (la del canino se nota más). */
const EMINENCE = { incisor: 0.4, canine: 0.9, premolar: 0.45, molar: 0.3 };
/** Hasta dónde sube la papila entre dos piezas, en mm sobre el cuello de la pieza por vestibular. */
const PAPILLA = { incisor: 4.4, canine: 3.9, premolar: 3.3, molar: 2.7 };
const shapeCache = new Map();

/**
 * La forma de una pieza, para que la encía la abrace: dónde está su superficie por vestibular (+1) o por lingual
 * (-1) a lo largo de una línea de afuera hacia adentro, en el marco de la pieza. Null si la línea no la toca.
 */
function toothShape(key) {
    if (shapeCache.has(key)) {
        return shapeCache.get(key);
    }

    const r = radii(key);
    const [cx, cy, cz] = TEETH[key].c;
    const T = GRID.theta;
    const phis = GRID.phi;
    const radiusAt = (theta, phi) => {
        const ft = (theta / (Math.PI * 2)) * T;
        const t0 = Math.floor(ft) % T;
        const t1 = (t0 + 1) % T;
        const wt = ft - Math.floor(ft);
        let lo = 0;
        let hi = phis.length - 1;

        while (hi - lo > 1) {
            const mid = (lo + hi) >> 1;

            if (phis[mid] <= phi) {
                lo = mid;
            } else {
                hi = mid;
            }
        }

        const wp = (phi - phis[lo]) / (phis[hi] - phis[lo]);

        return MathUtils.lerp(MathUtils.lerp(r[lo * T + t0], r[lo * T + t1], wt), MathUtils.lerp(r[hi * T + t0], r[hi * T + t1], wt), wp);
    };
    const inside = (x, y, z) => {
        const dx = x - cx;
        const dy = y - cy;
        const dz = z - cz;
        const d = Math.hypot(dx, dy, dz);

        if (d < 1e-6) {
            return true;
        }

        const theta = Math.atan2(dz, dx);

        return d < radiusAt(theta < 0 ? theta + Math.PI * 2 : theta, Math.acos(MathUtils.clamp(dy / d, -1, 1)));
    };
    const side = (x, y, sign) => {
        const start = [cz, cz + 1, cz - 1, cz + 2, cz - 2].find((z) => inside(x, y, z));

        if (start === undefined) {
            return null;
        }

        let lo = 0;
        let hi = 14;

        for (let k = 0; k < 22; k++) {
            const mid = (lo + hi) / 2;

            if (inside(x, y, start + sign * mid)) {
                lo = mid;
            } else {
                hi = mid;
            }
        }

        return start + sign * lo;
    };
    const shape = { side };
    shapeCache.set(key, shape);

    return shape;
}

/*
 * El corte de la encía, punto por punto y en orden: el borde pegado a la pieza por vestibular, por dentro de la pieza
 * hasta el borde por lingual, por lingual hasta el piso, la base y por vestibular de vuelta hasta el borde, pasando por
 * el fondo del surco del labio. Cada punto trae su tono: 0 el borde, 1 la encía pegada al hueso, 2 la mucosa y 3 el
 * fondo.
 */
const GUM_TONES = [0, 0, 0, 0, 0.15, 0.6, 1, 1.7, 2.05, 2.3, 2.7, 3, 3, 2.8, 2.6, 2.3, 2.05, 1.9, 1.35, 1, 0.6, 0.15];
const GUM_RIM = 7;
const GUM_STEPS = 3;

/**
 * El corte de la encía en una pieza, a x mm de su centro y en el marco de la pieza (el cuello por vestibular en y = 0,
 * la corona hacia +y, la cara de afuera hacia +z). El borde baja al medio de la pieza y sube entre pieza y pieza hasta
 * cerca del contacto (la papila); junto a un espacio vacío queda bajo. Con ridge, donde falta la pieza, queda el
 * reborde redondeado de la encía que cerró.
 */
function gumSection(tooth, x, ridge, which) {
    const shape = toothShape(tooth.key);
    const half = tooth.md / 2;
    const u = MathUtils.clamp(x / half, -1, 1);
    const au = Math.abs(u);
    const small = tooth.primary ? 0.7 : 1;
    const neighbor = u >= 0 ? tooth.mesialTooth : tooth.distalTooth;
    const open = !neighbor || neighbor.look.missing || neighbor.look.healing;
    const j = TEETH[tooth.key].j;
    const zenith = 0.9 * small;
    const papilla = open ? j + 0.2 : Math.max(PAPILLA[tooth.kind] * small, j + 0.9) * (neighbor.look.pontic ? 0.75 : 1);
    const xr = u * half * 0.55;
    // La raíz por afuera y por adentro; más abajo de lo que se guardó de ella sigue casi derecha.
    const shrink = ridge ? 0.85 : 1;
    const middle = (y) => ((shape.side(0, y, 1) ?? 3) + (shape.side(0, y, -1) ?? -3)) / 2;
    const base = middle(-3);
    const root = (y, sign) => {
        const level = Math.max(y, -3);
        const z = shape.side(xr, level, sign) ?? shape.side(0, level, sign) ?? sign * 3;

        return base + (z - sign * 0.08 * (level - y) - base) * shrink;
    };
    const bump = EMINENCE[tooth.kind] * (1 - u * u) ** 2 * small * (which === 'upper' ? 1 : 0.75);
    let top;
    let tail;

    if (ridge) {
        const crest = tooth.look.healing ? -0.3 : tooth.look.pontic ? -0.25 : -0.8;
        const center = middle(-0.5);
        const outer = (root(-1.5, 1) - center) * 0.85;
        const inner = (center - root(-1.5, -1)) * 0.9;
        top = [
            [crest - 0.3, center + 0.6 * outer],
            [crest + 0.06, center + 0.22 * outer],
            [crest + 0.06, center - 0.22 * inner],
            [crest - 0.3, center - 0.6 * inner],
            [crest - 0.8, center - 0.9 * inner],
            [crest - 1.7, root(crest - 1.7, -1) - 0.7],
        ];
        tail = [[crest - 1.7, root(crest - 1.7, 1) + 0.75], [crest - 0.8, center + 0.9 * outer]];
    } else {
        const margin = zenith + (papilla - zenith) * au ** 2.2;
        const center = middle(margin);
        const thick = (shape.side(0, margin, 1) ?? 3) - (shape.side(0, margin, -1) ?? -3);
        const body = smooth(au, 0.75, 1) * 0.3 * thick;
        const outer = Math.max(shape.side(x, margin, 1) ?? center, center + body);
        const inner = Math.min(shape.side(x, margin - 0.15, -1) ?? center, center - body);
        // Entre dos piezas la papila queda al ras de ellas; al medio, el borde se redondea por fuera.
        const flush = 1 - 0.6 * smooth(au, 0.6, 1);
        top = [
            [margin, outer - 0.04],
            [margin - 0.9, center + 0.15 * thick],
            [margin - 0.9, center - 0.15 * thick],
            [margin - 0.15, inner + 0.04],
            [margin - 0.55, inner - 0.4 * flush],
            [margin - 1.45, root(margin - 1.45, -1) - 0.8 * flush],
        ];
        tail = [[margin - 1.3, root(margin - 1.3, 1) + 0.8 * flush], [margin - 0.4, outer + 0.42 * flush]];
    }

    // Más abajo, los mismos niveles en toda la encía (siempre por debajo del borde, aunque falte la pieza).
    const innerLow = Math.min(top[5][0] - 0.6, -1);
    const innerRim = Math.min(-3.4, innerLow - 1.2);
    const outerLow = Math.min(tail[0][0] - 0.7, -0.8);
    const outerRim = Math.min(-3, outerLow - 1.2);
    const points = [
        ...top,
        [innerLow, root(innerLow, -1) - 1.0],
        [innerRim, root(innerRim, -1) - 1.15],
        [-6.2, root(-6.2, -1) - 1.3],
        [-8.6, root(-8.6, -1) - 1.5],
        [-10.4, root(-10.4, -1) - 1.9],
        [-11.4, base - 1.4],
        [-11.6, base + 1.0],
        [-11.0, root(-11, 1) + 2.6],
        [-10.2, root(-10.2, 1) + 2.4],
        [-9.2, root(-9.2, 1) + 1.7 + 0.2 * bump],
        [-7.3, root(-7.3, 1) + 1.35 + 0.65 * bump],
        [-5.2, root(-5.2, 1) + 1.25 + bump],
        [outerRim, root(outerRim, 1) + 1.15 + 0.85 * bump],
        [outerLow, root(outerLow, 1) + 1.0 + 0.3 * bump],
        ...tail,
    ];

    return points.map(([y, z]) => new THREE.Vector3(x, y, z));
}

/** El corte de la encía ya puesto en la boca: los puntos del borde a la base, suavizados, en el marco del arco. */
function gumRing(tooth, x, ridge, which) {
    const curve = new THREE.CatmullRomCurve3(gumSection(tooth, x, ridge, which), true, 'centripetal');
    const count = GUM_TONES.length * GUM_STEPS;
    const ring = [];

    for (let k = 0; k < count; k++) {
        ring.push(curve.getPoint(k / count).applyMatrix4(tooth.frame));
    }

    return ring;
}

/**
 * La encía: un corte por cada tercio de milímetro a lo largo del arco. Cada corte sale de la pieza que está ahí y se
 * funde con el de la vecina al llegar al contacto, para que no queden escalones. Detrás de la última muela se cierra
 * redondeada. Devuelve también el borde de adentro, de donde sale el paladar.
 */
function buildGum(placed, which) {
    const ordered = [...placed].sort((a, b) => a.arc - b.arc);
    const OVER = 6;
    const start = Math.min(ordered[0].from, ordered[0].to) - OVER;
    const end = Math.max(ordered.at(-1).from, ordered.at(-1).to) + OVER;
    const samples = Math.max(80, Math.round((end - start) * 3));
    const size = GUM_TONES.length * GUM_STEPS;
    const positions = [];
    const colors = [];
    const rim = [];
    const color = new THREE.Color();
    const local = (tooth, d) => (d - tooth.arc) * (tooth.right ? 1 : -1);

    const rings = [];
    const beyonds = [];

    for (let i = 0; i <= samples; i++) {
        const d = start + ((end - start) * i) / samples;
        const here = toothAt(ordered, d);
        const tooth = here.tooth;
        const across = here.u;
        const ridge = tooth.look.missing || tooth.look.healing || tooth.look.pontic;
        const towardMesial = across * (tooth.right ? 1 : -1) >= 0;
        const neighbor = towardMesial ? tooth.mesialTooth : tooth.distalTooth;
        const beyond = Math.max(0, here.gap - CONTACT);
        let weight = 0.5 * smooth(Math.abs(across), 0.55, 1);
        const own = gumRing(tooth, local(tooth, d), ridge, which);
        let other;

        if (neighbor && beyond === 0) {
            other = gumRing(neighbor, local(neighbor, d), neighbor.look.missing || neighbor.look.healing || neighbor.look.pontic, which);
        } else {
            // El final del arco: la encía sigue un poco detrás de la última pieza y se cierra.
            other = gumRing(tooth, local(tooth, d), true, which);

            if (beyond > 0) {
                weight = 0.5 + 0.5 * smooth(beyond, 0, 2.5);
            }
        }

        rings.push(own.map((p, k) => p.lerp(other[k], weight)));
        beyonds.push(beyond);
    }

    // Qué tan lejos del borde está cada punto del corte: 0 el borde, 1 la encía pegada al hueso, 2 la mucosa, 3 el fondo.
    const depths = Array.from({ length: size }, (_, k) => {
        const segment = Math.floor(k / GUM_STEPS);

        return MathUtils.lerp(GUM_TONES[segment], GUM_TONES[(segment + 1) % GUM_TONES.length], (k % GUM_STEPS) / GUM_STEPS);
    });
    // Por el paladar la encía no cambia a mucosa: sigue firme y clara hasta unirse con él.
    const tones = depths.map((depth, k) => (which === 'upper' && k >= 4 * GUM_STEPS && k <= 11 * GUM_STEPS ? Math.min(depth, 1) : depth));

    // El borde queda como está, con su festón y sus papilas; más abajo la encía se alisa a lo largo del arco, cada vez
    // más, para que no se noten los cortes de pieza en pieza.
    const step = (end - start) / samples;
    const smoothed = rings.map((ring) => ring.map((p) => p.clone()));

    for (let k = 0; k < size; k++) {
        const sigma = depths[k] < 0.3 ? 0 : MathUtils.lerp(0.4, 4.5, smooth(depths[k], 0.3, 3)) / step;

        if (sigma < 0.5) {
            continue;
        }

        const reach = Math.ceil(sigma * 2.5);

        for (let r = 0; r <= samples; r++) {
            const sum = new THREE.Vector3();
            let total = 0;

            for (let i = Math.max(0, r - reach); i <= Math.min(samples, r + reach); i++) {
                const w = Math.exp(-((i - r) ** 2) / (2 * sigma * sigma));
                sum.addScaledVector(rings[i][k], w);
                total += w;
            }

            smoothed[r][k].copy(sum.divideScalar(total));
        }
    }

    for (let i = 0; i <= samples; i++) {
        const ring = smoothed[i];
        const beyond = beyonds[i];

        if (beyond > 0) {
            const center = ring.reduce((sum, p) => sum.add(p), new THREE.Vector3()).divideScalar(ring.length);
            const squeeze = Math.sqrt(Math.max(0.0004, 1 - (beyond / OVER) ** 2));
            ring.forEach((p) => p.sub(center).multiplyScalar(squeeze).add(center));
        }

        rim.push({ d: start + ((end - start) * i) / samples, point: ring[GUM_RIM * GUM_STEPS].clone() });

        for (let k = 0; k < size; k++) {
            const p = ring[k];
            const tone = tones[k];
            positions.push(p.x, p.y, p.z);
            color.lerpColors(COLOR.gumMargin, COLOR.gum, smooth(tone, 0.1, 0.8));
            color.lerp(COLOR.mucosa, smooth(tone, 1.45, 1.8) * 0.85);
            color.lerp(COLOR.gumBase, smooth(tone, 2.4, 3) * 0.8);
            // El surco donde la encía toca la pieza queda en sombra.
            color.multiplyScalar(1 - 0.12 * (1 - smooth(tone, 0, 0.12)));
            // Un punteado apenas visible, como la encía sana.
            const stipple = 1 + 0.04 * (noise(p.x * 4.1, p.y * 4.1, p.z * 4.1) - 0.5) * (1 - smooth(tone, 1.2, 1.6));
            colors.push(color.r * stipple, color.g * stipple, color.b * stipple);
        }
    }

    const indices = [];

    for (let r = 0; r < samples; r++) {
        for (let k = 0; k < size; k++) {
            const next = (k + 1) % size;
            const a = r * size + k;
            const b = r * size + next;
            const c = (r + 1) * size + k;
            const e = (r + 1) * size + next;
            indices.push(a, e, b, a, c, e);
        }
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();
    const mesh = new THREE.Mesh(geometry, gumMaterial());
    mesh.userData.rim = rim;

    return mesh;
}

/** La pieza en ese punto del arco, o la más cercana, con dónde cae en su ancho (u: -1 a 1 de un lado al otro). */
function toothAt(ordered, d) {
    let best = null;
    let bestGap = Infinity;

    for (const tooth of ordered) {
        const lo = Math.min(tooth.from, tooth.to);
        const hi = Math.max(tooth.from, tooth.to);
        const gap = d < lo ? lo - d : d > hi ? d - hi : 0;

        if (gap < bestGap) {
            bestGap = gap;
            best = tooth;
        }
    }

    return { tooth: best, u: (d - (best.from + best.to) / 2) / (Math.abs(best.to - best.from) / 2), gap: bestGap };
}

/**
 * El paladar: una bóveda que sale de la encía por dentro, de un lado al otro, más honda atrás, con las arrugas de
 * adelante (rugas), la papila detrás de los incisivos y, al fondo, el comienzo del paladar blando.
 */
function buildPalate(edge) {
    // El borde, alisado un poco más: el paladar no sigue el vaivén de pieza en pieza.
    const rim = edge.map(({ d }, i) => {
        const sum = new THREE.Vector3();
        let total = 0;

        for (let k = Math.max(0, i - 30); k <= Math.min(edge.length - 1, i + 30); k++) {
            const w = Math.exp(-((edge[k].d - d) ** 2) / (2 * 3 * 3));
            sum.addScaledVector(edge[k].point, w);
            total += w;
        }

        return { d, point: sum.divideScalar(total) };
    });
    const along = (d) => {
        // El borde de adentro de la encía a esa distancia del medio del arco (negativa: lado derecho).
        let i = 1;

        while (i < rim.length - 1 && rim[i].d < d) {
            i++;
        }

        const a = rim[i - 1];
        const b = rim[i];

        return new THREE.Vector3().lerpVectors(a.point, b.point, MathUtils.clamp((d - a.d) / (b.d - a.d), 0, 1));
    };
    const back = Math.min(-rim[0].d, rim.at(-1).d) - 5;
    const front = 1.2;
    const rows = 70;
    const cols = 40;
    const positions = [];
    const colors = [];
    const color = new THREE.Color();

    for (let i = 0; i <= rows; i++) {
        const s = i / rows;
        const d = front + (back - front) * s;
        const left = along(d);
        const right = along(-d);
        // Tan honda como cabe dentro de la encía del modelo, para que por arriba quede cerrado.
        const vault = 1.0 + 6.4 * smooth(s, 0, 0.45);

        for (let j = 0; j <= cols; j++) {
            const r = (j / cols) * 2 - 1;
            const p = new THREE.Vector3().lerpVectors(right, left, (r + 1) / 2);
            const across = 1 - r * r;
            let y = p.y - vault * across ** 0.85;
            // Las rugas: tres o cuatro arrugas por lado que salen de la línea del medio hacia afuera y un poco hacia atrás,
            // onduladas, solo en la parte de adelante.
            let rugae = 0;

            for (let k = 0; k < 4; k++) {
                const a = Math.abs(r);
                const line = 0.07 + k * 0.075 + 0.07 * a + 0.012 * Math.sin(a * 11 + k * 1.7 + (r > 0 ? 0.8 : 0));
                const reach = 0.42 + 0.09 * k - 0.04 * (r > 0 ? k % 2 : (k + 1) % 2);
                rugae += 0.55 * Math.exp(-(((s - line) / 0.016) ** 2)) * smooth(a, 0.04, 0.1) * (1 - smooth(a, reach - 0.12, reach));
            }

            y += rugae;
            // La papila incisiva, detrás de los incisivos centrales, y el rafe al medio.
            y += 0.8 * Math.exp(-((s - 0.03) ** 2) / 0.0015 - (r * r) / 0.015);
            y += 0.18 * Math.exp(-(r * r) / 0.002) * smooth(s, 0.1, 0.3);
            positions.push(p.x, y, p.z);
            color.copy(COLOR.palate).lerp(COLOR.rugae, Math.min(1, rugae * 1.6));
            color.lerp(COLOR.mucosa, smooth(s, 0.82, 1) * 0.55);
            colors.push(color.r, color.g, color.b);
        }
    }

    const indices = [];

    for (let i = 0; i < rows; i++) {
        for (let j = 0; j < cols; j++) {
            const a = i * (cols + 1) + j;
            const b = a + 1;
            const c = a + cols + 1;
            const e = c + 1;
            indices.push(a, b, e, a, e, c);
        }
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('color', new THREE.Float32BufferAttribute(colors, 3));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();
    const material = gumMaterial();
    // Visto desde arriba, el paladar cierra el modelo como la base de un modelo de yeso.
    material.side = THREE.DoubleSide;

    return new THREE.Mesh(geometry, material);
}

const mouth = { scene: new THREE.Scene(), upper: null, lower: null, jaw: new THREE.Group(), open: false };
const HINGE = new THREE.Vector3(0, 10, -62);
const JAW = { closed: 0.07, open: 0.36 };

/** Al rearmar un arco se sueltan sus formas y sus materiales propios (no los de metal, que se comparten). */
function dispose(object) {
    object.traverse((child) => {
        child.geometry?.dispose();

        for (const material of [child.material].flat().filter(Boolean)) {
            if (!SHARED.has(material)) {
                material.dispose();
            }
        }
    });
}

/**
 * Arma (o vuelve a armar, con el odontograma nuevo) los dos arcos con sus piezas. El de arriba es el de abajo dado
 * vuelta; el de abajo cuelga de la bisagra de la mandíbula, para abrir la boca.
 */
function buildMouth() {
    allPrimary = data.teeth.length > 0 && data.teeth.every((tooth) => tooth.primary);
    childScale = allPrimary ? 0.78 : 1;
    spanOf = spansByTooth();

    for (const arch of [mouth.upper, mouth.lower]) {
        if (arch) {
            arch.removeFromParent();
            dispose(arch);
        }
    }

    toothMeshes.length = 0;
    mouth.upper = buildArch('upper');
    mouth.upper.scale.y = -1;
    mouth.lower = buildArch('lower');
    mouth.lower.position.copy(HINGE).negate();
    mouth.jaw.add(mouth.lower);
    mouth.scene.add(mouth.upper);
}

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
        // Las piezas del lado izquierdo son el espejo de las del derecho.
        mesh.scale.x = neighbor.right ? 1 : -1;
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
    crown.scale.x = site.right ? 1 : -1;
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

const state = { mode: 'mouth', shown: false, selected: null, autoOpened: false, view: 'front', playing: false, needsRender: true, last: performance.now(), pulse: 0, running: false };
let orbit;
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

    // Escondida (la otra vista del odontograma), no se dibuja: se dibuja al volver a verse (resize).
    if ((moving || state.needsRender) && canvas.width > 0) {
        activeScene().userData.head?.position.copy(camera.position);
        renderer.render(activeScene(), camera);
        state.needsRender = false;
    }

    if (state.running) {
        requestAnimationFrame(frame);
    }
}

function resize() {
    const { width, height } = stage.getBoundingClientRect();

    if (width === 0 || height === 0) {
        return;
    }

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

let childScale = 1;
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

    for (const button of ui.views?.querySelectorAll('[data-view]') ?? []) {
        button.setAttribute('aria-pressed', String(button.dataset.view === view));
    }

    requestRender();
}

/* ---------- Tocar una pieza ---------- */

/** Lo que hay bajo el dedo o el mouse: la pieza tocada, dónde y en qué cara de la pieza. Null si no hay pieza. */
function pick(event) {
    if (state.mode !== 'mouth') {
        return null;
    }

    const rect = canvas.getBoundingClientRect();
    pointer.set(((event.clientX - rect.left) / rect.width) * 2 - 1, -((event.clientY - rect.top) / rect.height) * 2 + 1);
    raycaster.setFromCamera(pointer, camera);

    return raycaster.intersectObjects(toothMeshes.filter((mesh) => mesh.parent.visible && mesh.parent.parent?.visible !== false), false)[0] ?? null;
}

/**
 * En qué cara de la pieza cayó el toque, con las letras del odontograma (V, P o L, M, D, O o I). Se mira el punto en
 * el marco de la pieza (mesial hacia +x, afuera hacia +z, la corona hacia arriba) con las mismas zonas con que se
 * pintan las caras; si no cae de lleno en ninguna, la más cercana: el borde de arriba, los costados o afuera y adentro.
 * Null en la pieza que falta (no tiene caras).
 */
function surfaceAt(hit) {
    const mesh = hit.object;
    const tooth = mesh.userData.tooth;

    if (!tooth?.key || tooth.look?.missing || tooth.look?.healing || !hit.face) {
        return null;
    }

    const local = mesh.worldToLocal(hit.point.clone());
    const normal = hit.face.normal;
    const zc = TEETH[tooth.key].c[2];
    const anterior = tooth.kind === 'incisor' || tooth.kind === 'canine';
    const top = anterior ? 'I' : 'O';
    const inner = tooth.upper ? 'P' : 'L';
    let best = null;
    let weight = 0.08;

    for (const surface of ['V', inner, 'M', 'D', top]) {
        const w = surfaceMask(surface === inner ? 'L' : surface, tooth, local.x, local.y, local.z - zc, normal.y, normal.z);

        if (w > weight) {
            [best, weight] = [surface, w];
        }
    }

    if (best) {
        return best;
    }

    const across = local.x / (tooth.md / 2);

    if (local.y / tooth.hc > (anterior ? 0.8 : 0.62) && normal.y > 0.2) {
        return top;
    }

    if (Math.abs(across) > 0.55) {
        return across > 0 ? 'M' : 'D';
    }

    return normal.z >= 0 ? 'V' : inner;
}

/** Tocar y pasar el mouse: en "Ver en 3D", la pieza se elige y se cuenta al costado; en el odontograma, decide él. */
function listen() {
    orbit.onTap = (event) => {
        const hit = pick(event);

        if (onTapTooth) {
            onTapTooth(hit ? hit.object.userData.tooth.n : null, hit ? surfaceAt(hit) : null);

            return;
        }

        if (hit) {
            select(hit.object.userData.tooth.n);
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
}

function select(n, moveCamera = true) {
    state.selected = n === null ? null : toothMeshes.find((mesh) => mesh.userData.tooth.n === n) ?? null;
    state.pulse = 0;

    // La pieza elegida queda a la luz y las demás, un poco más oscuras.
    for (const mesh of toothMeshes) {
        const base = (mesh.userData.base ??= { color: mesh.material.color.clone(), emissive: mesh.material.emissive.clone(), intensity: mesh.material.emissiveIntensity });
        mesh.material.color.copy(base.color).multiplyScalar(state.selected && mesh !== state.selected ? 0.8 : 1);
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
    const button = ui.views?.querySelector('[data-open]');

    if (button) {
        button.textContent = open ? 'Cerrar la boca' : 'Abrir la boca';
    }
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
    // En el odontograma no hay costado: lo que tiene la pieza se ve en su ficha.
    if (!side) {
        return;
    }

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
        // Cuándo se le hace lo que falta en esta pieza y qué: la próxima cita de su plan.
        tooth.appointment && el('p', { class: 'appointment' }, el('span', {}, `Su próxima cita: ${tooth.appointment.what}`), el('b', {}, tooth.appointment.when)),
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

    reveal(ui.views, mode === 'mouth');
    reveal(ui.legend, mode === 'mouth' && data.hasOdontogram);
    reveal(ui.stepControls, mode === 'implant');
    reveal(ui.stepTitle, mode === 'implant');
    reveal(ui.timeChip, false);

    if (side) {
        canvas.setAttribute('aria-label', mode === 'mouth' ? 'Su boca en 3D. Use las flechas para girarla y los botones + y - para acercar.' : 'El implante paso a paso, en 3D.');
    }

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

    const play = ui.stepControls?.querySelector('[data-step="play"]');

    if (play) {
        play.textContent = 'Verlo de corrido';
    }
}

function hideHint() {
    reveal(ui.hint, false);
}

/* ---------- Arranque ---------- */

let resizeObserver = null;
let listening = null;

/** Muestra u oculta un elemento de la página, si la página lo tiene. */
function reveal(element, visible) {
    if (element) {
        element.hidden = !visible;
    }
}

/**
 * Monta la boca en la página: data (Mouth3d), el lienzo y su escenario y, si los hay, el aviso para un equipo sin 3D,
 * el costado, las vistas, la leyenda, la pista y los controles del implante. Con onTap (el odontograma), cada toque le
 * dice la pieza y la cara tocadas (o null, null fuera de las piezas) y el costado no se usa. Devuelve cómo cambiarla:
 * update(data) la rearma con el odontograma nuevo, select(n) ilumina y acerca una pieza, destroy() la suelta.
 */
export function mount(options) {
    destroy();
    usePage(options);
    makeRenderer(options.fallback ?? 'Este equipo no puede mostrar el modelo en 3D.');
    listening = new AbortController();
    buildScenes();

    Object.assign(state, { mode: 'mouth', shown: false, selected: null, autoOpened: false, view: 'front', playing: false, needsRender: true, last: performance.now(), pulse: 0, running: true });
    orbit = new Orbit(canvas, () => {
        hideHint();
        requestRender();
    }, listening.signal);
    listen();
    listenToTabs(listening.signal);
    listenToViews(listening.signal);
    listenToSteps(listening.signal);

    if (ui.hint) {
        ui.hint.textContent = options.hintText ?? (touch ? 'Arrastre con un dedo para girarla y use dos dedos para acercar.' : 'Arrastre para girarla y use la rueda del mouse para acercar.');
        ui.hint.hidden = false;
    }

    resizeObserver = new ResizeObserver(resize);
    resizeObserver.observe(stage);
    resize();
    reveal(ui.views, true);
    reveal(ui.legend, data.hasOdontogram);
    setMode(data.openImplant && data.implant ? 'implant' : 'mouth');
    reveal(note, false);
    requestAnimationFrame(frame);

    return {
        update,
        select: (n, moveCamera = true) => select(n, moveCamera),
        destroy,
    };
}

/** Lo que la página le da: la boca, el lienzo, su escenario y las partes que tenga (las que no, quedan en null). */
function usePage(options) {
    data = options.data;
    canvas = options.canvas;
    stage = options.stage;
    note = options.note ?? null;
    side = options.side ?? null;
    onTapTooth = options.onTap ?? null;
    ui = {
        views: options.views ?? null,
        legend: options.legend ?? null,
        hint: options.hint ?? null,
        stepControls: options.stepControls ?? null,
        stepTitle: options.stepTitle ?? null,
        timeChip: options.timeChip ?? null,
        tabs: options.tabs ?? [],
    };
}

/** Las dos escenas, la boca y el implante, con sus luces; la mandíbula cuelga de su bisagra, cerrada. */
function buildScenes() {
    Object.assign(mouth, { scene: new THREE.Scene(), upper: null, lower: null, jaw: new THREE.Group(), open: false });
    Object.assign(implantView, { scene: new THREE.Scene(), group: null, tooth: null, step: 1, parts: null, clock: null });
    lights(mouth.scene);
    lights(implantView.scene);
    mouth.jaw.position.copy(HINGE);
    mouth.jaw.rotation.x = JAW.closed;
    mouth.scene.add(mouth.jaw);
    buildMouth();
}

/** Las pestañas "Su boca" y "Su implante": con el mouse o con las flechas del teclado. */
function listenToTabs(signal) {
    for (const tab of ui.tabs) {
        tab.addEventListener('click', () => setMode(tab.dataset.mode), { signal });
        tab.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                const next = ui.tabs[(ui.tabs.indexOf(tab) + 1) % ui.tabs.length];
                next.focus();
                setMode(next.dataset.mode);
            }
        }, { signal });
    }
}

/** De frente, arriba, abajo, y abrir o cerrar la boca. */
function listenToViews(signal) {
    ui.views?.addEventListener('click', (event) => {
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
    }, { signal });
}

/** Los pasos del implante: el anterior, el siguiente o verlo de corrido. */
function listenToSteps(signal) {
    ui.stepControls?.addEventListener('click', (event) => {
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
    }, { signal });
}

/**
 * Vuelve a armar la boca con lo que cambió en el odontograma (una marca nueva, una quitada, otra dentición), sin mover
 * la cámara: la pieza que estaba elegida sigue elegida.
 */
function update(next) {
    if (!state.running) {
        return;
    }

    const selected = state.selected?.userData.tooth.n ?? null;
    data = { ...data, ...next };
    state.selected = null;
    buildMouth();
    mouth.upper.visible = state.view !== 'lower';

    if (selected !== null) {
        select(selected, false);
    }

    requestRender();
}

/** Suelta lo que ocupa (la memoria de la tarjeta de video, lo que escucha y el dibujo de cada cuadro). */
function destroy() {
    if (!state.running) {
        return;
    }

    state.running = false;
    listening?.abort();
    resizeObserver?.disconnect();

    for (const arch of [mouth.upper, mouth.lower]) {
        if (arch) {
            dispose(arch);
        }
    }

    environment?.dispose();
    renderer?.dispose();
}

// "Ver en 3D": la página trae sus datos en #mouth-data y arranca sola.
const page = document.getElementById('mouth-data');

if (page) {
    mount({
        data: JSON.parse(page.textContent),
        canvas: document.getElementById('scene'),
        stage: document.getElementById('stage'),
        note: document.getElementById('stage-note'),
        side: document.getElementById('side'),
        views: document.getElementById('views'),
        legend: document.getElementById('legend'),
        hint: document.getElementById('hint'),
        stepControls: document.getElementById('step-controls'),
        stepTitle: document.getElementById('step-title'),
        timeChip: document.getElementById('time-chip'),
        tabs: [...document.querySelectorAll('[role="tab"]')],
        fallback: 'Este equipo no puede mostrar el modelo en 3D. Al costado está lo que tiene cada pieza.',
    });
}
