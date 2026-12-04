/**
 * Arma el dibujo de cada pieza del odontograma a partir de su anatomía (anatomy.mjs), visto por vestibular, y lo
 * guarda en app/Support/ToothOutlines.php: el contorno de la corona, el de las raíces (y aparte la palatina, que se ve
 * detrás), la línea de las cúspides de adelante cuando las de atrás asoman por encima, los surcos vestibulares, los
 * conductos y las medidas.
 *
 * El marco es el del dibujo: borde oclusal en y = 0, la corona hacia y negativa hasta el cuello y las raíces más
 * arriba; mesial hacia x positiva. 3 unidades por mm.
 *
 * Correr desde backend/:  node resources/teeth/drawing.mjs
 */
import { writeFileSync } from 'node:fs';
import { TOOTH_TYPES, toothField } from './anatomy.mjs';

const SCALE = 3;
const STEP = 0.07;

/** Marching squares: las curvas donde field = 0, como listas cerradas de puntos [x, y] en mm. */
function contours(field, nx, ny, x0, y0, step) {
    const value = (i, j) => field[j * nx + i];
    const segments = new Map();
    const point = (key) => {
        const [kind, i, j] = key.split(':');
        const a = Number(i);
        const b = Number(j);

        if (kind === 'h') {
            const t = value(a, b) / (value(a, b) - value(a + 1, b));

            return [x0 + (a + t) * step, y0 + b * step];
        }

        const t = value(a, b) / (value(a, b) - value(a, b + 1));

        return [x0 + a * step, y0 + (b + t) * step];
    };
    const link = (from, to) => {
        segments.set(from, [...(segments.get(from) ?? []), to]);
        segments.set(to, [...(segments.get(to) ?? []), from]);
    };

    for (let j = 0; j < ny - 1; j++) {
        for (let i = 0; i < nx - 1; i++) {
            const a = value(i, j) < 0;
            const b = value(i + 1, j) < 0;
            const c = value(i + 1, j + 1) < 0;
            const d = value(i, j + 1) < 0;
            const index = (a ? 1 : 0) | (b ? 2 : 0) | (c ? 4 : 0) | (d ? 8 : 0);

            if (index === 0 || index === 15) {
                continue;
            }

            const bottom = `h:${i}:${j}`;
            const right = `v:${i + 1}:${j}`;
            const top = `h:${i}:${j + 1}`;
            const left = `v:${i}:${j}`;
            const center = (value(i, j) + value(i + 1, j) + value(i + 1, j + 1) + value(i, j + 1)) / 4 < 0;
            const pairs = {
                1: [[left, bottom]], 2: [[bottom, right]], 3: [[left, right]], 4: [[right, top]],
                5: center ? [[left, top], [bottom, right]] : [[left, bottom], [right, top]],
                6: [[bottom, top]], 7: [[left, top]], 8: [[top, left]], 9: [[top, bottom]],
                10: center ? [[bottom, left], [top, right]] : [[bottom, right], [top, left]],
                11: [[top, right]], 12: [[right, left]], 13: [[right, bottom]], 14: [[bottom, left]],
            }[index];

            for (const [from, to] of pairs) {
                link(from, to);
            }
        }
    }

    const loops = [];
    const used = new Set();

    for (const start of segments.keys()) {
        if (used.has(start)) {
            continue;
        }

        const loop = [];
        let previous = null;
        let current = start;

        while (current && !used.has(current)) {
            used.add(current);
            loop.push(point(current));
            const next = (segments.get(current) ?? []).find((key) => key !== previous && !used.has(key));
            previous = current;
            current = next;
        }

        if (loop.length > 8) {
            loops.push(loop);
        }
    }

    return loops;
}

/** Ramer–Douglas–Peucker: quita puntos que no cambian la forma más que tolerance. */
function simplify(points, tolerance) {
    if (points.length < 3) {
        return points;
    }

    const [a, b] = [points[0], points[points.length - 1]];
    let worst = 0;
    let index = 0;

    for (let i = 1; i < points.length - 1; i++) {
        const [px, py] = points[i];
        const dx = b[0] - a[0];
        const dy = b[1] - a[1];
        const length = Math.hypot(dx, dy) || 1e-9;
        const distance = Math.abs(dy * px - dx * py + b[0] * a[1] - b[1] * a[0]) / length;

        if (distance > worst) {
            worst = distance;
            index = i;
        }
    }

    if (worst <= tolerance) {
        return [a, b];
    }

    return [...simplify(points.slice(0, index + 1), tolerance).slice(0, -1), ...simplify(points.slice(index), tolerance)];
}

function closedSimplify(loop, tolerance) {
    // Parte el lazo en los dos puntos más alejados entre sí, para no perder ninguna punta.
    let far = 0;
    let best = 0;

    for (let i = 0; i < loop.length; i++) {
        const d = Math.hypot(loop[i][0] - loop[0][0], loop[i][1] - loop[0][1]);

        if (d > best) {
            best = d;
            far = i;
        }
    }

    const first = simplify(loop.slice(0, far + 1), tolerance);
    const second = simplify([...loop.slice(far), loop[0]], tolerance);

    return [...first.slice(0, -1), ...second.slice(0, -1)];
}

