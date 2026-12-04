<?php

namespace App\Services\Clinical;

use App\Enums\Dentition;
use App\Enums\PlanItemStatus;
use App\Livewire\OdontogramChart;
use App\Models\Odontogram;
use App\Models\OdontogramEntry;
use App\Models\Patient;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Support\Dates;
use App\Support\PatientWords;
use App\Support\Teeth;
use App\Support\TreatmentSteps;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;

/**
 * La boca del paciente en 3D ("Ver en 3D"): cada pieza con lo que tiene según su último odontograma y, si le toca, su
 * implante paso a paso. Lo dibuja public/js/mouth-3d.js; aquí se decide qué piezas se ven y qué se dice de cada una,
 * en las palabras del paciente, como en "Mostrar al paciente".
 *
 * @phpstan-type Finding array{what: string, risk: string|null, fix: string}
 * @phpstan-type Visit array{when: string, what: string}
 * @phpstan-type Tooth array{n: int, upper: bool, primary: bool, missing: bool, surfaces: array<string, string>, marks: array<string, string>, looks: array<string, string>, crown: string|null, name: string, place: string, findings: list<Finding>, treated: list<string>, appointment: Visit|null}
 * @phpstan-type Span array{code: string, state: string, teeth: list<int>}
 * @phpstan-type Implant array{tooth: int, upper: bool, name: string, place: string, current: int|null, done: bool, badge: string|null, steps: list<array{title: string, text: string}>}
 */
final class Mouth3d
{
    /** Lo que se dibuja como un aparato o un puente sobre varias piezas. */
    private const SPANS = ['ortodoncia_fija', 'ortodoncia_removible', 'protesis_fija', 'protesis_removible', 'protesis_total'];

    /** Cómo se ve en la cara de la pieza cada hallazgo de una cara: las restauraciones de metal, grises; las demás, del color del diente. */
    private const SURFACE_LOOKS = [
        'caries' => 'caries',
        'restauracion' => 'resin',
        'restauracion_temporal' => 'temporary',
        'sellante' => 'sealant',
        'defecto_esmalte' => 'defect',
    ];

    /** Las siglas de restauración y de corona que son de metal. */
    private const METAL = ['AM', 'IM', 'CM', 'CF'];

    /** La vista en 3D del paciente; con $implantTooth abre directo el implante paso a paso en esa pieza. */
    public static function url(Patient|int $patient, ?int $implantTooth = null): string
    {
        return Filament::getPanel('admin')->route('present.mouth', array_filter(['patient' => $patient, 'implante' => $implantTooth]));
    }

    /**
     * La boca con su último odontograma, lo que se dice de cada pieza y la cita en que se le hace lo que falta.
     *
     * @return array{dentition: string, hasOdontogram: bool, teeth: list<Tooth>, spans: list<Span>, implant: Implant|null}
     */
    public function for(Patient $patient, ?int $implantTooth = null): array
    {
        $odontogram = Odontogram::query()
            ->where('patient_id', $patient->getKey())
            ->latest('id')
            ->with('entries.condition')
            ->first();
        $mouth = self::of($odontogram, appointments: self::appointments((int) $patient->getKey()));

        return [...$mouth, 'implant' => $this->implant($patient, $mouth['teeth'], $implantTooth)];
    }

    /**
     * La boca de un odontograma (la de una atención, o la versión que se mira en la historia), sin el implante paso a
     * paso: es la vista "3D" del odontograma, que se vuelve a armar con cada marca. Sin odontograma, la de un adulto
     * sana. $appointments trae, por pieza, cuándo es su cita para lo que falta (solo para "Ver en 3D").
     *
     * @param  array<int, Visit>  $appointments
     * @return array{dentition: string, hasOdontogram: bool, teeth: list<Tooth>, spans: list<Span>, implant: null}
     */
    public static function of(?Odontogram $odontogram, array $appointments = []): array
    {
        $dentition = $odontogram->dentition ?? Dentition::Permanent;
        $rows = Teeth::rows($dentition);
        /** @var Collection<int, OdontogramEntry> $entries */
        $entries = $odontogram ? $odontogram->entries : collect();
        $data = OdontogramChart::teethData($entries, [], $rows);
        $words = self::words($entries, $rows);
        $looks = self::looks($entries);
        $teeth = collect(self::shown($dentition, $data))
            ->map(fn (int $tooth) => [
                'n' => $tooth,
                'upper' => Teeth::isUpper($tooth),
                'primary' => Teeth::quadrant($tooth) >= 5,
                'missing' => $data[$tooth]['flags']['missing'] ?? false,
                'surfaces' => $data[$tooth]['surfaces'] ?? [],
                'marks' => $data[$tooth]['marks'] ?? [],
                'looks' => $looks[$tooth]['looks'] ?? [],
                'crown' => $looks[$tooth]['crown'] ?? null,
                'name' => Teeth::name($tooth),
                'place' => PatientWords::place($tooth),
                'findings' => $words[$tooth]['findings'] ?? [],
                'treated' => $words[$tooth]['treated'] ?? [],
                'appointment' => $appointments[$tooth] ?? null,
            ])
            ->values()
            ->all();

        return [
            'dentition' => $dentition->value,
            'hasOdontogram' => $odontogram !== null,
            'teeth' => $teeth,
            'spans' => self::spans($entries, $rows),
            'implant' => null,
        ];
    }

