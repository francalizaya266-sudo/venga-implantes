/**
 * Anatomía de cada pieza dentaria como una función implícita F(x, y, z) (< 0 adentro), para armar dientes con su forma
 * real: perfil de la corona por vestibular y por proximal, cúspides, surcos, rebordes marginales, cíngulo, fosa
 * lingual y raíces.
 *
 * Marco de cada pieza (una pieza del lado derecho del paciente): x hacia mesial, y hacia oclusal (la unión de
 * esmalte y cemento por vestibular en y = 0) y z hacia vestibular. Medidas en mm, promedios de Wheeler.
 */

const clamp = (x, a, b) => (x < a ? a : x > b ? b : x);

function smin(a, b, k) {
    const h = Math.max(k - Math.abs(a - b), 0) / k;

    return Math.min(a, b) - h * h * k * 0.25;
}

function smax(a, b, k) {
    return -smin(-a, -b, k);
}

function sdEllipsoid(px, py, pz, rx, ry, rz) {
    const ax = px / rx;
    const ay = py / ry;
    const az = pz / rz;
    const k0 = Math.sqrt(ax * ax + ay * ay + az * az);
    const bx = px / (rx * rx);
    const by = py / (ry * ry);
    const bz = pz / (rz * rz);
    const k1 = Math.sqrt(bx * bx + by * by + bz * bz);

    return k1 === 0 ? -Math.min(rx, ry, rz) : (k0 * (k0 - 1)) / k1;
}

/** Cono redondeado entre dos esferas (Íñigo Quílez). */
function roundCone(a, b, r1, r2) {
    const bax = b[0] - a[0];
    const bay = b[1] - a[1];
    const baz = b[2] - a[2];
    const l2 = bax * bax + bay * bay + baz * baz;
    const rr = r1 - r2;
    const a2 = l2 - rr * rr;
    const il2 = 1 / l2;

    return (px, py, pz) => {
        const pax = px - a[0];
        const pay = py - a[1];
        const paz = pz - a[2];
        const y = pax * bax + pay * bay + paz * baz;
        const z = y - l2;
        const xx = pax * l2 - bax * y;
        const xy = pay * l2 - bay * y;
        const xz = paz * l2 - baz * y;
        const x2 = xx * xx + xy * xy + xz * xz;
        const y2 = y * y * l2;
        const z2 = z * z * l2;
        const k = Math.sign(rr) * rr * rr * x2;

        if (Math.sign(z) * a2 * z2 > k) {
            return Math.sqrt(x2 + z2) * il2 - r2;
        }

        if (Math.sign(y) * a2 * y2 < k) {
            return Math.sqrt(x2 + y2) * il2 - r1;
        }

        return (Math.sqrt(x2 * a2 * il2) + y * rr) * il2 - r1;
    };
}

/** Curva suave y sin rebotes por estos puntos [t, valor] (Fritsch–Carlson), tabulada para leerla rápido. */
function profile(points, from = -1.5, to = 1.6, size = 512) {
    const n = points.length;
    const xs = points.map((p) => p[0]);
    const ys = points.map((p) => p[1]);
    const d = [];
    const m = new Array(n).fill(0);

    for (let i = 0; i < n - 1; i++) {
        d.push((ys[i + 1] - ys[i]) / (xs[i + 1] - xs[i]));
    }

    m[0] = d[0];
    m[n - 1] = d[n - 2];

    for (let i = 1; i < n - 1; i++) {
        m[i] = d[i - 1] * d[i] <= 0 ? 0 : (d[i - 1] + d[i]) / 2;
    }

    for (let i = 0; i < n - 1; i++) {
        if (d[i] === 0) {
            m[i] = 0;
            m[i + 1] = 0;
            continue;
        }

        const a = m[i] / d[i];
        const b = m[i + 1] / d[i];
        const s = a * a + b * b;

        if (s > 9) {
            const tau = 3 / Math.sqrt(s);
            m[i] = tau * a * d[i];
            m[i + 1] = tau * b * d[i];
        }
    }

    const at = (t) => {
        if (t <= xs[0]) {
            return ys[0];
        }

        if (t >= xs[n - 1]) {
            return ys[n - 1];
        }

        let i = 0;

        while (t > xs[i + 1]) {
            i++;
        }

        const h = xs[i + 1] - xs[i];
        const s = (t - xs[i]) / h;
        const s2 = s * s;
        const s3 = s2 * s;

        return (2 * s3 - 3 * s2 + 1) * ys[i] + (s3 - 2 * s2 + s) * h * m[i] + (-2 * s3 + 3 * s2) * ys[i + 1] + (s3 - s2) * h * m[i + 1];
    };
    const table = new Float64Array(size + 1);

    for (let i = 0; i <= size; i++) {
        table[i] = at(from + ((to - from) * i) / size);
    }

    const scale = size / (to - from);

    return (t) => {
        const f = clamp((t - from) * scale, 0, size - 1e-9);
        const i = Math.floor(f);

        return table[i] + (table[i + 1] - table[i]) * (f - i);
    };
}