const n = (value) => {
    const text = (Math.round(value * 10) / 10).toFixed(1).replace(/\.0$/, '');

    return text === '-0' ? '0' : text;
};

/** Del mm de la anatomía (y hacia la corona) al dibujo (borde oclusal en 0, raíces hacia y negativa). */
const toDrawing = (top) => ([x, y]) => [x * SCALE, (y - top) * SCALE];

function pathOf(loops, top, closed = true) {
    return loops
        .map((loop) => loop.map(toDrawing(top)))
        .map((loop) => `M ${loop.map(([x, y]) => `${n(x)},${n(y)}`).join(' L ')}${closed ? ' Z' : ''}`)
        .join(' ');
}

const area = (loop) => Math.abs(loop.reduce((sum, [x, y], i) => {
    const [x2, y2] = loop[(i + 1) % loop.length];

    return sum + x * y2 - x2 * y;
}, 0)) / 2;

const types = {};

for (const [key, spec] of Object.entries(TOOTH_TYPES)) {
    const started = Date.now();
    const F = toothField(key, { roots: 'full' });
    const hm = spec.md / 2;
    const hb = spec.bl / 2;
    const x0 = -hm - 1.6;
    const x1 = hm + 1.6;
    const y0 = -spec.root - 1.5;
    const y1 = spec.hc + 1.6;
    const nx = Math.ceil((x1 - x0) / STEP) + 1;
    const ny = Math.ceil((y1 - y0) / STEP) + 1;
    // Lo que se ve de frente: el mínimo del campo a lo largo de cada línea de vista (toda la pieza, su mitad de
    // adelante y su mitad de atrás).
    const all = new Float32Array(nx * ny);
    const front = new Float32Array(nx * ny);
    const back = new Float32Array(nx * ny);
    const zs = [];

    for (let z = -hb - 1.2; z <= hb + 1.2; z += 0.12) {
        zs.push(z);
    }

    for (let j = 0; j < ny; j++) {
        const y = y0 + j * STEP;

        for (let i = 0; i < nx; i++) {
            const x = x0 + i * STEP;
            let f = Infinity;
            let b = Infinity;

            for (const z of zs) {
                const v = F(x, y, z);

                if (z >= 0) {
                    f = Math.min(f, v);
                } else {
                    b = Math.min(b, v);
                }
            }

            front[j * nx + i] = f;
            back[j * nx + i] = b;
            all[j * nx + i] = Math.min(f, b);
        }
    }

    // El cuello por vestibular: en el medio a la altura 0 y subiendo hacia proximal (la curva cervical).
    const neckAt = (x) => {
        const u = Math.min(1, Math.abs(x) / hm);

        return spec.cej * u * u * u;
    };
    const crownField = new Float32Array(nx * ny);
    const rootField = new Float32Array(nx * ny);
    const palatalField = new Float32Array(nx * ny);
    const frontCrownField = new Float32Array(nx * ny);

    for (let j = 0; j < ny; j++) {
        const y = y0 + j * STEP;

        for (let i = 0; i < nx; i++) {
            const x = x0 + i * STEP;
            const k = j * nx + i;
            const neck = neckAt(x);
            crownField[k] = Math.max(all[k], neck - y);
            frontCrownField[k] = Math.max(front[k], neck - y);
            // Las raíces llegan un poco por debajo de la corona, para que no quede una rendija entre las dos.
            rootField[k] = Math.max(front[k], y - neck - 0.5);
            palatalField[k] = Math.max(back[k], y - neck - 0.5);
        }
    }

    const crownLoops = contours(crownField, nx, ny, x0, y0, STEP).sort((a, b) => area(b) - area(a)).slice(0, 1).map((loop) => closedSimplify(loop, 0.045));
    const crownPoints = crownLoops[0];
    const top = Math.max(...crownPoints.map(([, y]) => y));
    const rootLoops = contours(rootField, nx, ny, x0, y0, STEP).filter((loop) => area(loop) > 1).map((loop) => closedSimplify(loop, 0.05));
    const hasPalatal = Array.isArray(spec.roots) && spec.roots.some((root) => root.z < 0);
    const palatalLoops = hasPalatal ? contours(palatalField, nx, ny, x0, y0, STEP).filter((loop) => area(loop) > 1).map((loop) => closedSimplify(loop, 0.05)) : [];

    // Las cúspides de adelante: solo donde quedan por dentro del contorno (cuando las de atrás asoman por encima).
    const inside = (x, y) => {
        const i = Math.round((x - x0) / STEP);
        const j = Math.round((y - y0) / STEP);

        return all[j * nx + i];
    };
    const frontLines = [];

    for (const loop of contours(frontCrownField, nx, ny, x0, y0, STEP)) {
        let run = [];

        for (const p of loop) {
            if (inside(p[0], p[1]) < -0.12 && p[1] > neckAt(p[0]) + 0.6) {
                run.push(p);
            } else {
                if (run.length > 6) {
                    frontLines.push(simplify(run, 0.04));
                }

                run = [];
            }
        }

        if (run.length > 6) {
            frontLines.push(simplify(run, 0.04));
        }
    }

    // Los surcos vestibulares de las muelas: bajan desde el borde oclusal hasta cerca de la mitad de la corona.
    const grooves = (spec.buccalGrooves ?? []).map((g) => {
        const x = g * hm * 0.92;
        let edge = top;

        while (edge > 0 && front[Math.round((edge - y0) / STEP) * nx + Math.round((x - x0) / STEP)] > 0) {
            edge -= STEP;
        }

        return [[x, edge - 0.15], [x * 0.96, spec.hc * 0.42]].map(toDrawing(top)).flat().map((v) => Math.round(v * 10) / 10);
    });

    // Los conductos: del techo de la cámara pulpar al ápice de cada raíz, por su eje.
    const furcation = Array.isArray(spec.roots) ? (spec.furcation ?? 0.3) * spec.root : spec.root;
    const chamber = [0, spec.hc * (spec.kind === 'molar' || spec.kind === 'premolar' ? 0.32 : 0.45)];
    const canals = Array.isArray(spec.roots)
        ? spec.roots.map((root) => {
            const base = Math.min(spec.mes[0][1], spec.dis[0][1]) * hm;
            const xTop = root.x * base * 0.55;
            const len = root.len - furcation;
            const [tx] = root.tilt ?? [0, 0];
            const xApex = root.x * base + tx * len;

            return [chamber, [xTop * 0.6, -0.6], [xTop, -furcation + 1.5], [root.x * base + tx * len * 0.3, -furcation - len * 0.5], [xApex, -root.len + 1]];
        })
        : [[chamber, [0, -0.6], [-0.07 * spec.root * 0.25, -spec.root * 0.5], [-0.07 * spec.root * 0.81, -spec.root * 0.9], [-0.07 * spec.root * 0.95, -spec.root + 1]]];

    const neckHalf = (() => {
        let x = 0;

        while (inside(x, 0.1) < 0) {
            x += STEP;
        }

        return x;
    })();
    const crownWidth = Math.max(...crownPoints.map(([x]) => Math.abs(x)));

    types[key] = {
        crown: pathOf(crownLoops, top),
        front: frontLines.map((line) => `M ${line.map(toDrawing(top)).map(([x, y]) => `${n(x)},${n(y)}`).join(' L ')}`).join(' '),
        roots: pathOf(rootLoops, top),
        palatal: palatalLoops.length ? pathOf(palatalLoops, top) : null,
        grooves,
        canals: canals.map((canal) => canal.map(toDrawing(top)).flat().map((v) => Math.round(v * 10) / 10)),
        halfWidth: Math.round(crownWidth * SCALE * 10) / 10,
        neck: Math.round(neckHalf * SCALE * 10) / 10,
        crownHeight: Math.round(top * SCALE * 10) / 10,
        height: Math.round((top + spec.root) * SCALE * 10) / 10,
        anterior: spec.kind === 'incisor' || spec.kind === 'canine',
    };
    console.log(key, `${Date.now() - started} ms`, 'crown pts', crownPoints.length, 'roots', rootLoops.length, 'palatal', palatalLoops.length, 'front', frontLines.length);
}

