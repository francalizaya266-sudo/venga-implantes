/**
 * Arma los dientes del 3D a partir de su anatomía (anatomy.mjs) y los guarda en public/js/mouth-3d-teeth.js.
 *
 * Cada pieza se guarda como la distancia desde un punto de su corona hasta su superficie, en una grilla de ángulos
 * (72 alrededor por 64 de arriba abajo): con eso public/js/mouth-3d.js arma la malla en el navegador, sin descargar
 * modelos. La corona va completa y la raíz solo hasta 4,5 mm bajo el cuello, que es lo que tapa la encía.
 *
 * Correr desde backend/:  node resources/teeth/build.mjs
 * Después, subir el número de ?v= en el import de mouth-3d.js para que los navegadores no usen el archivo viejo.
 */
import { writeFileSync } from 'node:fs';
import { TOOTH_TYPES, polarAngles, toothField } from './anatomy.mjs';

const THETA = 72;
const PHI = 64;
const phis = polarAngles(PHI);
const teeth = {};
let crossedTwice = 0;

for (const key of Object.keys(TOOTH_TYPES)) {
    const spec = TOOTH_TYPES[key];
    const F = toothField(key, { roots: 'stub', stub: 4.5 });
    const cy = spec.hc * 0.4;

    // El centro: a esa altura, a medio camino entre la cara vestibular y la lingual.
    let zLingual = -spec.bl;
    let zBuccal = spec.bl;

    while (F(0, cy, zLingual) >= 0) {
        zLingual += 0.01;
    }

    while (F(0, cy, zBuccal) >= 0) {
        zBuccal -= 0.01;
    }

    const cz = (zLingual + zBuccal) / 2;
    const radii = new Float64Array(THETA * PHI);

    for (let p = 0; p < PHI; p++) {
        const phi = phis[p];

        for (let t = 0; t < THETA; t++) {
            const theta = (t / THETA) * Math.PI * 2;
            const dx = Math.sin(phi) * Math.cos(theta);
            const dy = Math.cos(phi);
            const dz = Math.sin(phi) * Math.sin(theta);
            let crossings = 0;
            let inside = true;
            let outAt = 0;

            // Recorre el rayo para hallar dónde sale (y contar si sale más de una vez).
            for (let r = 0.05; r <= 16; r += 0.05) {
                const now = F(dx * r, cy + dy * r, cz + dz * r) < 0;

                if (now !== inside) {
                    crossings++;

                    if (!now) {
                        outAt = r;
                    }
                }

                inside = now;
            }

            crossedTwice += crossings > 1 ? 1 : 0;
            let lo = outAt - 0.05;
            let hi = outAt;

            for (let i = 0; i < 18; i++) {
                const mid = (lo + hi) / 2;

                if (F(dx * mid, cy + dy * mid, cz + dz * mid) < 0) {
                    lo = mid;
                } else {
                    hi = mid;
                }
            }

            radii[p * THETA + t] = (lo + hi) / 2;
        }
    }

    // En centésimas de mm, como diferencia con el de arriba (la primera fila, con el de al lado): números chicos.
    const units = Array.from(radii, (r) => Math.round(r * 100));
    const deltas = units.map((value, i) => value - (i < THETA ? (i === 0 ? 0 : units[i - 1]) : units[i - THETA]));
    teeth[key] = { c: [0, Math.round(cy * 100) / 100, Math.round(cz * 100) / 100], j: spec.cej, d: deltas.join(',') };
}

const header = `/**
 * Los dientes del 3D, armados por resources/teeth/build.mjs con la anatomía de cada pieza (no editar a mano).
 * Por pieza: el centro (c), cuánto sube el cuello por proximal (j) y la distancia a la superficie en centésimas de mm
 * (d), fila por fila de ángulos, como diferencia con la fila de arriba.
 */
`;
const out = new URL('../../public/js/mouth-3d-teeth.js', import.meta.url);
writeFileSync(out, `${header}export const GRID = { theta: ${THETA}, phi: [${phis.map((a) => a.toFixed(5)).join(', ')}] };\n\nexport const TEETH = ${JSON.stringify(teeth, null, 0).replaceAll('},"', '},\n"')};\n`);
console.log(`Listo: ${Object.keys(teeth).length} piezas. Rayos que cruzan dos veces: ${crossedTwice}.`);