/* ---------- Las piezas ---------- */

/*
 * Cada pieza: medidas (md y bl: ancho mesiodistal y vestíbulo-lingual máximos; hc: alto de la corona por vestibular;
 * root: largo de la raíz), los perfiles de la corona (fracción de la mitad del ancho, de t = 0 en el cuello a t = 1 en
 * el borde o la punta de la cúspide): mes, dis (mitades mesial y distal, vistas por vestibular), buc, lin (mitades
 * vestibular y lingual, vistas por proximal), y cómo es arriba (borde incisal, cúspide o mesa oclusal).
 */

const INCISOR_UPPER = {
    kind: 'incisor',
    mes: [[0, 0.8], [0.3, 0.91], [0.6, 0.98], [0.86, 1], [0.95, 0.99], [1.04, 0.95]],
    dis: [[0, 0.8], [0.3, 0.92], [0.55, 0.985], [0.72, 1], [0.86, 0.94], [0.94, 0.82], [1.0, 0.68], [1.04, 0.55]],
    zc: [[0, 0], [0.2, 0.1], [0.5, 0.25], [0.8, 0.28], [0.95, 0.21], [1.04, 0.13]],
    buc: [[0, 0.85], [0.15, 0.9], [0.3, 0.82], [0.5, 0.6], [0.8, 0.28], [0.95, 0.13], [1.04, 0.07]],
    lin: [[0, 0.85], [0.18, 1.06], [0.32, 0.98], [0.5, 0.9], [0.7, 0.66], [0.88, 0.38], [1.04, 0.1]],
    nb: [[0, 2.2], [0.5, 2.4], [0.8, 2.8], [1.04, 3.0]],
    nl: [[0, 2.0], [0.4, 2.2], [0.8, 3.0], [1.04, 3.2]],
    lingualTaper: [[0, 0.45], [0.3, 0.5], [0.55, 0.3], [0.8, 0.08], [1.04, 0]],
    edgeRound: 0.55,
};

const INCISOR_LOWER = {
    kind: 'incisor',
    mes: [[0, 0.7], [0.3, 0.84], [0.6, 0.96], [0.86, 1], [0.96, 0.99], [1.04, 0.96]],
    dis: [[0, 0.7], [0.3, 0.84], [0.6, 0.96], [0.84, 1], [0.95, 0.96], [1.04, 0.88]],
    zc: [[0, 0], [0.5, 0.04], [0.85, 0.03], [1.04, -0.03]],
    buc: [[0, 0.88], [0.15, 0.96], [0.35, 0.88], [0.6, 0.64], [0.85, 0.34], [1.04, 0.15]],
    lin: [[0, 0.88], [0.2, 0.97], [0.35, 0.9], [0.55, 0.66], [0.8, 0.34], [1.04, 0.1]],
    nb: [[0, 2.2], [0.7, 2.6], [1.04, 3.0]],
    nl: [[0, 2.1], [0.7, 2.6], [1.04, 3.0]],
    lingualTaper: [[0, 0.25], [0.5, 0.15], [0.9, 0.05]],
    edgeRound: 0.45,
};

const CANINE = {
    kind: 'canine',
    mes: [[0, 0.74], [0.3, 0.88], [0.6, 0.98], [0.74, 1], [0.86, 0.96], [1.04, 0.78]],
    dis: [[0, 0.74], [0.3, 0.9], [0.55, 0.99], [0.66, 1], [0.8, 0.95], [1.04, 0.74]],
    zc: [[0, 0], [0.3, 0.12], [0.7, 0.2], [1.04, 0.12]],
    buc: [[0, 0.86], [0.18, 0.88], [0.4, 0.76], [0.6, 0.62], [0.82, 0.44], [1.04, 0.2]],
    lin: [[0, 0.86], [0.2, 1.08], [0.4, 0.98], [0.6, 0.8], [0.82, 0.52], [1.04, 0.16]],
    nb: 2.0,
    nl: [[0, 2.0], [1, 2.4]],
    lingualTaper: [[0, 0.4], [0.4, 0.4], [0.8, 0.2]],
    labialTaper: 0.22,
    edgeRound: 0.7,
};