const php = (value, indent = '        ') => {
    if (value === null) {
        return 'null';
    }

    if (typeof value === 'boolean') {
        return value ? 'true' : 'false';
    }

    if (typeof value === 'number') {
        return Number.isInteger(value) ? `${value}.0` : String(value);
    }

    if (typeof value === 'string') {
        return `'${value}'`;
    }

    if (Array.isArray(value)) {
        return `[${value.map((item) => php(item, indent)).join(', ')}]`;
    }

    return `[\n${Object.entries(value).map(([k, v]) => `${indent}    '${k}' => ${php(v, `${indent}    `)},`).join('\n')}\n${indent}]`;
};

const body = Object.entries(types).map(([key, value]) => `        '${key}' => ${php(value, '        ')},`).join('\n');
const file = `<?php

namespace App\\Support;

/**
 * El dibujo de cada tipo de pieza para el odontograma, sacado de su anatomía en 3D (resources/teeth/drawing.mjs; no
 * editar a mano). Visto por vestibular, con el borde oclusal en y = 0, la corona hacia y negativa hasta el cuello y
 * las raíces más arriba; mesial hacia x positiva; 3 unidades por mm. Los conductos y los surcos son listas de puntos
 * x, y seguidos.
 *
 * @phpstan-type Outline array{crown: string, front: string, roots: string, palatal: string|null, grooves: list<list<float>>, canals: list<list<float>>, halfWidth: float, neck: float, crownHeight: float, height: float, anterior: bool}
 */
final class ToothOutlines
{
    /** @var array<string, Outline> */
    public const TYPES = [
${body}
    ];
}
`;

writeFileSync(new URL('../../app/Support/ToothOutlines.php', import.meta.url), file);
console.log('Listo:', Object.keys(types).length, 'piezas.');
