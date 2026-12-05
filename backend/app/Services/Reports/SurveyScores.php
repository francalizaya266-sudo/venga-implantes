<?php

namespace App\Services\Reports;

use App\Models\SatisfactionSurvey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * La nota de la encuesta de una pregunta, del período o del doctor: cuántas se enviaron, cuántas respondieron, la nota
 * promedio, qué parte nos recomienda (9 o 10) y qué parte no (6 o menos). Por mes y por doctor. Cuenta por el día de
 * la atención, no por el día en que respondió.
 */
final class SurveyScores
{
    public function __construct(
        public readonly ReportPeriod $period,
        private readonly ?int $doctorId = null,
    ) {}

    /**
     * @param  Collection<int, SatisfactionSurvey>  $surveys
     * @return array{sent: int, answered: int, average: float|null, recommends: int|null, low: int|null}
     */
    public static function figures(Collection $surveys): array
    {
        $answered = $surveys->whereNotNull('score');
        $count = $answered->count();
        $share = fn (int $part): ?int => $count > 0 ? (int) round(100 * $part / $count) : null;

        return [
            'sent' => $surveys->count(),
            'answered' => $count,
            'average' => $count > 0 ? round((float) $answered->avg('score'), 1) : null,
            'recommends' => $share($answered->where('score', '>=', SatisfactionSurvey::RECOMMENDS_FROM)->count()),
            'low' => $share($answered->where('score', '<=', SatisfactionSurvey::LOW_UP_TO)->count()),
        ];
    }

    /** @return array{sent: int, answered: int, average: float|null, recommends: int|null, low: int|null} */
    public function summary(): array
    {
        return self::figures($this->surveys($this->period->from, $this->period->to));
    }

    /**
     * Mes por mes, del último del período hacia atrás: los meses en que se envió alguna.
     *
     * @return list<array{label: string, sent: int, answered: int, average: float|null, recommends: int|null, low: int|null}>
     */
    public function byMonth(int $months = 6): array
    {
        $last = $this->period->to->startOfMonth();
        $first = $last->subMonthsNoOverflow($months - 1);
        $surveys = $this->surveys($first, $last->endOfMonth())->groupBy(fn (SatisfactionSurvey $survey) => $survey->visited_on->format('Y-m'));

        return collect(range(0, $months - 1))
            ->map(fn (int $back) => $last->subMonthsNoOverflow($back))
            ->map(fn (CarbonInterface $month) => [
                'label' => Str::ucfirst($month->translatedFormat('F Y')),
                ...self::figures($surveys->get($month->format('Y-m'), new EloquentCollection)),
            ])
            ->filter(fn (array $row) => $row['sent'] > 0)
            ->values()
            ->all();
    }

    /**
     * Doctor por doctor, en el período: el que más respuestas tiene primero.
     *
     * @return list<array{doctor: string, sent: int, answered: int, average: float|null, recommends: int|null, low: int|null}>
     */
    public function byDoctor(): array
    {
        return $this->surveys($this->period->from, $this->period->to)
            ->groupBy('doctor_id')
            ->map(fn (EloquentCollection $surveys) => ['doctor' => $surveys->first()?->doctor->name ?? 'Sin doctor', ...self::figures($surveys)])
            ->sortByDesc('answered')
            ->values()
            ->all();
    }

    /** @return EloquentCollection<int, SatisfactionSurvey> */
    private function surveys(CarbonInterface $from, CarbonInterface $to): EloquentCollection
    {
        return SatisfactionSurvey::query()
            ->whereBetween('visited_on', [$from->toDateString(), $to->toDateString()])
            ->when($this->doctorId, fn ($surveys) => $surveys->where('doctor_id', $this->doctorId))
            ->with('doctor')
            ->get();
    }
}