const PREMOLAR = {
    kind: 'premolar',
    mes: [[0, 0.72], [0.3, 0.88], [0.6, 0.98], [0.78, 1], [0.9, 0.96], [1.04, 0.82]],
    dis: [[0, 0.72], [0.3, 0.88], [0.6, 0.98], [0.75, 1], [0.88, 0.95], [1.04, 0.8]],
    buc: [[0, 0.88], [0.18, 1], [0.4, 0.95], [0.65, 0.82], [0.88, 0.66], [1.04, 0.52]],
    lin: [[0, 0.88], [0.25, 0.98], [0.45, 1], [0.65, 0.92], [0.88, 0.74], [1.04, 0.58]],
    nb: 2.15,
    nl: 2.1,
    lingualTaper: 0.12,
    labialTaper: 0.06,
    edgeRound: 1.0,
};

const MOLAR = {
    kind: 'molar',
    mes: [[0, 0.8], [0.3, 0.9], [0.55, 0.97], [0.74, 1], [0.9, 0.97], [1.04, 0.86]],
    dis: [[0, 0.8], [0.3, 0.9], [0.55, 0.96], [0.72, 0.99], [0.9, 0.95], [1.04, 0.84]],
    buc: [[0, 0.9], [0.2, 1], [0.42, 0.97], [0.66, 0.88], [0.88, 0.76], [1.04, 0.64]],
    lin: [[0, 0.9], [0.25, 0.97], [0.48, 1], [0.7, 0.93], [0.9, 0.8], [1.04, 0.68]],
    nb: 2.6,
    nl: 2.5,
    edgeRound: 1.1,
};

/** Cúspides: [x, z] en fracción de la media corona arriba, alto bajo la cara (mm, + es más alta), pendiente y tamaño. */
const cusp = (x, z, dh = 0, slope = 0.62, size = 1) => ({ x, z, dh, slope, size });

/**
 * Las piezas de adulto (U arriba, L abajo) y de leche (u, l: A incisivo central … E segundo molar). Las raíces: una
 * (single), o varias con [x, z] en fracción del cuello, su largo, su ancho y su inclinación.
 */
