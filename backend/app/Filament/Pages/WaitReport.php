<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\HasReportFilters;
use App\Filament\Widgets\Reports\WaitTimesOverview;
use App\Services\Reports\ReportAccess;
use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/**
 * Cuánto esperan los pacientes para pasar a consulta, por doctor y por día. Sale de lo que marca recepción al llegar
 * el paciente y al pasar, así que dice cuántas atenciones se pudieron medir.
 */
class WaitReport extends BaseDashboard
{
    use HasReportFilters;

    protected static string $routePath = 'espera';

    protected static ?string $title = 'Espera en sala';

    protected static ?string $navigationParentItem = 'Reportes';

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    /** «Por doctor» solo cuando hay doctores que comparar: el doctor y el consultorio de uno solo ven sus días. */
    public function getSubheading(): string
    {
        $by = ReportAccess::choosesDoctor(auth()->user()) ? 'por doctor y por día' : 'día por día';

        return "Cuánto esperan los pacientes para pasar a consulta, {$by}. Sale de lo que marca recepción: «Llegó» cuando entra el paciente y «Pasó a consulta» cuando pasa.";
    }

    public function getWidgets(): array
    {
        return [WaitTimesOverview::class];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
