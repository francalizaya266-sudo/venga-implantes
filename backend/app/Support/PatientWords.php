<?php

namespace App\Support;

/**
 * Cada hallazgo del odontograma dicho como lo entiende el paciente: qué tiene, qué pasa si se deja y qué se le va a
 * hacer. Sin siglas ni nombres de caras ("mesial", "oclusal"): en "Mostrar al paciente" el doctor lo explica con
 * esto delante. Los textos los revisa el doctor; si quiere decirlo de otra forma, se cambian aquí.
 */
final class PatientWords
{
    /** @var array<string, array{0: string, 1: string, 2: string}> Hallazgo (o hallazgo.sigla) => [qué tiene, si no se trata, qué haremos]. */
    private const FINDINGS = [
        'caries.MB' => ['Una mancha blanca en el esmalte: es el primer aviso de una caries.', 'Puede convertirse en una caries.', 'Se cuida con flúor y una buena limpieza. Muchas veces no hace falta rellenar.'],
        'caries.CE' => ['Una caries pequeña, solo en la capa de afuera del diente.', 'Avanza hacia adentro y empieza a doler con lo frío o lo dulce.', 'Limpiamos la caries y rellenamos con resina del color del diente, en una sola cita.'],
        'caries.CD' => ['Una caries que ya pasó la capa de afuera y llegó a la de adentro.', 'Llega al nervio: ahí duele y hace falta una endodoncia.', 'Limpiamos la caries y rellenamos con resina del color del diente.'],
        'caries.CDP' => ['Una caries profunda que ya llegó al nervio del diente.', 'Se infecta: puede doler mucho, hincharse y perderse el diente.', 'Tratamos el nervio con una endodoncia y después reconstruimos el diente.'],
        'caries' => ['Una caries en este diente.', 'Avanza hacia adentro y puede llegar al nervio.', 'Limpiamos la caries y rellenamos el diente.'],
        'remanente_radicular' => ['Quedó solo la raíz del diente, sin la parte de arriba.', 'Una raíz sola puede infectarse y dañar el hueso.', 'Retiramos la raíz. Después se puede reponer el diente con un implante.'],
        'extraccion_indicada' => ['Este diente ya no se puede salvar.', 'Puede causar dolor e infección en el hueso.', 'Lo retiramos con anestesia local. Después se puede reponer con un implante.'],
        'fractura' => ['El diente está roto o rajado.', 'La rajadura puede crecer, partir el diente o dejar pasar bacterias al nervio.', 'Según cuánto se rompió, lo reparamos con resina o lo protegemos con una corona.'],
        'restauracion' => ['Un relleno antiguo que ya está gastado o filtrando.', 'Por debajo puede formarse caries sin que se note.', 'Retiramos el relleno viejo y colocamos uno nuevo.'],
        'restauracion_temporal' => ['Un relleno provisional, que no es para siempre.', 'Se gasta, puede caerse y por ahí entra la caries.', 'Lo cambiamos por un relleno definitivo.'],
        'corona' => ['Una corona (funda) floja, rota o que ya no ajusta bien.', 'Por debajo pueden entrar bacterias y dañar el diente.', 'La cambiamos por una corona nueva.'],
        'corona_temporal' => ['Una corona provisional.', 'Se gasta: no está hecha para durar.', 'La cambiamos por la corona definitiva.'],
        'tratamiento_pulpar' => ['Una endodoncia antigua que no quedó bien sellada.', 'Puede volver a infectarse.', 'Volvemos a limpiar y sellar los conductos.'],
        'implante' => ['El implante necesita atención.', 'La encía alrededor puede inflamarse.', 'Lo revisamos y le explicamos qué conviene hacer.'],
        'movilidad' => ['El diente se mueve más de lo normal.', 'Puede aflojarse más y perderse.', 'Buscamos la causa, casi siempre en la encía o el hueso, y la tratamos.'],
        'ausente' => ['Aquí falta un diente.', 'Con el tiempo, los dientes de al lado se inclinan hacia el espacio y el hueso se va perdiendo.', 'Se puede reponer con un implante, un puente o una prótesis.'],
        'superficie_desgastada' => ['La superficie del diente está gastada.', 'Puede dar sensibilidad y seguir gastándose.', 'La protegemos. Si aprieta los dientes de noche, con una placa.'],
        'defecto_esmalte' => ['El esmalte de este diente se formó más débil o con manchas.', 'Le salen caries con más facilidad.', 'Lo protegemos con flúor, un sellante o resina.'],
        'fosas_fisuras' => ['Surcos profundos en la muela, donde se queda la comida.', 'Ahí empiezan las caries con facilidad.', 'Los sellamos con un sellante, sin anestesia.'],
        'protesis_fija' => ['El puente está gastado o no ajusta bien.', 'Puede lastimar la encía y dejar entrar caries.', 'Lo ajustamos o hacemos uno nuevo.'],
        'protesis_removible' => ['La prótesis está gastada o no ajusta bien.', 'Puede lastimar la encía y dificultar comer.', 'La ajustamos o hacemos una nueva.'],
        'protesis_total' => ['La dentadura está gastada o no ajusta bien.', 'Puede lastimar la encía y dificultar comer.', 'La ajustamos o hacemos una nueva.'],
        'impactacion' => ['Un diente que quedó atrapado dentro del hueso, sin salir.', 'Puede empujar a los dientes vecinos o infectarse.', 'Le decimos si conviene retirarlo.'],
    ];

