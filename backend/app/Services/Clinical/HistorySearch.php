<?php

namespace App\Services\Clinical;

use App\Enums\ToothState;
use App\Enums\TreatmentKind;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Actions\PatientDocumentAction;
use App\Filament\Actions\SignConsentAction;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\TreatmentPlans\TreatmentPlanResource;
use App\Livewire\OdontogramChart;
use App\Models\ClinicalFile;
use App\Models\Consent;
use App\Models\Consultation;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\MedicalBackground;
use App\Models\Odontogram;
use App\Models\OdontogramEntry;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\PrescriptionItem;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Support\Teeth;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Buscar dentro de la historia de un paciente: sus antecedentes, su odontograma de ahora, sus atenciones (motivo,
 * examen, diagnóstico, lo que se hizo, receta e indicaciones), planes, radiografías y fotos, consentimientos y
 * documentos. Sin tildes ni mayúsculas que importen ("extraccion" encuentra "Extracción"), por el comienzo de cada
 * palabra ("endo" encuentra "Endodoncia", "encia" no encuentra "urgencia"), un número entero ("36" no es parte de
 * "136") y con todas las palabras: "36 resina" trae lo de la pieza 36 que diga resina.
 *
 * Primero lo que vale hoy (antecedentes y odontograma) y después lo demás, lo más reciente primero, cada cosa con el
 * pedazo de texto donde aparece lo buscado.
 *
 * Cada cosa tiene sus partes ("Examen", "Receta"…). Una parte con varias cosas (los medicamentos de una receta, las
 * piezas del odontograma) es una lista: de ella se muestra solo lo que tiene lo buscado.
 *
 * @phpstan-type Entry array{kind: string, icon: string, pinned: bool, date: CarbonImmutable|null, title: string, fields: array<string, string|list<string>>, url: string}
 * @phpstan-type Result array{kind: string, icon: string, date: string|null, title: string, subtitle: string|null, matches: list<array{label: string, html: string}>, url: string}
 */
final class HistorySearch
{
    /** Cuántos resultados se muestran: si hay más, se pide escribir algo más. */
    public const LIMIT = 30;

    /** Largo del pedazo de texto que se muestra de cada coincidencia. */
    private const SNIPPET = 160;

    /** Cuántas partes de una misma cosa ("Diagnóstico", "Se hizo") se muestran con lo buscado. */
    private const PARTS = 2;

    /** De una parte con varias cosas (las piezas, los medicamentos), cuántas se muestran: "y 2 más". */
    private const ITEMS = 3;

