<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\HasReportFilters;
use App\Filament\Widgets\Reports\SurveyAnswers;
use App\Filament\Widgets\Reports\SurveyScoresOverview;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/**
 * La encuesta de una pregunta: la nota del período, mes por mes y por doctor, y cada respuesta. Las notas de 6 o
 * menos van primero hasta que alguien anota que llamó.
 */
class SurveyReport extends BaseDashboard
{
    use HasReportFilters;

    protected static string $routePath = 'encuesta';

    protected static ?string $title = 'Encuesta';

    protected static ?string $navigationParentItem = 'Reportes';

    protected static ?int $navigationSort = 3;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFaceSmile;

    public function getSubheading(): string
    {
        return 'Al día siguiente de la atención, por WhatsApp: «Del 0 al 10, ¿qué tan probable es que nos recomiendes?». Las notas de 6 o menos van primero hasta que alguien llama.';
    }

    public function getWidgets(): array
    {
        return [SurveyScoresOverview::class, SurveyAnswers::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
