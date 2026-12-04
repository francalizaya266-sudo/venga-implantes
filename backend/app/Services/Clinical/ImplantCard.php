<?php

namespace App\Services\Clinical;

use App\Enums\MessageTemplateKey;
use App\Enums\TreatmentKind;
use App\Models\Account;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\StockMovement;
use App\Models\SupplyBatch;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Teeth;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

/**
 * El carné de implantes del paciente: en qué pieza tiene cada implante, de qué marca y medida, su lote y su serie,
 * cuándo se colocó y quién lo colocó. Con él, cualquier dentista sabe qué implante tiene y qué piezas le van.
 *
 * Sale de cada cirugía de implante ya terminada: de los datos propios de su evolución (Marca, Lote, Diámetro, Largo,
 * Torque) y de la serie que se descontó del inventario al terminarla. Es cirugía la atención de implante que descontó
 * un implante con serie, la que tiene anotados esos datos y la primera sesión de un implante del plan (la del pilar
 * y la de la corona no colocan otro). Lo que no se anotó, se dice, para completarlo antes de entregarlo.
 *
 * @phpstan-type Implant array{consultation: Consultation, date: CarbonImmutable, tooth: string|null, toothName: string|null, brand: string|null, size: string|null, torque: string|null, lot: string|null, serials: list<string>, doctor: Doctor|null, missing: list<string>}
 */
final class ImplantCard
{
    /** Los datos propios de la evolución que dicen qué implante se colocó: con alguno anotado, la atención fue una cirugía. */
    private const IMPLANT_DATA = ['brand', 'lot', 'diameter', 'length', 'torque'];

    public function __construct(private readonly WhatsAppOutbox $outbox) {}

    public static function printUrl(Patient|int $patient): string
    {
        return Filament::getPanel('admin')->route('print.implants', ['patient' => $patient]);
    }

    /**
     * Los implantes del paciente, del primero que se le colocó al último.
     *
     * @return list<Implant>
     */
    public function implants(Patient $patient): array
    {
        $visits = Consultation::query()
            ->where('patient_id', $patient->getKey())
            ->whereNotNull('closed_at')
            ->with('appointment.treatment')
            ->oldest('attended_at')
            ->oldest('id')
            ->get()
            ->filter(fn (Consultation $visit) => $visit->procedureKind() === TreatmentKind::Implant)
            ->values();

        if ($visits->isEmpty()) {
            return [];
        }

        $worked = $this->implantItemsWorked($visits);
        $units = $this->unitsUsed($visits);
        $firstSessions = $this->firstSessions($visits, $worked);
        // El doctor, aunque ya no esté en el equipo: igual fue quien lo colocó.
        $doctors = Doctor::withTrashed()->whereIn('id', $visits->pluck('doctor_id'))->get()->keyBy('id');

        return $visits
            ->filter(fn (Consultation $visit) => $units->has($visit->getKey()) || $this->hasImplantData($visit) || in_array($visit->getKey(), $firstSessions, true))
            ->map(fn (Consultation $visit) => $this->implant(
                $visit,
                $worked->where('consultation_id', $visit->getKey())->pluck('tooth')->filter()->unique()->implode(' y ') ?: null,
                $units->get($visit->getKey(), collect()),
                $doctors->get($visit->doctor_id),
            ))
            ->values()
            ->all();
    }

    /** Si en esta atención se colocó un implante: entonces tiene su carné. */
    public function isSurgery(Consultation $consultation): bool
    {
        $patient = Patient::query()->find($consultation->patient_id);

        return $patient !== null && collect($this->implants($patient))
            ->contains(fn (array $implant) => $implant['consultation']->is($consultation));
    }