    /** @var array<string, string> Una letra por otra, así las posiciones del texto sin tildes sirven en el original. */
    private const FOLD = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n',
    ];

    /**
     * Lo de su historia que tiene todas las palabras buscadas: el título y las partes donde aparecen, con lo buscado
     * marcado (<mark>) y el resto escapado.
     *
     * @return array{results: list<Result>, total: int}
     */
    public function search(Patient $patient, string $query): array
    {
        $words = self::words($query);

        if ($words === []) {
            return ['results' => [], 'total' => 0];
        }

        $found = $this->entries($patient)
            ->map(fn (array $entry) => self::match($entry, $words))
            ->filter()
            ->sortByDesc(fn (array $entry) => [(int) $entry['pinned'], $entry['date']?->getTimestamp() ?? 0])
            ->values();

        return [
            'results' => $found->take(self::LIMIT)
                ->map(fn (array $entry) => [
                    'kind' => $entry['kind'],
                    'icon' => $entry['icon'],
                    'date' => $entry['date']?->translatedFormat('j M Y'),
                    'title' => $entry['title'],
                    'subtitle' => $entry['subtitle'],
                    'matches' => $entry['matches'],
                    'url' => $entry['url'],
                ])
                ->all(),
            'total' => $found->count(),
        ];
    }

    /**
     * Las piezas que tienen algo anotado (en su odontograma de ahora, en un diagnóstico o en un plan), en orden,
     * para buscarlas de un toque.
     *
     * @return list<int>
     */
    public function teeth(Patient $patient): array
    {
        $odontogram = Odontogram::query()->where('patient_id', $patient->getKey())->latest('id')->value('id');
        $consultations = Consultation::query()->where('patient_id', $patient->getKey())->select('id');
        $plans = TreatmentPlan::query()->where('patient_id', $patient->getKey())->select('id');

        return collect()
            ->merge($odontogram === null ? [] : OdontogramEntry::query()->where('odontogram_id', $odontogram)->pluck('tooth'))
            ->merge(ConsultationDiagnosis::query()->whereIn('consultation_id', $consultations)->pluck('tooth'))
            ->merge(TreatmentPlanItem::query()->whereIn('treatment_plan_id', $plans)->pluck('tooth'))
            ->filter(fn (mixed $tooth) => Teeth::nameOf($tooth) !== null)
            ->map(fn (mixed $tooth) => (int) $tooth)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Las palabras buscadas, sin tildes ni mayúsculas. Una letra sola no cuenta (sí un número: la pieza 8).
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        $words = preg_split('/\s+/u', self::fold(trim($query))) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $word) => mb_strlen($word) > 1 || ctype_digit($word))));
    }

    /** En minúsculas y sin tildes, letra por letra. */
    public static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), self::FOLD);
    }

    /**
     * El pedazo del texto alrededor de la primera palabra encontrada, cortado entre palabras, con lo buscado en
     * <mark>. El resto va escapado.
     *
     * @param  list<string>  $words
     */
    public static function snippet(string $text, array $words): string
    {
        $text = Str::squish($text);
        $length = mb_strlen($text);
        $first = self::ranges(self::fold($text), $words)[0][0] ?? 0;

        // Con algo de lo de antes; si el texto es corto, entero.
        $start = max(0, min($first - 50, $length - self::SNIPPET));
        $space = $start > 0 ? mb_strpos($text, ' ', $start) : false;
        $start = $space !== false && $space < $first ? $space + 1 : $start;
        $end = min($length, $start + self::SNIPPET);
        $lastSpace = $end < $length ? mb_strrpos(mb_substr($text, 0, $end), ' ') : false;
        $end = $lastSpace !== false && $lastSpace > $first ? $lastSpace : $end;

        return ($start > 0 ? '…' : '').self::highlight(mb_substr($text, $start, $end - $start), $words).($end < $length ? '…' : '');
    }

    /**
     * Las palabras marcadas donde aparezcan; si se pisan, una sola marca.
     *
     * @param  list<string>  $words
     */
    public static function highlight(string $text, array $words): string
    {
        $html = '';
        $cursor = 0;

        foreach (self::ranges(self::fold($text), $words) as [$from, $to]) {
            $from = max($from, $cursor);

            if ($to <= $from) {
                continue;
            }

            $html .= e(mb_substr($text, $cursor, $from - $cursor)).'<mark>'.e(mb_substr($text, $from, $to - $from)).'</mark>';
            $cursor = $to;
        }

        return $html.e(mb_substr($text, $cursor));
    }

    /**
     * Si tiene todas las palabras: su título marcado, qué es (si el título no lo dice: "Radiografía") y hasta dos
     * partes donde aparecen.
     *
     * @param  Entry  $entry
     * @param  list<string>  $words
     * @return array{kind: string, icon: string, pinned: bool, date: CarbonImmutable|null, title: string, subtitle: string|null, matches: list<array{label: string, html: string}>, url: string}|null
     */
    private static function match(array $entry, array $words): ?array
    {
        $text = self::fold(implode(' ', [$entry['kind'], $entry['title'], ...Arr::flatten($entry['fields'])]));

        foreach ($words as $word) {
            if (preg_match(self::pattern($word), $text) !== 1) {
                return null;
            }
        }

        $matches = collect($entry['fields'])
            ->map(fn (string|array $field) => self::part($field, $words))
            ->filter()
            ->take(self::PARTS)
            ->map(fn (string $html, string $label) => ['label' => $label, 'html' => $html])
            ->values()
            ->all();

        return [
            ...collect($entry)->except('fields')->all(),
            'title' => self::highlight($entry['title'], $words),
            'subtitle' => str_contains(self::fold($entry['title']), self::fold($entry['kind'])) ? null : $entry['kind'],
            'matches' => $matches,
        ];
    }

    /**
     * Lo de una parte que tiene alguna de las palabras, marcado; null si no tiene ninguna. De una lista, solo lo que
     * las tiene: "Pieza <mark>36</mark>: Implante dental, tratado".
     *
     * @param  string|list<string>  $field
     * @param  list<string>  $words
     */
    private static function part(string|array $field, array $words): ?string
    {
        $found = array_values(array_filter((array) $field, fn (string $text) => self::ranges(self::fold($text), $words) !== []));

        if ($found === []) {
            return null;
        }

        $more = count($found) - self::ITEMS;
        $shown = array_map(fn (string $text) => self::snippet($text, $words), array_slice($found, 0, self::ITEMS));

        return implode('; ', $shown).($more > 0 ? " y {$more} más" : '');
    }

    /**
     * Dónde empieza y termina cada palabra buscada en el texto (ya sin tildes), en orden.
     *
     * @param  list<string>  $words
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(string $folded, array $words): array
    {
        $ranges = [];

        foreach ($words as $word) {
            preg_match_all(self::pattern($word), $folded, $found, PREG_OFFSET_CAPTURE);

            foreach ($found[0] as [$text, $byte]) {
                $at = mb_strlen(substr($folded, 0, $byte));
                $ranges[] = [$at, $at + mb_strlen($text)];
            }
        }

        usort($ranges, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $ranges;
    }

    /** Por el comienzo de una palabra; un número, entero. */
    private static function pattern(string $word): string
    {
        return ctype_digit($word)
            ? '/(?<!\d)'.$word.'(?!\d)/u'
            : '/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'/u';
    }

    /**
     * Todo lo que se busca, cada cosa con sus partes ("Examen", "Receta"…) y adónde lleva.
     *
     * @return Collection<int, Entry>
     */
    private function entries(Patient $patient): Collection
    {
        return collect([
            ...array_filter([$this->background($patient), $this->odontogram($patient)]),
            ...$this->consultations($patient),
            ...$this->plans($patient),
            ...ClinicalFile::query()->where('patient_id', $patient->getKey())->get()->map(fn (ClinicalFile $file) => self::entry(
                kind: $file->type->getLabel(),
                icon: $file->isLink() ? 'heroicon-o-link' : 'heroicon-o-photo',
                date: $file->taken_at ?? $file->created_at,
                title: (string) ($file->title ?: $file->type->getLabel()),
                fields: ['Título' => $file->title],
                url: $file->url(),
            )),
            ...Consent::query()->where('patient_id', $patient->getKey())->with('treatment')->get()->map(fn (Consent $consent) => self::entry(
                kind: 'Consentimiento',
                icon: 'heroicon-o-pencil-square',
                date: $consent->signed_at,
                title: $consent->title.($consent->revoked_at ? ' (retirado)' : ''),
                fields: ['Tratamiento' => data_get($consent, 'treatment.name'), 'Firmó' => $consent->signer_name],
                url: SignConsentAction::printUrl($consent),
            )),
            ...PatientDocument::query()->where('patient_id', $patient->getKey())->get()->map(fn (PatientDocument $document) => self::entry(
                kind: 'Documento',
                icon: 'heroicon-o-document-text',
                date: $document->issued_at,
                title: $document->type->getLabel(),
                fields: ['Detalle' => collect($document->data)->filter(fn (mixed $value) => is_string($value) || is_numeric($value))->implode(' · ')],
                url: PatientDocumentAction::printUrl($document),
            )),
        ]);
    }

    /**
     * Sus alergias, enfermedades, medicamentos y operaciones: lo primero que hay que encontrar ("penicilina").
     *
     * @return Entry|null
     */
    private function background(Patient $patient): ?array
    {
        $background = MedicalBackground::query()->where('patient_id', $patient->getKey())->first();

        return $background === null ? null : self::entry(
            kind: 'Antecedentes',
            icon: 'heroicon-o-heart',
            date: $background->updated_at,
            title: 'Antecedentes médicos',
            fields: [
                'Alergias' => $background->allergies,
                'Enfermedades' => collect($background->conditions ?? [])->map(fn (string $key) => MedicalBackground::CONDITIONS[$key] ?? $key)->all(),
                'Medicamentos que toma' => $background->medications,
                'Operaciones' => $background->surgeries,
                'Notas' => $background->notes,
            ],
            url: PatientResource::getUrl('clinical', ['record' => $patient]),
            pinned: true,
        );
    }

    /**
     * Su odontograma de ahora, pieza por pieza: "Pieza 36 (oclusal): Caries (CD · dentina), por tratar".
     *
     * @return Entry|null
     */
    private function odontogram(Patient $patient): ?array
    {
        $odontogram = Odontogram::query()->where('patient_id', $patient->getKey())->latest('id')->with('entries.condition')->first();

        if ($odontogram === null) {
            return null;
        }

        $teeth = $odontogram->entries
            ->filter(fn (Model $entry) => $entry instanceof OdontogramEntry && $entry->condition !== null)
            ->sortBy('tooth')
            ->map(fn (OdontogramEntry $entry) => self::finding($entry))
            ->all();

        return self::entry(
            kind: 'Odontograma',
            icon: 'heroicon-o-squares-2x2',
            date: $odontogram->created_at,
            title: 'Odontograma de ahora',
            fields: ['Piezas' => $teeth, 'Especificaciones' => $odontogram->specifications, 'Observaciones' => $odontogram->observations],
            url: PatientResource::getUrl('clinical', ['record' => $patient]),
            pinned: true,
        );
    }

    private static function finding(OdontogramEntry $entry): string
    {
        $teeth = $entry->to_tooth ? "Piezas {$entry->tooth} a {$entry->to_tooth}" : "Pieza {$entry->tooth}";
        $surface = filled($entry->surface) ? ' ('.Teeth::surfaceName((string) $entry->surface).')' : '';
        $state = match ($entry->state) {
            ToothState::Bad => ', por tratar',
            ToothState::Good => ', tratado',
        };

        return $teeth.$surface.': '.OdontogramChart::findingName($entry).$state.(filled($entry->notes) ? '. '.$entry->notes : '');
    }

    /**
     * Cada atención con lo escrito, su diagnóstico, lo que se hizo y su receta.
     *
     * @return Collection<int, Entry>
     */
    private function consultations(Patient $patient): Collection
    {
        $consultations = Consultation::query()
            ->where('patient_id', $patient->getKey())
            ->with(['doctor', 'treatments', 'planItems'])
            ->get();
        $ids = $consultations->pluck('id')->all();
        $diagnoses = ConsultationDiagnosis::query()->whereIn('consultation_id', $ids)->with('icd10Code')->get()
            ->groupBy('consultation_id')
            ->map(fn (Collection $rows) => $rows->map(fn (ConsultationDiagnosis $diagnosis) => self::diagnosis($diagnosis))->all());
        $medications = PrescriptionItem::query()
            ->whereHas('prescription', fn (Builder $prescription) => $prescription->whereIn('consultation_id', $ids))
            ->with('prescription')
            ->get()
            ->groupBy(fn (PrescriptionItem $item) => data_get($item, 'prescription.consultation_id'))
            ->map(fn (Collection $items) => $items->map(fn (PrescriptionItem $item) => collect([$item->medication, $item->presentation, $item->dose, $item->frequency, $item->duration, $item->instructions])->filter()->implode(' '))->all());
        $severalDoctors = Doctor::severalActive();

        return $consultations->map(fn (Consultation $consultation) => self::entry(
            kind: 'Atención',
            icon: 'heroicon-o-clipboard-document-list',
            date: $consultation->attended_at,
            title: $severalDoctors && filled(data_get($consultation, 'doctor.name')) ? 'Atención con '.data_get($consultation, 'doctor.name') : 'Atención',
            fields: [
                'Motivo' => $consultation->chief_complaint,
                'Enfermedad actual' => $consultation->current_illness,
                'Examen' => $consultation->clinical_exam,
                'Diagnóstico' => [...$diagnoses->get($consultation->getKey(), []), $consultation->diagnosis_notes],
                'Se hizo' => $consultation->treatments->pluck('name')
                    ->merge($consultation->planItems->map(fn (Model $item) => $item instanceof TreatmentPlanItem ? $item->label() : ''))
                    ->unique()
                    ->all(),
                'Evolución' => collect([self::details($consultation->procedure_details), $consultation->procedures])->filter()->implode('. '),
                'Próximos pasos' => $consultation->next_steps,
                'Indicaciones' => $consultation->indications,
                'Receta' => $medications->get($consultation->getKey(), []),
            ],
            url: ConsultationResource::urlFor($consultation),
        ));
    }

    /**
     * Cada plan con sus procedimientos (con la pieza) y sus notas. Debajo de su nombre, en qué va: "Presupuesto
     * presentado", "Plan aceptado", "Plan terminado".
     *
     * @return Collection<int, Entry>
     */
    private function plans(Patient $patient): Collection
    {
        return TreatmentPlan::query()->where('patient_id', $patient->getKey())->with('items')->get()->map(fn (TreatmentPlan $plan) => self::entry(
            kind: self::stage($plan),
            icon: 'heroicon-o-clipboard-document-check',
            date: $plan->proposed_at ?? $plan->created_at,
            title: $plan->title,
            fields: [
                'Procedimientos' => $plan->items->map(fn (Model $item) => $item instanceof TreatmentPlanItem ? $item->label() : '')->all(),
                'Notas' => $plan->notes,
            ],
            url: TreatmentPlanResource::getUrl('view', ['record' => $plan]),
        ));
    }

    /** "Presupuesto presentado", "Plan aceptado", "Plan terminado"… */
    private static function stage(TreatmentPlan $plan): string
    {
        $status = data_get($plan, 'status');

        return $status instanceof TreatmentPlanStatus ? $status->stage() : 'Plan de tratamiento';
    }

    /**
     * @param  array<string, mixed>  $fields  Cada parte en texto, o una lista si tiene varias cosas.
     * @return Entry
     */
    private static function entry(string $kind, string $icon, mixed $date, string $title, array $fields, string $url, bool $pinned = false): array
    {
        return [
            'kind' => $kind,
            'icon' => $icon,
            'pinned' => $pinned,
            'date' => $date === null ? null : CarbonImmutable::parse($date),
            'title' => $title,
            'fields' => array_filter(array_map(fn (mixed $value) => is_array($value) ? self::texts($value) : self::text($value), $fields), filled(...)),
            'url' => $url,
        ];
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function texts(array $values): array
    {
        return array_values(array_filter(array_map(self::text(...), $values), filled(...)));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? Str::squish((string) $value) : '';
    }

    /** "K02.1 Caries de la dentina (pieza 36)"; sin código, lo que escribió el doctor. */
    private static function diagnosis(ConsultationDiagnosis $diagnosis): string
    {
        $code = data_get($diagnosis, 'icd10Code.code');
        $name = $code ? $code.' '.data_get($diagnosis, 'icd10Code.description') : (string) $diagnosis->description;

        return trim($name.(filled($diagnosis->tooth) ? ' (pieza '.$diagnosis->tooth.')' : ''));
    }

    /**
     * Los datos propios del tratamiento en palabras: "Pieza 36 · Marca Straumann BLT · Lote ST-2291". En el orden de
     * los campos de la ficha y no en el guardado: MySQL reordena las claves del JSON.
     */
    private static function details(mixed $details): string
    {
        if (! is_array($details)) {
            return '';
        }

        $fields = ['tooth' => ['label' => 'Pieza', 'type' => 'text']] + array_merge(...array_map(fn (TreatmentKind $kind) => $kind->detailFields(), TreatmentKind::cases()));

        return collect($fields)
            ->map(function (array $field, string $key) use ($details): ?string {
                $value = $details[$key] ?? null;

                return match (true) {
                    blank($value), $value === false => null,
                    $field['type'] === 'toggle' => $field['label'],
                    $field['type'] === 'select' => $field['label'].' '.mb_strtolower($field['options'][$value] ?? (string) $value),
                    default => $field['label'].' '.$value.(isset($field['suffix']) ? ' '.$field['suffix'] : ''),
                };
            })
            ->filter()
            ->implode(' · ');
    }
}