export const TOOTH_TYPES = {
    U1: { ...INCISOR_UPPER, md: 8.6, bl: 7.1, hc: 10.6, root: 13, cej: 3.2, lobes: 0.035 },
    U2: {
        ...INCISOR_UPPER, md: 6.6, bl: 6.1, hc: 9.2, root: 13, cej: 2.8, lobes: 0.02,
        mes: [[0, 0.76], [0.3, 0.9], [0.6, 0.98], [0.82, 1], [0.94, 0.96], [1.04, 0.86]],
        dis: [[0, 0.76], [0.3, 0.9], [0.55, 0.98], [0.68, 1], [0.84, 0.93], [0.95, 0.78], [1.04, 0.56]],
        edgeRound: 0.7,
    },
    U3: { ...CANINE, md: 7.6, bl: 8.1, hc: 10.2, root: 17, cej: 2.4, tip: 0.1, mesialSlope: 0.5, distalSlope: 0.56 },
    U4: {
        ...PREMOLAR, md: 7.1, bl: 9.1, hc: 8.6, root: 14, cej: 1.1,
        cusps: [cusp(-0.12, 0.5, 0, 0.75, 1.1), cusp(0.12, -0.5, -1.0, 0.6, 0.95)],
        roots: [{ x: 0, z: 0.45, len: 14, r: 0.5 }, { x: 0, z: -0.5, len: 13, r: 0.45 }], furcation: 0.55,
    },
    U5: {
        ...PREMOLAR, md: 6.9, bl: 9.1, hc: 8.0, root: 14, cej: 1.0,
        cusps: [cusp(0, 0.5, 0, 0.7, 1.05), cusp(0, -0.5, -0.35, 0.65, 1.0)],
    },
    U6: {
        ...MOLAR, md: 10.4, bl: 11.2, hc: 7.6, root: 13, cej: 0.9, shear: 0.14,
        cusps: [cusp(0.48, 0.52, 0, 0.6, 1.05), cusp(-0.5, 0.55, -0.35, 0.62, 0.95), cusp(0.36, -0.46, 0.25, 0.55, 1.3), cusp(-0.58, -0.56, -1.2, 0.6, 0.78)],
        oblique: [2, 1],
        carabelli: true,
        roots: [{ x: 0.42, z: 0.5, len: 12.5, r: 0.42, tilt: [-0.12, 0.08] }, { x: -0.48, z: 0.52, len: 12, r: 0.36, tilt: [-0.04, 0.1] }, { x: 0, z: -0.55, len: 13.5, r: 0.48, tilt: [0, -0.22] }],
        furcation: 0.3,
    },
    U7: {
        ...MOLAR, md: 9.2, bl: 11.1, hc: 7.1, root: 12, cej: 0.8, shear: 0.2,
        cusps: [cusp(0.48, 0.52, 0, 0.62, 1.05), cusp(-0.48, 0.55, -0.4, 0.62, 0.9), cusp(0.32, -0.46, 0.2, 0.55, 1.3), cusp(-0.62, -0.6, -1.5, 0.6, 0.6)],
        oblique: [2, 1],
        roots: [{ x: 0.4, z: 0.48, len: 11.5, r: 0.42, tilt: [-0.14, 0.04] }, { x: -0.42, z: 0.5, len: 11, r: 0.36, tilt: [-0.1, 0.05] }, { x: 0, z: -0.5, len: 12.5, r: 0.48, tilt: [-0.04, -0.14] }],
        furcation: 0.38,
    },
    U8: {
        ...MOLAR, md: 8.6, bl: 10.4, hc: 6.6, root: 11, cej: 0.7, shear: 0.16,
        mes: [[0, 0.8], [0.3, 0.92], [0.6, 0.99], [0.75, 1], [0.9, 0.95], [1.04, 0.82]],
        dis: [[0, 0.78], [0.3, 0.88], [0.55, 0.93], [0.72, 0.93], [0.9, 0.86], [1.04, 0.7]],
        cusps: [cusp(0.46, 0.5, 0, 0.62, 1.05), cusp(-0.44, 0.48, -0.5, 0.62, 0.9), cusp(0.1, -0.48, 0.1, 0.55, 1.35)],
        roots: 'fused',
    },
    L1: { ...INCISOR_LOWER, md: 5.2, bl: 6.0, hc: 9.1, root: 12.5, cej: 2.8, lobes: 0.015 },
    L2: {
        ...INCISOR_LOWER, md: 5.7, bl: 6.4, hc: 9.6, root: 14, cej: 2.6, lobes: 0.015,
        dis: [[0, 0.7], [0.3, 0.84], [0.6, 0.96], [0.8, 1], [0.92, 0.94], [1.04, 0.8]],
    },
    L3: {
        ...CANINE, md: 7.0, bl: 7.7, hc: 11, root: 16, cej: 2.4, tip: 0.18, mesialSlope: 0.38, distalSlope: 0.52,
        mes: [[0, 0.78], [0.3, 0.92], [0.6, 0.99], [0.8, 1], [0.92, 0.95], [1.04, 0.8]],
        labialTaper: 0.15,
    },
    L4: {
        ...PREMOLAR, md: 7.0, bl: 7.7, hc: 8.6, root: 14, cej: 0.9,
        buc: [[0, 0.9], [0.18, 1], [0.4, 0.95], [0.65, 0.82], [0.88, 0.66], [1.04, 0.56]],
        lin: [[0, 0.86], [0.25, 0.9], [0.45, 0.9], [0.65, 0.84], [0.85, 0.72], [1.04, 0.6]],
        cusps: [cusp(0, 0.3, 0, 0.66, 1.15), cusp(0.12, -0.62, -2.0, 0.6, 0.8)],
        lingualTaper: 0.3,
    },
    L5: {
        ...PREMOLAR, md: 7.1, bl: 8.1, hc: 8.1, root: 14.5, cej: 0.9,
        cusps: [cusp(0, 0.42, 0, 0.72, 1.1), cusp(0.42, -0.5, -0.7, 0.6, 0.85), cusp(-0.45, -0.48, -1.1, 0.6, 0.8)],
    },
    L6: {
        ...MOLAR, md: 11.2, bl: 10.4, hc: 7.6, root: 14, cej: 0.9,
        lin: [[0, 0.86], [0.25, 0.93], [0.48, 0.98], [0.7, 1], [0.88, 0.9], [1.04, 0.74]],
        buc: [[0, 0.9], [0.18, 1], [0.4, 0.96], [0.62, 0.84], [0.85, 0.7], [1.04, 0.56]],
        cusps: [cusp(0.58, 0.42, -0.15, 0.6, 1.0), cusp(-0.05, 0.5, -0.25, 0.6, 1.0), cusp(-0.66, 0.3, -0.75, 0.62, 0.72), cusp(0.52, -0.5, 0.3, 0.6, 1.05), cusp(-0.32, -0.52, 0.12, 0.6, 1.0)],
        buccalGrooves: [0.27, -0.42],
        roots: [{ x: 0.52, z: 0, len: 14, r: 0.5, flat: 0.55, tilt: [-0.22, 0] }, { x: -0.52, z: 0, len: 13, r: 0.46, flat: 0.6, tilt: [-0.1, 0] }],
        furcation: 0.25,
    },
    L7: {
        ...MOLAR, md: 10.6, bl: 10.0, hc: 7.1, root: 13, cej: 0.8,
        lin: [[0, 0.86], [0.25, 0.93], [0.48, 0.98], [0.7, 1], [0.88, 0.9], [1.04, 0.74]],
        cusps: [cusp(0.5, 0.48, -0.2, 0.6, 1.0), cusp(-0.5, 0.5, -0.3, 0.6, 1.0), cusp(0.5, -0.5, 0.25, 0.6, 1.0), cusp(-0.5, -0.5, 0.1, 0.6, 1.0)],
        buccalGrooves: [0],
        roots: [{ x: 0.46, z: 0, len: 13, r: 0.5, flat: 0.55, tilt: [-0.2, 0] }, { x: -0.46, z: 0, len: 12, r: 0.46, flat: 0.6, tilt: [-0.14, 0] }],
        furcation: 0.32,
    },
    L8: {
        ...MOLAR, md: 10.1, bl: 9.6, hc: 6.9, root: 11, cej: 0.7,
        cusps: [cusp(0.5, 0.48, -0.2, 0.6, 1.0), cusp(-0.45, 0.5, -0.4, 0.6, 0.95), cusp(0.5, -0.5, 0.2, 0.6, 1.0), cusp(-0.45, -0.5, 0, 0.6, 0.95)],
        buccalGrooves: [0.05],
        roots: 'fused',
    },

    uA: { ...INCISOR_UPPER, md: 6.5, bl: 5.0, hc: 6.0, root: 10, cej: 1.6, primary: true, buc: [[0, 0.74], [0.12, 1], [0.3, 0.95], [0.55, 0.8], [0.8, 0.55], [1.04, 0.3]] },
    uB: { ...INCISOR_UPPER, md: 5.1, bl: 4.0, hc: 5.6, root: 11, cej: 1.4, primary: true, edgeRound: 0.8, buc: [[0, 0.74], [0.12, 1], [0.3, 0.95], [0.55, 0.8], [0.8, 0.55], [1.04, 0.3]] },
    uC: { ...CANINE, md: 7.0, bl: 7.0, hc: 6.5, root: 13, cej: 1.2, primary: true, tip: -0.08, mesialSlope: 0.6, distalSlope: 0.52 },
    uD: {
        ...PREMOLAR, md: 7.3, bl: 8.5, hc: 5.1, root: 10, cej: 0.6, primary: true,
        buc: [[0, 0.78], [0.12, 1], [0.35, 0.94], [0.65, 0.8], [0.88, 0.66], [1.04, 0.54]],
        cusps: [cusp(0.3, 0.52, 0, 0.62, 1.15), cusp(-0.42, 0.52, -0.5, 0.62, 0.9), cusp(0.15, -0.5, -0.2, 0.6, 1.2)],
        roots: [{ x: 0.42, z: 0.5, len: 10, r: 0.32, tilt: [0.15, 0.18] }, { x: -0.48, z: 0.52, len: 9.5, r: 0.3, tilt: [-0.2, 0.18] }, { x: 0, z: -0.55, len: 10.5, r: 0.36, tilt: [0, -0.3] }],
        furcation: 0.2,
    },
    uE: {
        ...MOLAR, md: 8.8, bl: 10.0, hc: 5.7, root: 11, cej: 0.6, primary: true, shear: 0.14,
        buc: [[0, 0.8], [0.12, 1], [0.35, 0.96], [0.66, 0.86], [0.88, 0.74], [1.04, 0.62]],
        cusps: [cusp(0.48, 0.52, 0, 0.6, 1.05), cusp(-0.5, 0.55, -0.35, 0.62, 0.95), cusp(0.36, -0.46, 0.25, 0.55, 1.3), cusp(-0.58, -0.56, -1.0, 0.6, 0.8)],
        oblique: [2, 1],
        roots: [{ x: 0.42, z: 0.5, len: 11, r: 0.34, tilt: [0.15, 0.2] }, { x: -0.48, z: 0.52, len: 10.5, r: 0.3, tilt: [-0.2, 0.2] }, { x: 0, z: -0.55, len: 11.5, r: 0.38, tilt: [0, -0.32] }],
        furcation: 0.2,
    },
    lA: { ...INCISOR_LOWER, md: 4.2, bl: 4.0, hc: 5.0, root: 9, cej: 1.4, primary: true, buc: [[0, 0.76], [0.12, 1], [0.3, 0.94], [0.6, 0.7], [0.85, 0.42], [1.04, 0.22]] },
    lB: { ...INCISOR_LOWER, md: 4.4, bl: 4.0, hc: 5.2, root: 10, cej: 1.4, primary: true, buc: [[0, 0.76], [0.12, 1], [0.3, 0.94], [0.6, 0.7], [0.85, 0.42], [1.04, 0.22]] },
    lC: { ...CANINE, md: 5.0, bl: 5.0, hc: 6.0, root: 11.5, cej: 1.2, primary: true, tip: 0.08, mesialSlope: 0.45, distalSlope: 0.55 },
    lD: {
        ...MOLAR, md: 7.7, bl: 7.0, hc: 6.0, root: 9.5, cej: 0.6, primary: true,
        buc: [[0, 0.78], [0.12, 1], [0.35, 0.96], [0.62, 0.84], [0.85, 0.7], [1.04, 0.56]],
        cusps: [cusp(0.45, 0.42, 0, 0.66, 1.2), cusp(-0.45, 0.45, -0.6, 0.62, 0.85), cusp(0.42, -0.48, 0.3, 0.7, 1.05), cusp(-0.45, -0.48, -0.4, 0.62, 0.85)],
        roots: [{ x: 0.52, z: 0, len: 9.5, r: 0.36, flat: 0.55, tilt: [0.3, 0] }, { x: -0.52, z: 0, len: 9, r: 0.34, flat: 0.6, tilt: [-0.3, 0] }],
        furcation: 0.2,
    },
    lE: {
        ...MOLAR, md: 9.9, bl: 8.7, hc: 5.5, root: 10, cej: 0.6, primary: true,
        buc: [[0, 0.78], [0.12, 1], [0.35, 0.96], [0.62, 0.84], [0.85, 0.7], [1.04, 0.56]],
        cusps: [cusp(0.58, 0.42, -0.15, 0.6, 1.0), cusp(-0.05, 0.5, -0.25, 0.6, 1.0), cusp(-0.66, 0.3, -0.6, 0.62, 0.8), cusp(0.52, -0.5, 0.3, 0.6, 1.05), cusp(-0.32, -0.52, 0.12, 0.6, 1.0)],
        buccalGrooves: [0.27, -0.42],
        roots: [{ x: 0.52, z: 0, len: 10, r: 0.38, flat: 0.55, tilt: [0.3, 0] }, { x: -0.52, z: 0, len: 9.5, r: 0.36, flat: 0.6, tilt: [-0.32, 0] }],
        furcation: 0.18,
    },
};

