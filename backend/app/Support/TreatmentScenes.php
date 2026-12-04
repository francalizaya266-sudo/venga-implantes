<?php

namespace App\Support;

use App\Models\Treatment;
use App\Models\TreatmentPlanItem;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Los dibujos del paso a paso que se le muestra al paciente: una muela de abajo (la 36) con sus vecinas, hecha con
 * las mismas formas del odontograma (ToothDrawing). Cada tratamiento tiene un dibujo por paso; lo que se hace en ese
 * paso va en el azul de la clínica y la caries en marrón, como la ve el paciente en el espejo.
 *
 * Las piezas de abajo se dibujan volteadas (scale(1, -1)): la cara que muerde queda arriba, en y = 0, la encía
 * alrededor de y = 26 y el hueso desde y = 30 hacia abajo.
 */
final class TreatmentScenes
{
    private const BLUE = '#1e4f91';

    private const DECAY = '#8a5a3c';

    /** Los tratamientos que tienen dibujo por paso (los demás se explican solo con texto). */
    public const KINDS = ['implant', 'root_canal', 'extraction', 'filling', 'crown', 'cleaning'];

    /**
     * El paso que muestra cómo queda el tratamiento terminado, para comparar opciones: el implante con su corona,
     * la corona cementada, el diente sellado y reconstruido.
     */
    private const FINISHED = ['implant' => 6, 'root_canal' => 4, 'extraction' => 3, 'filling' => 3, 'crown' => 4, 'cleaning' => 3];

    public static function has(string $kind): bool
    {
        return in_array($kind, self::KINDS, true);
    }

    /** El paso (desde 1) con el tratamiento ya terminado. */
    public static function finishedStep(string $kind): int
    {
        return self::FINISHED[$kind] ?? 1;
    }

    /**
     * Cómo queda un procedimiento terminado, para comparar las opciones de un presupuesto lado a lado. El puente
     * y la prótesis no tienen paso a paso, pero sí su dibujo: sin él, el puente saldría como una corona suelta.
     * Null si no tiene dibujo.
     */
    public static function finished(TreatmentPlanItem $item): ?HtmlString
    {
        /** @var Treatment|null $treatment */
        $treatment = $item->treatment;
        $name = Str::lower(Str::ascii($item->description.' '.$treatment?->name));

        $content = match (true) {
            // Lo que va sobre implantes se ve como el implante.
            Str::contains($name, 'implant') => null,
            Str::contains($name, ['puente', 'protesis fija']) => self::bridge(),
            Str::contains($name, ['protesis total', 'dentadura completa']) => self::denture(total: true),
            Str::contains($name, ['protesis', 'dentadura']) => self::denture(total: false),
            default => null,
        };

        if ($content !== null) {
            return self::wrap($content, wide: true);
        }

        $kind = TreatmentSteps::kindOf($item);

        return $kind !== null && self::has($kind) ? self::svg($kind, self::finishedStep($kind)) : null;
    }

    /** El dibujo del paso (desde 1) de un tratamiento, o null si ese tratamiento no tiene dibujos. */
    public static function svg(string $kind, int $step): ?HtmlString
    {
        $content = match ($kind) {
            'implant' => self::implant($step),
            'root_canal' => self::rootCanal($step),
            'extraction' => self::extraction($step),
            'filling' => self::filling($step),
            'crown' => self::crown($step),
            'cleaning' => self::cleaning($step),
            default => null,
        };

        if ($content === null) {
            return null;
        }

        return self::wrap($content, wide: ! in_array($kind, ['root_canal', 'filling', 'crown'], true));
    }

    /** El dibujo de una sola pieza (endodoncia, curación, corona) o de la pieza con sus vecinas. */
    private static function wrap(string $content, bool $wide): HtmlString
    {
        $box = $wide ? '-64 -14 128 92' : '-30 -12 60 84';

        return new HtmlString('<svg viewBox="'.$box.'" role="img" aria-hidden="true" class="scene">'.$content.'</svg>');
    }