    /**
     * Por pieza, su próxima cita para lo que su plan tiene pendiente ahí: cuándo, dicho como en sus mensajes ("Mañana,
     * sábado 5 de diciembre, 11:00 a. m."), y para qué ("Endodoncia"). Si tiene dos cosas con cita, la más cercana.
     *
     * @return array<int, Visit>
     */
    private static function appointments(int $patientId): array
    {
        return collect(app(PlanByTooth::class)->for($patientId))
            ->map(fn (array $works) => collect($works)->filter(fn (array $work) => $work['appointment'] !== null)->sortBy(fn (array $work) => $work['appointment']['at']->getTimestamp())->first())
            ->filter()
            ->map(fn (array $work) => [
                'when' => Dates::relativeDay($work['appointment']['at'], withDate: true).', '.Dates::time($work['appointment']['at']),
                'what' => $work['name'],
            ])
            ->all();
    }

    /**
     * Las piezas que se ven. En la dentición mixta no caben las de leche y las de adulto en el mismo lugar: se ve la
     * de adulto en los incisivos y en el primer molar, y la de leche en el canino y en las muelas de leche, como en un
     * niño de 6 a 12 años. Si en ese lugar solo la otra tiene algo anotado, se ve esa. Los segundos y terceros molares,
     * solo si tienen algo anotado.
     *
     * @param  array<int, array{surfaces: array<string, string>, marks: array<string, string>, labels: list<mixed>, flags: array<string, bool>}>  $data
     * @return list<int>
     */
    private static function shown(Dentition $dentition, array $data): array
    {
        if ($dentition !== Dentition::Mixed) {
            return Teeth::all($dentition);
        }

        $marked = fn (int $tooth) => isset($data[$tooth]) && ($data[$tooth]['surfaces'] !== [] || $data[$tooth]['marks'] !== [] || in_array(true, $data[$tooth]['flags'], true));
        $shown = [];

        foreach (Teeth::all(Dentition::Permanent) as $adult) {
            $position = $adult % 10;
            $child = $adult + 40;
            $shown[] = match (true) {
                $position <= 2 => ! $marked($adult) && $marked($child) ? $child : $adult,
                $position <= 5 => ! $marked($child) && $marked($adult) ? $adult : $child,
                $position === 6 => $adult,
                default => $marked($adult) ? $adult : null,
            };
        }

        return array_values(array_filter($shown));
    }

    /**
     * Los puentes, las prótesis y los aparatos: lo que se dibuja sobre varias piezas, con su estado.
     *
     * @param  Collection<int, OdontogramEntry>  $entries
     * @param  list<list<int>>  $rows
     * @return list<Span>
     */
    private static function spans(Collection $entries, array $rows): array
    {
        $spans = [];

        foreach (OdontogramChart::groups($entries) as $group) {
            $first = $entries->firstWhere('id', $group['ids'][0]);

            if ($first === null || $first->to_tooth === null || ! in_array($group['code'], self::SPANS, true)) {
                continue;
            }

            $spans[] = ['code' => $group['code'], 'state' => $group['state'], 'teeth' => OdontogramChart::spanTeeth($group['tooth'], $first->to_tooth, $rows)];
        }

        return $spans;
    }

    /**
     * Cómo se ve cada pieza por dentro de lo marcado: en cada cara, si es caries, resina, amalgama, sellante, una
     * restauración temporal o un defecto del esmalte; y si la corona es de metal, de porcelana o temporal. Lo último
     * anotado manda, como en el odontograma.
     *
     * @param  Collection<int, OdontogramEntry>  $entries
     * @return array<int, array{looks: array<string, string>, crown: string|null}>
     */
    private static function looks(Collection $entries): array
    {
        $looks = [];

        foreach ($entries->sortBy('id') as $entry) {
            $code = $entry->condition->code;
            $metal = in_array($entry->abbreviation, self::METAL, true);
            $looks[$entry->tooth] ??= ['looks' => [], 'crown' => null];

            if ($entry->surface !== null && isset(self::SURFACE_LOOKS[$code])) {
                $looks[$entry->tooth]['looks'][$entry->surface] = $code === 'restauracion' && $metal ? 'amalgam' : self::SURFACE_LOOKS[$code];
            } elseif ($entry->to_tooth === null && in_array($code, ['corona', 'corona_temporal'], true)) {
                $looks[$entry->tooth]['crown'] = $code === 'corona_temporal' ? 'temporary' : ($metal ? 'metal' : 'ceramic');
            }
        }

        return $looks;
    }