/** Qué tipo de pieza es un número FDI: 11 → U1, 36 → L6, 55 → uE, 74 → lD. */
export function typeOf(n) {
    const quadrant = Math.floor(n / 10);
    const position = n % 10;
    const upper = [1, 2, 5, 6].includes(quadrant);

    if (quadrant >= 5) {
        return (upper ? 'u' : 'l') + 'ABCDE'[position - 1];
    }

    return (upper ? 'U' : 'L') + position;
}

/* ---------- La función de cada pieza ---------- */

/**
 * F(x, y, z) de la pieza: negativa adentro. roots: 'stub' (solo el cuello de la raíz, para la boca, donde la encía la
 * tapa) o 'full' (las raíces enteras, para el dibujo del odontograma).
 */
export function toothField(key, { roots: rootMode = 'stub', stub = 4.5 } = {}) {
    const spec = TOOTH_TYPES[key];
    const { md, bl, hc } = spec;
    const hm = md / 2;
    const hb = bl / 2;
    const mes = profile(spec.mes);
    const dis = profile(spec.dis);
    const buc = profile(spec.buc);
    const lin = profile(spec.lin);
    const zc = profile(spec.zc ?? [[0, 0], [1, 0]]);
    const asProfile = (value, fallback) => profile(Array.isArray(value) ? value : [[0, value ?? fallback], [1, value ?? fallback]]);
    const nbAt = asProfile(spec.nb, 2.2);
    const nlAt = asProfile(spec.nl, 2.2);
    const lingualTaper = asProfile(spec.lingualTaper, 0);
    const labialTaper = asProfile(spec.labialTaper, 0);
    const shear = spec.shear ?? 0;
    const posterior = spec.kind === 'premolar' || spec.kind === 'molar';
    const anterior = !posterior;
    const topA = ((mes(1) + dis(1)) / 2) * hm;
    const topC = ((buc(1) + lin(1)) / 2) * hb;
    const center = ((buc(1) - lin(1)) / 2) * hb;
    const cusps = (spec.cusps ?? []).map((c) => {
        const z = center + c.z * topC * 1.12;

        return { x: c.x * topA * 1.02 + shear * z, z, h: hc + c.dh, slope: c.slope * 0.92, r: c.size };
    });
    const maxCusp = cusps.length ? Math.max(...cusps.map((c) => c.h)) : hc;
    const k = spec.kind === 'molar' ? 0.17 : 0.2;
    const root0 = { mes: mes(0) * hm, dis: dis(0) * hm, buc: buc(0) * hb, lin: lin(0) * hb };
    const rootDefs = Array.isArray(spec.roots) ? spec.roots : null;
    const furcation = rootDefs ? (spec.furcation ?? 0.3) * spec.root : spec.root;
    const bend = anterior ? 0.07 : 0.04;

    /** La mesa oclusal: el máximo suave de las cúspides, los rebordes marginales y la cresta oblicua. */
    const occlusal = (x, z) => {
        let sum = 0;

        for (const c of cusps) {
            const dx = (x - c.x) / c.r;
            const dz = (z - c.z) / c.r;
            const d = Math.sqrt(dx * dx + dz * dz + 0.03);
            sum += Math.exp((c.h - c.slope * Math.pow(d, 1.35)) / k);
        }

        // Rebordes marginales: cierran la mesa por mesial y por distal, más bajos que las cúspides.
        const ridgeDrop = spec.kind === 'molar' ? 1.55 : 1.75;

        for (const side of [1, -1]) {
            const ridgeX = side * (topA - 0.7) + shear * (z - center);
            const dx = (x - ridgeX) * 1.4;
            const dz = Math.max(0, Math.abs(z - center) - topC * 0.5);
            sum += Math.exp((maxCusp - ridgeDrop - 1.0 * Math.sqrt(dx * dx + dz * dz + 0.02)) / k);
        }

        if (spec.oblique) {
            const a = cusps[spec.oblique[0]];
            const b = cusps[spec.oblique[1]];
            const abx = b.x - a.x;
            const abz = b.z - a.z;
            const t = clamp(((x - a.x) * abx + (z - a.z) * abz) / (abx * abx + abz * abz), 0, 1);
            const dx = x - (a.x + abx * t);
            const dz = z - (a.z + abz * t);
            const h = Math.min(a.h, b.h) - 1.25 - 0.35 * Math.sin(Math.PI * t);
            sum += Math.exp((h - 1.1 * Math.sqrt(dx * dx + dz * dz)) / k);
        }

        // El fondo de las fosas.
        sum += Math.exp((maxCusp - (spec.kind === 'molar' ? 3.3 : 2.9)) / k);

        return k * Math.log(sum);
    };

    /** El borde incisal o la punta del canino. */
    const incisal = (x) => {
        if (spec.kind === 'canine') {
            const d = x - spec.tip * hm;
            const slope = d > 0 ? spec.mesialSlope : spec.distalSlope;

            return hc + 0.18 - slope * Math.sqrt(d * d + 0.12);
        }

        return hc + 0.12 - 0.01 * x * x;
    };

    /**
     * El contorno a cada altura: dos mitades de superelipse por lado. En la raíz, el cuello se va afinando hasta el
     * ápice. Las caras se ahuecan o abultan donde la pieza las tiene: fosa lingual, lóbulos, surcos y crestas.
     */
    const section = (x, y, z) => {
        const t = y / hc;
        let am;
        let ad;
        let cb;
        let cl;
        const tc = clamp(t, 0, 1.04);
        let eb = nbAt(tc);
        let el = nlAt(tc);
        let px = x;

        let pz = z;

        if (y >= 0) {
            pz = z - zc(t) * hb;
            am = mes(t) * hm;
            ad = dis(t) * hm;
            cb = buc(t) * hb;
            cl = lin(t) * hb;
        } else {
            const s = clamp(-y / spec.root, 0, 1);
            const taper = 1 - 0.8 * Math.pow(s, 1.35);
            const blend = clamp(-y / 2.5, 0, 1);
            am = root0.mes * taper;
            ad = root0.dis * taper;
            cb = root0.buc * taper;
            cl = root0.lin * taper;
            eb = eb + (2.05 - eb) * blend;
            el = el + (2.05 - el) * blend;
            px = x + bend * spec.root * s * s;
        }

        const xs = px - shear * pz;
        const A = xs >= 0 ? am : ad;
        const u = Math.abs(xs) / A;

        if (y > 0) {
            if (pz < 0 && anterior) {
                // Fosa lingual entre los rebordes marginales, sobre el cíngulo; el canino tiene dos y una cresta al medio.
                const between = 1 - clamp((u - 0.5) / 0.28, 0, 1);
                const height = clamp((t - 0.28) / 0.16, 0, 1) * (1 - clamp((t - 0.86) / 0.16, 0, 1));
                const ridge = spec.kind === 'canine' ? 1 - 0.85 * Math.exp(-(xs * xs) / 0.5) : 1;
                cl *= 1 - (spec.kind === 'canine' ? 0.17 : 0.2) * between * between * height * ridge;
            }

            if (pz > 0 && spec.lobes && t > 0.3) {
                cb *= 1 - spec.lobes * Math.exp(-((u - 0.38) ** 2) / 0.014) * clamp((t - 0.3) / 0.3, 0, 1);
            }

            if (pz > 0 && (spec.kind === 'canine' || spec.kind === 'premolar')) {
                // La cresta vestibular: baja de la punta de la cúspide.
                cb *= 1 + 0.045 * Math.exp(-(xs * xs) / 1.6) * clamp((t - 0.25) / 0.4, 0, 1);
            }

            if (pz > 0 && spec.buccalGrooves) {
                for (const g of spec.buccalGrooves) {
                    const d = (xs / hm - g) * hm;
                    cb *= 1 - 0.07 * Math.exp(-(d * d) / 0.12) * clamp((t - 0.42) / 0.36, 0, 1);
                }
            }
        }

        const C = pz >= 0 ? cb : cl;
        const n = pz >= 0 ? eb : el;
        const v = Math.abs(pz) / C;
        // Más angosta hacia lingual (cíngulo) o hacia vestibular (cresta del canino), redonda en las caras proximales.
        const taper = y > -2 ? (pz < 0 ? lingualTaper(tc) : labialTaper(tc)) * clamp(1 + y / 2, 0, 1) : 0;
        let A2 = A;

        if (taper > 0) {
            A2 = A * (1 - taper * Math.pow(Math.min(v, 1), 1.3));
        }

        const u2 = Math.abs(xs) / A2;
        const un = Math.pow(u2, n);
        const vn = Math.pow(v, n);
        const r = Math.pow(un + vn, 1 / n);
        const q = Math.pow(Math.max(r, 1e-6), 1 - n);
        const gx = (q * Math.pow(u2, n - 1)) / A2;
        const gz = (q * Math.pow(v, n - 1)) / C;
        const g = Math.sqrt(gx * gx + gz * gz) || 1 / Math.min(A2, C);

        return (r - 1) / g;
    };

    // Las raíces separadas de las muelas y del primer premolar de arriba (solo en el dibujo con raíces).
    const rootParts = [];

    if (rootMode === 'full' && rootDefs) {
        for (const def of rootDefs) {
            const x0 = def.x * Math.min(root0.mes, root0.dis);
            const z0 = def.z * Math.min(root0.buc, root0.lin);
            const len = def.len - furcation;
            const [tx, tz] = def.tilt ?? [0, 0];
            const top = [x0 * 0.55, -furcation + 2.6, z0 * 0.55];
            const mid = [x0 + tx * len * 0.3, -furcation - len * 0.5, z0 + tz * len * 0.45];
            const apex = [x0 + tx * len, -def.len, z0 + tz * len];
            const r1 = def.r * Math.min(root0.mes + root0.dis, root0.buc + root0.lin) * 0.5;
            const flat = def.flat ?? 1;
            const a = roundCone(top, mid, r1, r1 * 0.74);
            const b = roundCone(mid, apex, r1 * 0.74, Math.max(0.32, r1 * 0.2));
            rootParts.push((x, y, z) => {
                const sx = x0 + (x - x0) / flat;

                return Math.min(a(sx, y, z), b(sx, y, z)) * Math.min(1, flat * 1.25);
            });
        }
    }

    const bottom = rootMode === 'full' ? furcation : Math.min(stub, spec.root);
    const roundTop = spec.edgeRound;
    const carabelli = spec.carabelli ? cusps[2] : null;

    return (x, y, z) => {
        const top = posterior ? occlusal(x, z) : incisal(x);
        let f = smax(section(x, y, z), (y - top) * 0.82, roundTop);
        f = smax(f, -(y + bottom), rootMode === 'full' && !rootDefs ? 1.4 : 1.6);

        if (carabelli) {
            f = smin(f, sdEllipsoid(x - carabelli.x - 0.3, y - hc * 0.5, z - (-lin(0.5) * hb + 0.42), 0.9, 1.1, 0.34), 0.4);
        }

        for (const part of rootParts) {
            f = smin(f, part(x, y, z), 1.4);
        }

        return f;
    };
}

/** Los ángulos de arriba abajo de la grilla de cada pieza: más filas en la corona (de 0 a 115°) que en el cuello. */
export function polarAngles(count) {
    const crown = Math.round(count * 0.78);
    const split = (115 / 180) * Math.PI;
    const angles = [];

    for (let i = 0; i < count; i++) {
        angles.push(i < crown ? (split * i) / crown : split + ((Math.PI - split) * (i - crown)) / (count - 1 - crown));
    }

    return angles;
}

/** Altura de la unión esmalte-cemento a cada lado de la pieza: más arriba por proximal (curva cervical). */
export function cejHeight(key, x, z) {
    const spec = TOOTH_TYPES[key];
    const angle = Math.atan2(z, x);

    return spec.cej * Math.pow(Math.cos(angle), 2);
}

export function toothCenter(key) {
    const spec = TOOTH_TYPES[key];

    return [0, spec.hc * 0.42, 0];
}