    /** Implante en seis pasos: evaluación, colocación, el hueso lo abraza, pilar, corona y controles. */
    private static function implant(int $step): string
    {
        $molar = ToothDrawing::shape(36);
        $parts = [self::bone(), self::roots(35, -38), self::roots(37, 40)];
        $parts[] = $step === 1
            ? self::flip(0, '<path d="'.$molar['implant'].'" fill="#dbeafe" fill-opacity=".55" stroke="'.self::BLUE.'" stroke-width="1" stroke-dasharray="2.6 2"/><path d="'.$molar['crown'].'" fill="none" stroke="'.self::BLUE.'" stroke-opacity=".5" stroke-width=".9" stroke-dasharray="2.6 2"/>')
            : self::implantBody($molar, $step === 2);
        $parts[] = match ($step) {
            2 => self::gum(gap: true).'<rect x="-7.5" y="18.5" width="15" height="6.5" rx="2.4" fill="#d5dce6" stroke="#526076" stroke-width="1"/>',
            3 => '<path d="M -64,22 H -16 Q 0,16 16,22 H 64 V 32 H -64 Z" fill="#f3b4b6"/>',
            default => self::gum(),
        };

        if ($step >= 4) {
            $parts[] = '<path d="M -8.5,26 L -5.6,8.5 Q 0,6.5 5.6,8.5 L 8.5,26 Z" fill="#c3ccd9" stroke="'.($step === 4 ? self::BLUE : '#526076').'" stroke-width="'.($step === 4 ? '1.4' : '1').'"/>';
        }

        $parts[] = self::crownOf(35, -38).self::crownOf(37, 40);

        if ($step >= 5) {
            $parts[] = self::flip(0, '<path d="'.$molar['crown'].'" fill="#fff" stroke="'.self::BLUE.'" stroke-width="'.($step === 5 ? '1.6' : '1').'"/>');
        }

        $parts[] = match ($step) {
            3 => self::clock(0, 3),
            6 => self::check(17, -4),
            default => '',
        };

        return implode('', $parts);
    }