    /** El carné por WhatsApp, con el texto de Avisos › Textos. Null si el paciente no tiene celular o no tiene implantes. */
    public function whatsappDraft(Patient $patient): ?WhatsappMessage
    {
        $account = $patient->account_id ? Account::query()->find($patient->account_id) : null;
        $implants = $account ? $this->implants($patient) : [];

        if ($account === null || $implants === []) {
            return null;
        }

        return $this->outbox->draftForAccount($account, MessageTemplateKey::ImplantCard, [
            'nombre' => $patient->first_name,
            'paciente' => $patient->full_name,
            'implantes' => collect($implants)->map(fn (array $implant) => '• '.self::line($implant))->implode("\n"),
        ], $patient->getKey());
    }

    /**
     * Un implante en una línea, como va en el WhatsApp: "Pieza 36: Straumann BLT, Ø 4.1 × 10 mm. Lote ST-2291,
     * serie ST-48214. Colocado el 19/10/2026 por Dr. Juan Pérez". Lo que no se anotó no sale.
     *
     * @param  Implant  $implant
     */
    public static function line(array $implant): string
    {
        $what = collect([$implant['brand'], $implant['size']])->filter()->implode(', ');
        $trace = collect([
            $implant['lot'] ? 'Lote '.$implant['lot'] : null,
            $implant['serials'] !== [] ? (count($implant['serials']) === 1 ? 'serie ' : 'series ').implode(', ', $implant['serials']) : null,
        ])->filter()->implode(', ');

        return collect([
            ($implant['tooth'] ? 'Pieza '.$implant['tooth'] : 'Implante').($what !== '' ? ': '.$what : ''),
            $trace !== '' ? ucfirst($trace) : null,
            'Colocado el '.$implant['date']->format('d/m/Y').($implant['doctor'] ? ' por '.$implant['doctor']->name : ''),
        ])->filter()->implode('. ').'.';
    }

    /**
     * @param  list<string>  $missing  ["la marca", "el largo"]
     */
    public static function missingText(array $missing): string
    {
        return count($missing) === 1 ? $missing[0] : implode(', ', array_slice($missing, 0, -1)).' y '.end($missing);
    }

    /**
     * Los implantes del plan que se trabajaron en cada atención, con su pieza: [{consultation_id, item_id, tooth}].
     *
     * @param  Collection<int, Consultation>  $visits
     * @return BaseCollection<int, \stdClass>
     */
    private function implantItemsWorked(Collection $visits): BaseCollection
    {
        return DB::table('consultation_plan_items')
            ->join('treatment_plan_items', 'treatment_plan_items.id', '=', 'consultation_plan_items.treatment_plan_item_id')
            ->whereIn('consultation_plan_items.consultation_id', $visits->modelKeys())
            ->whereIn('treatment_plan_items.treatment_id', TreatmentKind::treatmentsByKind()[TreatmentKind::Implant->value] ?? [])
            ->get(['consultation_plan_items.consultation_id', 'treatment_plan_items.id as item_id', 'treatment_plan_items.tooth']);
    }

    /**
     * Los implantes con serie que se descontaron del inventario en cada atención (los que no se devolvieron al
     * reabrirla), por atención.
     *
     * @param  Collection<int, Consultation>  $visits
     * @return BaseCollection<array-key, BaseCollection<int, SupplyBatch>>
     */
    private function unitsUsed(Collection $visits): BaseCollection
    {
        $movements = StockMovement::query()
            ->used()
            ->whereIn('consultation_id', $visits->modelKeys())
            ->whereNotNull('supply_batch_id')
            ->whereHas('supply', fn (Builder $supply) => $supply->where('tracks_serial', true))
            ->orderBy('id')
            ->get(['consultation_id', 'supply_batch_id']);
        $batches = SupplyBatch::query()->whereIn('id', $movements->pluck('supply_batch_id'))->get()->keyBy('id');

        return $movements
            ->toBase()
            ->groupBy('consultation_id')
            ->map(fn (BaseCollection $used) => $used->map(fn (StockMovement $movement) => $batches->get($movement->supply_batch_id))->filter()->values());
    }