    /**
     * Lo que se dice de cada pieza al tocarla: lo que hay que tratar (qué es, qué pasa si se deja y qué haremos) y lo
     * que ya está tratado. Un puente o un aparato cuenta en cada pieza que cubre.
     *
     * @param  Collection<int, OdontogramEntry>  $entries
     * @param  list<list<int>>  $rows
     * @return array<int, array{findings: list<Finding>, treated: list<string>}>
     */
    private static function words(Collection $entries, array $rows): array
    {
        $words = [];

        foreach (OdontogramChart::groups($entries) as $group) {
            $first = $entries->firstWhere('id', $group['ids'][0]);

            if ($first === null) {
                continue;
            }

            foreach (OdontogramChart::spanTeeth($group['tooth'], $first->to_tooth, $rows) as $tooth) {
                $words[$tooth] ??= ['findings' => [], 'treated' => []];

                if ($group['state'] === 'bad') {
                    $words[$tooth]['findings'][] = PatientWords::finding($group['code'], $group['abbreviation'], $group['name']);
                } else {
                    $words[$tooth]['treated'][] = PatientWords::treated($group['code'], $group['name']);
                }
            }
        }

        return array_map(fn (array $tooth) => [
            'findings' => array_values(array_unique($tooth['findings'], SORT_REGULAR)),
            'treated' => array_values(array_unique($tooth['treated'])),
        ], $words);
    }

    /**
     * El implante paso a paso: el del plan en curso (con el paso en que va), si no el que ya tiene colocado, y si no,
     * el lugar de una pieza que falta, para explicarle cómo se repone. Null si nada de eso.
     *
     * @param  list<Tooth>  $teeth
     * @return Implant|null
     */
    private function implant(Patient $patient, array $teeth, ?int $preferred): ?array
    {
        $plan = TreatmentPlan::query()
            ->open()
            ->where('patient_id', $patient->getKey())
            ->whereNull('included_in_plan_id')
            ->latest('id')
            ->first();
        $items = $plan === null ? collect() : TreatmentPlanItem::query()
            ->where('treatment_plan_id', $plan->getKey())
            ->whereNot('status', PlanItemStatus::Cancelled)
            ->with('treatment')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (TreatmentPlanItem $item) => TreatmentSteps::kindOf($item) === 'implant' && Teeth::nameOf($item->tooth) !== null)
            ->sortBy(fn (TreatmentPlanItem $item) => [(int) $item->tooth === $preferred ? 0 : 1, $item->isOpen() ? 0 : 1]);

        $item = $items->first();

        if ($item instanceof TreatmentPlanItem) {
            $current = TreatmentSteps::currentStep('implant', $item);

            return self::implantAt((int) $item->tooth, $current, ! $item->isOpen(), $current === 3 ? 'Usted está aquí' : 'Lo que sigue');
        }

        $teeth = collect($teeth);
        $placed = $teeth->first(fn (array $tooth) => isset($tooth['marks']['implante']) && ($preferred === null || $tooth['n'] === $preferred));

        if ($placed !== null) {
            return self::implantAt($placed['n'], 6, true, null);
        }

        $gap = $teeth->first(fn (array $tooth) => $tooth['missing'] && Teeth::takesImplant($tooth['n']) && ($preferred === null || $tooth['n'] === $preferred))
            ?? $teeth->first(fn (array $tooth) => $tooth['missing'] && Teeth::takesImplant($tooth['n']));

        return $gap === null ? null : self::implantAt($gap['n'], null, false, null);
    }

    /** @return Implant */
    private static function implantAt(int $tooth, ?int $current, bool $done, ?string $badge): array
    {
        return [
            'tooth' => $tooth,
            'upper' => Teeth::isUpper($tooth),
            'name' => Teeth::name($tooth),
            'place' => PatientWords::place($tooth),
            'current' => $current,
            'done' => $done,
            'badge' => $done ? null : $badge,
            'steps' => TreatmentSteps::for('implant'),
        ];
    }
}