    /** Endodoncia en cuatro pasos: el nervio dañado, la limpieza de los conductos, el sellado y la reconstrucción. */
    private static function rootCanal(int $step): string
    {
        $molar = ToothDrawing::shape(36);
        $canalColor = match ($step) {
            1 => '#e0565b',
            2 => '#ffffff',
            default => '#e9967a',
        };
        $canals = collect($molar['canals'])
            ->map(fn (array $c) => sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>', ToothDrawing::points($c), $canalColor))
            ->implode('');
        $outline = $step === 2
            ? collect($molar['canals'])->map(fn (array $c) => sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="3.6" stroke-linecap="round" stroke-linejoin="round" stroke-opacity=".55"/>', ToothDrawing::points($c), self::BLUE))->implode('')
            : '';

        $crownStroke = $step === 4 ? self::BLUE : '#7d8ca3';

        return self::bone(-30, 60).self::gum(-30, 60)
            .self::flip(0, '<path d="'.$molar['roots'].'" fill="#fffdf7" stroke="#cdbd9c" stroke-width=".9"/>'
                .'<path d="'.$molar['crown'].'" fill="#fff" stroke="'.$crownStroke.'" stroke-width="'.($step === 4 ? '1.6' : '1').'"/>'.$outline.$canals)
            .'<ellipse cx="0" cy="19" rx="6.5" ry="4.2" fill="'.$canalColor.'" stroke="'.($step === 2 ? self::BLUE : 'none').'" stroke-opacity=".55"/>'
            .($step === 1 ? self::decay(5, 6, 5) : '')
            .($step === 4 ? self::check(15, -6) : '');
    }

    /** Extracción en cuatro pasos: la pieza dañada, el retiro, la cicatrización y cómo reponerla después. */
    private static function extraction(int $step): string
    {
        $molar = ToothDrawing::shape(36);
        $parts = [self::bone(), self::roots(35, -38), self::roots(37, 40)];
        $parts[] = match ($step) {
            1 => self::flip(0, '<path d="'.$molar['roots'].'" fill="#fffdf7" stroke="#cdbd9c" stroke-width=".9"/><path d="'.$molar['crown'].'" fill="#f4efe6" stroke="#7d8ca3" stroke-width="1"/>'),
            2 => self::flip(0, '<path d="'.$molar['roots'].'" fill="none" stroke="#cdbd9c" stroke-width=".8" stroke-dasharray="2 2"/>'),
            4 => self::flip(0, '<path d="'.$molar['implant'].'" fill="#dbeafe" fill-opacity=".5" stroke="'.self::BLUE.'" stroke-width="1" stroke-dasharray="2.6 2"/>'),
            default => '',
        };
        $parts[] = $step === 3 ? '<path d="M -64,22 H -14 Q 0,30 14,22 H 64 V 32 H -64 Z" fill="#f3b4b6"/>' : self::gum(gap: $step === 2);
        $parts[] = self::crownOf(35, -38).self::crownOf(37, 40);
        $parts[] = match ($step) {
            1 => self::decay(-4, 4, 7).self::decay(6, 9, 4),
            2 => '<g transform="translate(0,-16)">'.self::flip(0, '<path d="'.$molar['roots'].'" fill="#fffdf7" stroke="#cdbd9c" stroke-width=".9"/><path d="'.$molar['crown'].'" fill="#f4efe6" stroke="'.self::BLUE.'" stroke-width="1.3"/>').'</g><path d="M 24,4 V -10 M 20,-6 L 24,-10 L 28,-6" fill="none" stroke="'.self::BLUE.'" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>',
            3 => self::clock(0, 12),
            4 => self::flip(0, '<path d="'.$molar['crown'].'" fill="none" stroke="'.self::BLUE.'" stroke-opacity=".6" stroke-width="1" stroke-dasharray="2.6 2"/>'),
            default => '',
        };

        return implode('', $parts);
    }

    /** Curación con resina en tres pasos: la caries, el diente limpio y la resina del color del diente. */
    private static function filling(int $step): string
    {
        $molar = ToothDrawing::shape(36);
        $tooth = self::bone(-30, 60).self::gum(-30, 60)
            .self::flip(0, '<path d="'.$molar['roots'].'" fill="#fffdf7" stroke="#cdbd9c" stroke-width=".9"/><path d="'.$molar['crown'].'" fill="#fff" stroke="#7d8ca3" stroke-width="1"/>');

        return $tooth.match ($step) {
            1 => self::decay(2, 4.5, 5.5),
            2 => '<path d="M -4,1.2 Q -3.5,9 2,9.5 Q 7.5,9 8,1.2" fill="#fbf4e8" stroke="#a08c6a" stroke-width="1"/>',
            default => '<path d="M -4,1.2 Q -3.5,9 2,9.5 Q 7.5,9 8,1.2" fill="#fffaf0" stroke="'.self::BLUE.'" stroke-width="1.3"/>'.($step === 3 ? self::check(14, -6) : ''),
        };
    }

    /** Corona en cuatro pasos: el diente dañado, el diente preparado, la provisional y la definitiva. */
    private static function crown(int $step): string
    {
        $molar = ToothDrawing::shape(36);
        $base = self::bone(-30, 60).self::gum(-30, 60).self::flip(0, '<path d="'.$molar['roots'].'" fill="#fffdf7" stroke="#cdbd9c" stroke-width=".9"/>');
        $crown = $molar['crown'];

        return $base.match ($step) {
            1 => self::flip(0, '<path d="'.$crown.'" fill="#f4efe6" stroke="#7d8ca3" stroke-width="1"/>').'<path d="M -6,2 L -1,9 L -4,14" fill="none" stroke="#7d8ca3" stroke-width="1"/>'.self::decay(6, 6, 3.5),
            2 => '<g transform="translate(0,6) scale(.72)">'.self::flip(0, '<path d="'.$crown.'" fill="#fff" stroke="#7d8ca3" stroke-width="1.2"/>').'</g>'.self::flip(0, '<path d="'.$crown.'" fill="none" stroke="'.self::BLUE.'" stroke-width="1" stroke-dasharray="2.4 2"/>'),
            3 => self::flip(0, '<path d="'.$crown.'" fill="#eef1f5" stroke="#94a3b8" stroke-width="1" stroke-dasharray="3 1.6"/>'),
            default => self::flip(0, '<path d="'.$crown.'" fill="#fff" stroke="'.self::BLUE.'" stroke-width="1.6"/>').self::check(15, -6),
        };
    }

    /** Limpieza en tres pasos: el sarro junto a la encía, los dientes limpios y pulidos, y el cuidado en casa. */
    private static function cleaning(int $step): string
    {
        $parts = [self::bone(), self::roots(35, -38), self::roots(36, 0), self::roots(37, 40), self::gum(), self::crownOf(35, -38), self::crownOf(36, 0), self::crownOf(37, 40)];

        if ($step === 1) {
            foreach ([-38, 0, 40] as $x) {
                $parts[] = sprintf('<path d="M %s,24 q 4,-4 8,0 q 4,-3 8,0 q 3,-2 5,1" fill="#e8d48f" stroke="#c9b25d" stroke-width=".6"/>', $x - 10);
            }
        } else {
            $parts[] = '<path d="M -30,-6 q 6,-6 12,0 M 10,-8 q 6,-6 12,0" fill="none" stroke="'.self::BLUE.'" stroke-width="1.2" stroke-linecap="round"/>';
            $parts[] = $step === 3 ? self::check(52, -6) : '';
        }

        return implode('', $parts);
    }

    /** Puente fijo: la pieza que falta, apoyada en la encía, unida a las coronas de sus vecinas. */
    private static function bridge(): string
    {
        $connectors = '<rect x="-29" y="8" width="14" height="9" rx="2" fill="#dbe6f5" stroke="'.self::BLUE.'" stroke-width="1.2"/>'
            .'<rect x="14" y="8" width="13" height="9" rx="2" fill="#dbe6f5" stroke="'.self::BLUE.'" stroke-width="1.2"/>';

        return self::bone().self::roots(35, -38).self::roots(37, 40).self::gum().$connectors
            .self::newCrown(35, -38).self::newCrown(36, 0).self::newCrown(37, 40)
            .self::check(52, -6);
    }

    /**
     * Prótesis removible: la pieza que falta, sobre su base rosada, con los ganchos que la sujetan a las vecinas.
     * La total lleva todas las piezas sobre la base.
     */
    private static function denture(bool $total): string
    {
        $base = '#ef9ba6';

        if ($total) {
            return self::bone().self::gum()
                .self::newCrown(35, -38).self::newCrown(36, 0).self::newCrown(37, 40)
                .'<path d="M -60,30 V 21 Q -49,16 -38,20 Q -19,15 0,19 Q 20,15 40,20 Q 51,16 60,21 V 30 Q 0,34 -60,30 Z" fill="'.$base.'" stroke="'.self::BLUE.'" stroke-width="1.1"/>'
                .self::check(52, -6);
        }

        return self::bone().self::roots(35, -38).self::roots(37, 40).self::gum()
            .self::crownOf(35, -38).self::crownOf(37, 40).self::newCrown(36, 0)
            .'<path d="M -21,30 V 22 Q -21,18 -15,19 Q 0,16 15,19 Q 21,18 21,22 V 30 Q 0,33 -21,30 Z" fill="'.$base.'" stroke="'.self::BLUE.'" stroke-width="1.1"/>'
            .'<path d="M -20,21 C -26,14 -42,13 -51,18 M 20,21 C 27,14 46,13 57,18" fill="none" stroke="'.self::BLUE.'" stroke-width="1.4" stroke-linecap="round"/>'
            .self::check(52, -6);
    }

    /** Una corona nueva (de puente o de prótesis): en el azul de la clínica. */
    private static function newCrown(int $tooth, float $x): string
    {
        return self::flip($x, '<path d="'.ToothDrawing::shape($tooth)['crown'].'" fill="#fff" stroke="'.self::BLUE.'" stroke-width="1.6"/>');
    }

    /** El implante con sus roscas; en la colocación, con la tapa de cicatrización. */
    private static function implantBody(array $molar, bool $placing): string
    {
        $threads = collect($molar['threads'])
            ->map(fn (array $t) => sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#526076" stroke-width="1.1" stroke-linecap="round"/>', $t[0], $t[1], $t[2], $t[3]))
            ->implode('');

        return self::flip(0, '<path d="'.$molar['implant'].'" fill="#a3afc0" stroke="'.($placing ? self::BLUE : '#526076').'" stroke-width="'.($placing ? '1.4' : '1').'"/>'.$threads);
    }

    private static function bone(float $x = -64, float $width = 128): string
    {
        return sprintf('<path d="M %1$s,30 h %2$s V 78 H %1$s Z" fill="#f6ecd8"/><path d="M %1$s,30 h %2$s" stroke="#e2d2b0" stroke-width="1"/>', $x, $width);
    }

    /** La encía; con un hueco al medio cuando la pieza del centro no está o se está colocando algo. */
    private static function gum(float $x = -64, float $width = 128, bool $gap = false): string
    {
        $end = $x + $width;

        return $gap
            ? sprintf('<path d="M %1$s,22 H -13 Q -10,22 -10,26 V 32 H %1$s Z" fill="#f3b4b6"/><path d="M %2$s,22 H 13 Q 10,22 10,26 V 32 H %2$s Z" fill="#f3b4b6"/>', $x, $end)
            : sprintf('<path d="M %1$s,22 H %2$s V 32 H %1$s Z" fill="#f3b4b6"/>', $x, $end);
    }

    private static function roots(int $tooth, float $x): string
    {
        return self::flip($x, '<path d="'.ToothDrawing::shape($tooth)['roots'].'" fill="#fffdf7" fill-opacity=".85" stroke="#cdbd9c" stroke-width=".9"/>');
    }

    private static function crownOf(int $tooth, float $x): string
    {
        return self::flip($x, '<path d="'.ToothDrawing::shape($tooth)['crown'].'" fill="#fff" stroke="#7d8ca3" stroke-width="1"/>');
    }

    /** Una pieza de abajo en su lugar: volteada para que muerda hacia arriba. */
    private static function flip(float $x, string $content): string
    {
        return '<g transform="translate('.$x.',0) scale(1,-1)">'.$content.'</g>';
    }

    private static function decay(float $x, float $y, float $r): string
    {
        return sprintf('<circle cx="%s" cy="%s" r="%s" fill="%s" fill-opacity=".85"/>', $x, $y, $r, self::DECAY);
    }

    /** Un reloj: hay que esperar (el hueso abraza el implante, la encía cierra). */
    private static function clock(float $x, float $y): string
    {
        return '<g transform="translate('.$x.','.$y.')"><circle r="7.5" fill="#fef3c7" stroke="#b45309" stroke-width="1.2"/><path d="M 0,-4 V 0 L 3,2" fill="none" stroke="#b45309" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></g>';
    }

    /** Listo: el paso termina bien. */
    private static function check(float $x, float $y): string
    {
        return '<g transform="translate('.$x.','.$y.')"><circle r="6.5" fill="#15803d"/><path d="M -3,0 L -0.8,2.4 L 3.2,-2.2" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></g>';
    }
}
