<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Widgets\Concerns\ReadsReportFilters;
use App\Models\Appointment;
use App\Services\Reports\ReportAccess;
use App\Services\Reports\WaitTimes;
use App\Support\Dates;
use Filament\Widgets\Widget;

/**
 * La espera del período: cuántas atenciones se pudieron medir, la demora promedio, el rato en sala y cuántos
 * esperaron de más; debajo, sin doctor elegido, doctor por doctor, y día por día con el día de más demora.
 */
class WaitTimesOverview extends Widget
{
    use ReadsReportFilters;

    protected string $view = 'filament.widgets.wait-times';

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $waits = new WaitTimes($this->reportPeriod(), $this->reportDoctorId());
        $summary = $waits->summary();
        $longest = $waits->longestDay();

        return [
            'period' => $waits->period,
            'summary' => $summary,
            'unmeasured' => self::unmeasured($summary['attended'] - $summary['measured']),
            'doctors' => $this->reportDoctorId() === null && ReportAccess::severalDoctors() ? $waits->byDoctor() : [],
            'days' => $waits->byDay(),
            'byMonth' => $waits->period->groupsByMonth(),
            'longest' => $longest === null ? null : ($waits->period->groupsByMonth() ? 'El mes con más demora: ' : 'El día con más demora: ')
                .$longest['label'].' ('.Dates::duration((int) $longest['delay']).' en promedio).',
            'longWait' => Dates::duration(Appointment::LONG_WAIT_MINUTES),
        ];
    }

    /** Por qué no se cuentan algunas atenciones y qué hace falta para que el número sea fiel. Null si se midieron todas. */
    private static function unmeasured(int $count): ?string
    {
        if ($count === 0) {
            return null;
        }

        return ($count === 1
            ? 'Una atención no se pudo medir porque no tiene marcadas a su hora la llegada y el paso a consulta.'
            : "{$count} atenciones no se pudieron medir porque no tienen marcadas a su hora la llegada y el paso a consulta.")
            .' Para que el número sea fiel, recepción toca «Llegó» apenas entra el paciente.';
    }
}
