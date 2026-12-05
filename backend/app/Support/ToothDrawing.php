<?php

namespace App\Support;

/**
 * El dibujo de cada pieza para el odontograma: corona y raíces como son, vistas por vestibular, sacadas de su
 * anatomía en 3D (ToothOutlines, que arma resources/teeth/drawing.mjs), con los conductos, el implante y sus roscas.
 *
 * Las medidas son de una pieza superior con el borde oclusal en y = 0, la corona hacia abajo hasta ahí y las
 * raíces hacia arriba (y negativa). La cara mesial queda a la derecha (x positiva). El dibujo voltea la pieza
 * inferior y refleja la mitad izquierda del paciente, para que mesial mire siempre a la línea media.
 */
final class ToothDrawing
{
    /**
     * El dibujo de la pieza, en el marco descrito arriba. front son las cúspides de adelante cuando las de atrás asoman
     * por encima; grooves, los surcos vestibulares; canals, un trazo por raíz (puntos x, y seguidos).
     *
     * @return array{
     *     crown: string,
     *     front: string,
     *     roots: string,
     *     palatal: string|null,
     *     grooves: list<list<float>>,
     *     canals: list<list<float>>,
     *     implant: string,
     *     threads: list<array{0: float, 1: float, 2: float, 3: float}>,
     *     halfWidth: float,
     *     crownHeight: float,
     *     height: float,
     *     anterior: bool,
     * }
     */
    public static function shape(int $tooth): array
    {
        $outline = ToothOutlines::TYPES[self::type($tooth)];
        $neck = $outline['neck'];
        $cej = -$outline['crownHeight'];
        $apex = -$outline['height'];

        return [
            'crown' => $outline['crown'],
            'front' => $outline['front'],
            'roots' => $outline['roots'],
            'palatal' => $outline['palatal'],
            'grooves' => $outline['grooves'],
            'canals' => $outline['canals'],
            'implant' => self::implant($neck, $cej, $apex),
            'threads' => self::threads($neck, $cej, $apex),
            'halfWidth' => $outline['halfWidth'],
            'crownHeight' => $outline['crownHeight'],
            'height' => $outline['height'],
            'anterior' => $outline['anterior'],
        ];
    }

    /** Lo más alto que llega una pieza de esa fila (para saber cuánto mide la fila). */
    public static function tallest(array $teeth): float
    {
        return (float) max(array_map(fn (int $tooth) => self::shape($tooth)['height'], $teeth ?: [11]));
    }

    /** Los puntos de un trazo (un conducto, un surco) como los pide polyline: "x1,y1 x2,y2 …". */
    public static function points(array $line): string
    {
        return collect($line)->chunk(2)->map(fn ($point) => $point->implode(','))->implode(' ');
    }

    /** U1 a U8 y L1 a L8 las de adulto; uA a uE y lA a lE las de leche. */
    private static function type(int $tooth): string
    {
        $upper = Teeth::isUpper($tooth);

        if (Teeth::quadrant($tooth) >= 5) {
            return ($upper ? 'u' : 'l').'ABCDE'[max(1, min($tooth % 10, 5)) - 1];
        }

        return ($upper ? 'U' : 'L').max(1, min($tooth % 10, 8));
    }

    /** Un implante: el tornillo en lugar de la raíz. */
    private static function implant(float $n, float $cej, float $apex): string
    {
        return sprintf(
            'M %1$s,%2$s L %3$s,%4$s Q 0,%5$s %6$s,%4$s L %7$s,%2$s Z',
            self::n(-$n * 0.8), self::n($cej), self::n(-$n * 0.55), self::n($apex + 10), self::n($apex + 4), self::n($n * 0.55), self::n($n * 0.8),
        );
    }

    /**
     * Las roscas del implante.
     *
     * @return list<array{0: float, 1: float, 2: float, 3: float}>
     */
    private static function threads(float $n, float $cej, float $apex): array
    {
        $threads = [];
        $top = $apex + 12;

        for ($y = $cej - 4; $y > $top; $y -= 4.5) {
            $half = $n * (0.55 + 0.25 * ($y - ($apex + 10)) / ($cej - ($apex + 10)));
            $threads[] = [round(-$half, 2), round($y + 1.2, 2), round($half, 2), round($y, 2)];
        }

        return $threads;
    }

    private static function n(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
