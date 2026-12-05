<?php

namespace App\Filament\Concerns;

use App\Filament\Pages\SectionHub;

/**
 * La pantalla que se abre desde las tarjetas de su sección (SectionHub) dice arriba de dónde viene, con el enlace para
 * volver: "Configuración › Tratamientos". Sus hermanas ya no están en el menú, así que ese es el camino de vuelta.
 */
trait HasSectionTrail
{
    /** @return array<string> */
    public function getBreadcrumbs(): array
    {
        /** @var class-string<SectionHub> $section */
        $section = static::getCluster();
        $screen = method_exists(static::class, 'getResource') ? static::getResource() : static::class;

        return [$section::getUrl() => (string) $section::getClusterBreadcrumb(), (string) $screen::getNavigationLabel()];
    }
}
