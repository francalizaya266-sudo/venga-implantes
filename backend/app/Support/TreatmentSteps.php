<?php

namespace App\Support;

use App\Enums\TreatmentKind;
use App\Models\Consultation;
use App\Models\Treatment;
use App\Models\TreatmentPlanItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * El paso a paso de cada tratamiento, como se le explica al paciente: pocas palabras, sin siglas y sin prometer lo
 * que depende de cada caso. Lo usan "Mostrar al paciente" y la vista en 3D. Los textos los revisa el doctor; si
 * quiere decirlo de otra forma, se cambian aquí.
 */
final class TreatmentSteps
{
    /** @var array<string, list<array{0: string, 1: string}>> Tratamiento => [título del paso, qué se hace]. */
    private const STEPS = [
        'implant' => [
            ['Evaluación', 'Revisamos su encía y su hueso con una tomografía para elegir el implante a su medida.'],
            ['Colocación del implante', 'Con anestesia local, colocamos el implante de titanio dentro del hueso. Es una cirugía corta.'],
            ['El hueso lo abraza', 'Esperamos de 2 a 6 meses, según cada caso, mientras el hueso se une al implante.'],
            ['Pilar', 'Se une al implante la pieza que va a sostener el diente nuevo.'],
            ['Corona', 'Se coloca la corona definitiva, del color de sus otros dientes.'],
            ['Controles', 'Lo revisamos cada año. Con buena limpieza, un implante dura muchos años.'],
        ],
        'root_canal' => [
            ['El nervio dañado', 'Con anestesia local, abrimos el diente y retiramos el nervio enfermo.'],
            ['Limpieza de los conductos', 'Limpiamos y desinfectamos por dentro cada raíz.'],
            ['Sellado', 'Rellenamos los conductos para que no vuelvan a entrar bacterias.'],
            ['Reconstrucción', 'Reconstruimos el diente con resina o con una corona para que vuelva a morder bien.'],
        ],
        'extraction' => [
            ['El diente dañado', 'Este diente ya no se puede salvar. Dormimos la zona con anestesia local.'],
            ['Retiro', 'Retiramos el diente o la raíz con cuidado.'],
            ['Cicatrización', 'La encía cierra en una o dos semanas. Le damos las indicaciones para esos días.'],
            ['Reponer el espacio', 'Cuando cicatrice, vemos cómo reponer el diente: implante, puente o prótesis.'],
        ],
        'filling' => [
            ['Retirar la caries', 'Quitamos la parte dañada del diente, con anestesia si hace falta.'],
            ['Rellenar', 'Rellenamos con resina del mismo color de su diente.'],
            ['Pulir', 'Pulimos y revisamos que muerda bien. Sale en la misma cita.'],
        ],
        'crown' => [
            ['El diente debilitado', 'El diente está muy rellenado o tratado y necesita una protección completa.'],
            ['Preparar y tomar la medida', 'Con anestesia local, damos forma al diente y tomamos la medida para su corona.'],
            ['Corona provisional', 'Mientras se hace la definitiva, lleva una corona provisional.'],
            ['Corona definitiva', 'Cementamos la corona definitiva, del color de sus dientes, y revisamos la mordida.'],
        ],
        'cleaning' => [
            ['Retirar el sarro', 'Quitamos el sarro de encima y de debajo de la encía.'],
            ['Pulir', 'Pulimos los dientes para que la placa se pegue menos.'],
            ['Cuidado en casa', 'Le enseñamos a cepillarse y a usar hilo dental. Se repite cada 6 meses.'],
        ],
        'whitening' => [
            ['Limpieza previa', 'Revisamos y limpiamos sus dientes antes de aclararlos.'],
            ['Aplicación del gel', 'Aplicamos el gel blanqueador protegiendo la encía.'],
            ['Cuidados', 'Por 48 horas evite café, té, vino y cigarro, para que el color dure.'],
        ],
        'orthodontics' => [
            ['Estudio', 'Con fotos, radiografías y modelos planeamos cómo se moverán sus dientes.'],
            ['Colocación', 'Pegamos los brackets y el arco que guía el movimiento.'],
            ['Controles', 'Cada mes ajustamos el arco y vemos cómo avanza.'],
            ['Retención', 'Al terminar, un retenedor mantiene los dientes en su lugar.'],
        ],
    ];

    /** @var list<string> Palabras del nombre que dicen que es una corona o un puente (no son un TreatmentKind). */
    private const CROWN_WORDS = ['corona', 'puente', 'funda', 'incrustac', 'carilla'];

