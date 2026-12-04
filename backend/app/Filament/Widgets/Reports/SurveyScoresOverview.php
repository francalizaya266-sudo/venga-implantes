<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Pages\Settings;
use App\Filament\Widgets\Concerns\ReadsReportFilters;
use App\Services\Patients\SatisfactionSurveys;
use App\Services\Reports\ReportAccess;
use App\Services\Reports\SurveyScores;
use Filament\Widgets\Widget;

/** La nota de la encuesta en el período, mes por mes y, sin doctor elegido, doctor por doctor. */
class SurveyScoresOverview extends Widget
{
    use ReadsReportFilters;

    protected string $view = 'filament.widgets.survey-scores';

    protected int|string|array $columnSpan = 'full';

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $scores = new SurveyScores($this->reportPeriod(), $this->reportDoctorId());
        $byDoctor = $this->reportDoctorId() === null && ReportAccess::severalDoctors() ? $scores->byDoctor() : [];

        return [
            'period' => $scores->period,
            'summary' => $scores->summary(),
            'months' => $scores->byMonth(),
            'doctors' => $byDoctor,
            'isOn' => SatisfactionSurveys::isOn(),
            'settingsUrl' => Settings::canAccess() ? Settings::getUrl(['tab' => Settings::NOTICES_TAB]) : null,
        ];
    }
}
