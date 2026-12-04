<?php

namespace App\Services\Reports;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Cuánto esperan los pacientes para pasar a consulta, en el período, doctor por doctor y día por día. La demora se
 * cuenta como en la sala de espera: desde la hora de su cita o, si llegó tarde, desde que llegó (quien llega temprano
 * no suma demora). Sale de las marcas de recepción, «Llegó» y «Pasó a consulta» (o «Atender» del doctor): por eso
 * dice cuántas atenciones se pudieron medir, y el número es tan fiel como esas marcas. Cuenta por el día de la cita.
 */
final class WaitTimes
{
    public function __construct(
        public readonly ReportPeriod $period,
        private readonly ?int $doctorId = null,
    ) {}

    /**
     * La demora y el rato en sala de una atención, en minutos. Null si esa espera no se sabe: no se marcó «Llegó»
     * antes de que pasara (al marcar que pasó sin la llegada, las dos quedan a la misma hora), se registró otro día
     * (entonces se anota la hora de la cita, porque la real ya no se sabe) o pasa de WAIT_EXPIRES_HOURS, que no es
     * una espera sino un paso que nadie marcó a tiempo.
     *
     * @return array{delay: int, in_room: int}|null
     */
    public static function measure(Appointment $appointment): ?array
    {
        /** @var CarbonInterface|null $arrivedAt */
        $arrivedAt = $appointment->checked_in_at;
        /** @var CarbonInterface|null $startedAt */
        $startedAt = $appointment->started_at;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        $due = $appointment->dueAt();

        if ($arrivedAt === null || $due === null || $startedAt === null || $startedAt->lte($arrivedAt) || $startedAt->eq($startsAt)) {
            return null;
        }

        $delay = (int) max(0, $due->diffInMinutes($startedAt, false));

        if ($delay > Appointment::WAIT_EXPIRES_HOURS * 60) {
            return null;
        }

        return ['delay' => $delay, 'in_room' => (int) $arrivedAt->diffInMinutes($startedAt)];
    }

    /**
     * @param  Collection<int, array{doctor_id: int, day: CarbonImmutable, delay: int|null, in_room: int|null}>  $visits
     * @return array{attended: int, measured: int, delay: int|null, in_room: int|null, long: int}
     */
    public static function figures(Collection $visits): array
    {
        $measured = $visits->whereNotNull('delay');

        return [
            'attended' => $visits->count(),
            'measured' => $measured->count(),
            'delay' => $measured->isEmpty() ? null : (int) round((float) $measured->avg('delay')),
            'in_room' => $measured->isEmpty() ? null : (int) round((float) $measured->avg('in_room')),
            'long' => $measured->where('delay', '>=', Appointment::LONG_WAIT_MINUTES)->count(),
        ];
    }

    /** @return array{attended: int, measured: int, delay: int|null, in_room: int|null, long: int} */
    public function summary(): array
    {
        return self::figures($this->visits());
    }

    /**
     * Día por día (mes por mes, si el período es largo), en orden. Sale todo día con atenciones, aunque no se haya
     * podido medir ninguna: así se ve qué día no se marcó la llegada.
     *
     * @return list<array{label: string, attended: int, measured: int, delay: int|null, in_room: int|null, long: int}>
     */
    public function byDay(): array
    {
        $byMonth = $this->period->groupsByMonth();

        return $this->visits()
            ->groupBy(fn (array $visit) => $visit['day']->format($byMonth ? 'Y-m' : 'Y-m-d'))
            ->map(fn (Collection $visits) => [
                'label' => ucfirst($visits->first()['day']->translatedFormat($byMonth ? 'F Y' : 'D j M')),
                ...self::figures($visits),
            ])
            ->values()
            ->all();
    }

    /**
     * El día (o el mes) con más demora en promedio. Null si no hay al menos dos con qué comparar.
     *
     * @return array{label: string, attended: int, measured: int, delay: int|null, in_room: int|null, long: int}|null
     */
    public function longestDay(): ?array
    {
        $days = collect($this->byDay())->whereNotNull('delay');

        return $days->count() > 1 ? $days->sortByDesc('delay')->first() : null;
    }

    /**
     * Doctor por doctor, en su orden de la agenda: los que atendieron en el período, también los que ya no atienden.
     *
     * @return list<array{doctor: string, attended: int, measured: int, delay: int|null, in_room: int|null, long: int}>
     */
    public function byDoctor(): array
    {
        $visits = $this->visits()->groupBy('doctor_id');

        return Doctor::withTrashed()
            ->whereIn('id', $visits->keys())
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Doctor $doctor) => ['doctor' => $doctor->name, ...self::figures($visits->get($doctor->id, collect()))])
            ->values()
            ->all();
    }

    /**
     * Las citas atendidas del período (en consulta o atendidas), con su demora si se pudo medir. Una sola consulta
     * para todo el reporte.
     *
     * @return Collection<int, array{doctor_id: int, day: CarbonImmutable, delay: int|null, in_room: int|null}>
     */
    private function visits(): Collection
    {
        return once(fn () => Appointment::query()
            ->whereBetween('starts_at', [$this->period->from, $this->period->to])
            ->whereIn('status', [AppointmentStatus::InProgress, AppointmentStatus::Completed])
            ->when($this->doctorId, fn ($appointments) => $appointments->where('doctor_id', $this->doctorId))
            ->orderBy('starts_at')
            ->get(['id', 'doctor_id', 'starts_at', 'checked_in_at', 'started_at'])
            ->map(fn (Appointment $appointment) => [
                'doctor_id' => (int) $appointment->doctor_id,
                'day' => CarbonImmutable::parse($appointment->starts_at)->startOfDay(),
                ...(self::measure($appointment) ?? ['delay' => null, 'in_room' => null]),
            ])
            ->toBase());
    }
}
