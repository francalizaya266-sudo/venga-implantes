<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Widgets\Concerns\ReadsReportFilters;
use App\Models\User;
use App\Services\Reports\FollowUpReport;
use App\Services\Reports\ReportAccess;
use Filament\Widgets\Widget;

/**
 * Lo que dio el seguimiento en el período: cuántos se contactaron, cuántos volvieron y lo que pagaron desde entonces,
 * qué pasó y por qué no les interesa, y con nombre cada contacto. Lo hace recepción para todo el consultorio: con un
 * doctor elegido no se muestra.
 */
class FollowUpRecovered extends Widget
{
    use ReadsReportFilters;

    protected string $view = 'filament.widgets.follow-up-recovered';

    protected int|string|array $columnSpan = 'full';

    /** Lo ve la administración, que es quien revisa el trabajo de recepción. */
    public static function canView(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return ReportAccess::canView($user) && (bool) $user?->isAdmin();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        if ($this->reportDoctorId() !== null) {
            return ['rows' => null];
        }

        $report = new FollowUpReport($this->reportPeriod());
        $rows = $report->rows();

        return ['rows' => $rows, 'summary' => FollowUpReport::summary($rows), 'period' => $report->period];
    }
}