    /**
     * Las atenciones que fueron la primera sesión de un implante del plan: la de la cirugía.
     *
     * @param  Collection<int, Consultation>  $visits  Del paciente, terminadas y de la más antigua a la más nueva.
     * @param  BaseCollection<int, \stdClass>  $worked
     * @return list<int>
     */
    private function firstSessions(Collection $visits, BaseCollection $worked): array
    {
        return $worked
            ->groupBy('item_id')
            ->map(fn (BaseCollection $sessions) => $visits->first(fn (Consultation $visit) => $sessions->contains('consultation_id', $visit->getKey()))?->getKey())
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function hasImplantData(Consultation $visit): bool
    {
        return collect(self::IMPLANT_DATA)->contains(fn (string $key) => filled(self::detail($visit, $key)));
    }

    /**
     * @param  BaseCollection<int, SupplyBatch>  $units
     * @return Implant
     */
    private function implant(Consultation $visit, ?string $plannedTooth, BaseCollection $units, ?Doctor $doctor): array
    {
        $tooth = self::text(self::detail($visit, 'tooth')) ?? $plannedTooth;
        $brand = self::text(self::detail($visit, 'brand'));
        $diameter = self::number(self::detail($visit, 'diameter'));
        $length = self::number(self::detail($visit, 'length'));
        $torque = self::number(self::detail($visit, 'torque'));
        $lot = self::text(self::detail($visit, 'lot')) ?? ($units->pluck('lot')->filter()->unique()->implode(', ') ?: null);
        /** @var list<string> $serials */
        $serials = $units->pluck('serial')->filter()->unique()->values()->all();

        return [
            'consultation' => $visit,
            'date' => CarbonImmutable::parse($visit->attended_at),
            'tooth' => $tooth,
            'toothName' => Teeth::nameOf($tooth),
            'brand' => $brand,
            'size' => self::size($diameter, $length),
            'torque' => $torque !== null ? "{$torque} Ncm" : null,
            'lot' => $lot,
            'serials' => $serials,
            'doctor' => $doctor,
            'missing' => array_values(array_filter([
                $tooth === null ? 'la pieza' : null,
                $brand === null ? 'la marca' : null,
                $diameter === null ? 'el diámetro' : null,
                $length === null ? 'el largo' : null,
                $lot === null && $serials === [] ? 'el lote o la serie' : null,
            ])),
        ];
    }

    /**
     * El implante que se anotó en la evolución mientras se atiende: "Straumann BLT · Ø 4.1 × 10 mm", y lo que falta
     * para saber cuál es (la marca, el diámetro, el largo). El lote y el torque se anotan después de colocarlo.
     *
     * @param  array<string, mixed>  $details  Los datos propios de la evolución, como están en pantalla.
     * @return array{line: string|null, missing: list<string>}
     */
    public static function toUse(array $details): array
    {
        $brand = self::text($details['brand'] ?? null);
        $diameter = self::number($details['diameter'] ?? null);
        $length = self::number($details['length'] ?? null);

        return [
            'line' => collect([$brand, self::size($diameter, $length)])->filter()->implode(' · ') ?: null,
            'missing' => array_values(array_filter([
                $brand === null ? 'la marca' : null,
                $diameter === null ? 'el diámetro' : null,
                $length === null ? 'el largo' : null,
            ])),
        ];
    }

    /** "Ø 4.1 × 10 mm", "Ø 4.1 mm" o "10 mm de largo", con las medidas ya escritas como números. Null sin medidas. */
    private static function size(?string $diameter, ?string $length): ?string
    {
        return match (true) {
            $diameter !== null && $length !== null => "Ø {$diameter} × {$length} mm",
            $diameter !== null => "Ø {$diameter} mm",
            $length !== null => "{$length} mm de largo",
            default => null,
        };
    }

    /** Un dato propio de la evolución ("brand", "lot"…), como se anotó. */
    private static function detail(Consultation $visit, string $key): mixed
    {
        return data_get($visit, 'procedure_details.'.$key);
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    /** "4.10" → "4.1"; "10" → "10". */
    private static function number(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $number === '0' ? null : $number;
    }
}