    /** Qué paso a paso le toca a un procedimiento del plan, por su tratamiento o su nombre; null si no tiene. */
    public static function kindOf(TreatmentPlanItem $item): ?string
    {
        /** @var Treatment|null $treatment */
        $treatment = $item->treatment;
        $treatment ??= new Treatment(['name' => $item->description]);
        $name = Str::lower(Str::ascii((string) $treatment->name));

        foreach (self::CROWN_WORDS as $word) {
            if (str_contains($name, $word)) {
                return 'crown';
            }
        }

        $kind = TreatmentKind::for($treatment)->value;

        return array_key_exists($kind, self::STEPS) ? $kind : null;
    }

    /**
     * Los pasos de un tratamiento.
     *
     * @return list<array{title: string, text: string}>
     */
    public static function for(string $kind): array
    {
        return array_map(fn (array $step) => ['title' => $step[0], 'text' => $step[1]], self::STEPS[$kind] ?? []);
    }

    /**
     * En qué paso va el paciente (desde 1): los anteriores ya están hechos. Sale de las sesiones hechas del
     * procedimiento. En un implante de tres sesiones (cirugía, pilar y corona), entre la cirugía y el pilar toca
     * esperar a que el hueso lo abrace; si se le muestra durante la sesión ($duringVisit), el paso es el de hoy.
     */
    public static function currentStep(string $kind, TreatmentPlanItem $item, bool $duringVisit = false): int
    {
        $total = count(self::STEPS[$kind] ?? []);

        // Terminado: todos los pasos hechos.
        if (! $item->isOpen()) {
            return $total;
        }

        $done = (int) $item->sessions_done;

        if ($kind === 'implant') {
            return match (true) {
                $done <= 0 => 2,
                $done === 1 => $duringVisit ? 4 : 3,
                $done < (int) $item->sessions_planned => 5,
                default => 6,
            };
        }

        if ($done <= 0) {
            return 1;
        }

        return min($total, 1 + (int) ceil($done * ($total - 1) / max(1, (int) $item->sessions_planned)));
    }

    /**
     * El paso a paso de cada tratamiento del plan, como se le muestra al paciente. Los procedimientos iguales van
     * juntos (una "Curación con resina" en tres piezas es un solo paso a paso) y los que no tienen paso a paso no
     * salen. Si se muestra durante la atención ($visit abierta), lo que se trabaja en ella es "hoy".
     *
     * @param  Collection<int, TreatmentPlanItem>  $items
     * @return list<array{kind: string, title: string, where: string|null, teeth: list<int>, steps: list<array{title: string, text: string}>, current: int, done: bool, badge: string}>
     */
    public static function journeys(Collection $items, ?Consultation $visit = null): array
    {
        $todayIds = $visit && $visit->closed_at === null ? $visit->planItems()->pluck('treatment_plan_items.id')->all() : [];

        return $items
            ->map(fn (TreatmentPlanItem $item) => ['item' => $item, 'kind' => self::kindOf($item)])
            ->filter(fn (array $row) => $row['kind'] !== null)
            ->groupBy(fn (array $row) => $row['kind'].'|'.Str::lower($row['item']->description))
            ->map(fn (Collection $rows) => self::journey($rows->first()['kind'], $rows->pluck('item'), $todayIds))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, TreatmentPlanItem>  $items
     * @param  list<int>  $todayIds
     * @return array{kind: string, title: string, where: string|null, teeth: list<int>, steps: list<array{title: string, text: string}>, current: int, done: bool, badge: string}
     */
    private static function journey(string $kind, Collection $items, array $todayIds): array
    {
        $steps = self::for($kind);
        $open = $items->filter(fn (TreatmentPlanItem $item) => $item->isOpen());
        $today = $open->contains(fn (TreatmentPlanItem $item) => in_array($item->getKey(), $todayIds, true));
        $current = $open->isEmpty()
            ? count($steps)
            : (int) $open->min(fn (TreatmentPlanItem $item) => self::currentStep($kind, $item, in_array($item->getKey(), $todayIds, true)));

        return [
            'kind' => $kind,
            'title' => $items->first()->description,
            'where' => PatientWords::teeth($items->pluck('tooth')),
            // Las piezas FDI del procedimiento, para abrirlo en 3D en la pieza que es.
            'teeth' => $items->pluck('tooth')->map(fn (mixed $tooth) => trim((string) $tooth))->filter(fn (string $tooth) => Teeth::nameOf($tooth) !== null)->map(fn (string $tooth) => (int) $tooth)->unique()->values()->all(),
            'steps' => $steps,
            'current' => $current,
            'done' => $open->isEmpty(),
            // En la espera del implante el paciente ya está en ese paso; en los demás, el paso es lo que viene.
            'badge' => match (true) {
                $today => 'Hoy',
                $kind === 'implant' && $current === 3 => 'Usted está aquí',
                default => 'Lo que sigue',
            },
        ];
    }
}