    /** @var array<string, string> Lo que ya está tratado (en azul), en pocas palabras. */
    private const TREATED = [
        'restauracion' => 'Un relleno en buen estado.',
        'sellante' => 'Un sellante que protege sus surcos.',
        'tratamiento_pulpar' => 'Una endodoncia bien sellada.',
        'corona' => 'Una corona (funda) en buen estado.',
        'implante' => 'Un implante en buen estado.',
        'ausente' => 'Aquí falta un diente.',
        'erupcion' => 'Un diente que está saliendo.',
        'protesis_fija' => 'Un puente en buen estado.',
        'protesis_removible' => 'Una prótesis removible en buen estado.',
        'protesis_total' => 'Una dentadura en buen estado.',
        'ortodoncia_fija' => 'Brackets para ordenar sus dientes.',
        'ortodoncia_removible' => 'Un aparato removible para ordenar sus dientes.',
        'edentulo_total' => 'Aquí faltan todos los dientes.',
    ];

    /** Lo que ya está tratado o en buen estado, dicho en pocas palabras: "Un relleno en buen estado." */
    public static function treated(string $code, string $name): string
    {
        return self::TREATED[$code] ?? $name.'.';
    }

    /**
     * El hallazgo dicho en palabras del paciente: qué tiene, qué pasa si no se trata y qué haremos.
     *
     * @return array{what: string, risk: string|null, fix: string}
     */
    public static function finding(string $code, ?string $abbreviation, string $name): array
    {
        $words = self::FINDINGS[$code.'.'.$abbreviation] ?? self::FINDINGS[$code] ?? null;

        if ($words === null) {
            return ['what' => $name.'.', 'risk' => null, 'fix' => 'El doctor le explica qué conviene hacer.'];
        }

        return ['what' => $words[0], 'risk' => $words[1], 'fix' => $words[2]];
    }

    /** Dónde está la pieza, como lo dice el paciente: "Muela de abajo, lado izquierdo". */
    public static function place(int $tooth): string
    {
        $primary = Teeth::quadrant($tooth) >= 5 ? ' de leche' : '';
        $kind = match (true) {
            $tooth % 10 <= 2 => "Diente{$primary} de adelante",
            $tooth % 10 === 3 => "Colmillo{$primary}",
            default => "Muela{$primary}",
        };
        $arch = Teeth::isUpper($tooth) ? 'de arriba' : 'de abajo';
        $side = Teeth::isPatientRight($tooth) ? 'lado derecho' : 'lado izquierdo';

        return "{$kind} {$arch}, {$side}";
    }

    /**
     * Las piezas de un tratamiento para el paciente: "Pieza 36: muela de abajo, lado izquierdo" o "Piezas 17 y 26".
     * Lo anotado que no es una pieza (una zona, "superior") va tal cual; null si no se anotó nada.
     *
     * @param  iterable<mixed>  $teeth
     */
    public static function teeth(iterable $teeth): ?string
    {
        $teeth = collect($teeth)->map(fn (mixed $tooth) => trim((string) $tooth))->filter()->unique()->values();

        if ($teeth->count() === 1) {
            $tooth = $teeth->first();

            return Teeth::nameOf($tooth) ? "Pieza {$tooth}: ".lcfirst(self::place((int) $tooth)) : $tooth;
        }

        return $teeth->isEmpty() ? null : 'Piezas '.$teeth->slice(0, -1)->implode(', ').' y '.$teeth->last();
    }
}
