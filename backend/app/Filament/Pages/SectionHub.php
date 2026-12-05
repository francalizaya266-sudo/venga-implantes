<?php

namespace App\Filament\Pages;

use App\Filament\Support\PanelScreens;
use BackedEnum;
use Filament\Clusters\Cluster;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;

use function Filament\Support\original_request;

/**
 * Una sección que se abre como una pantalla con sus opciones en tarjetas ("Configuración", "Página web") y no como una
 * lista dentro del menú. Con sus diez opciones abiertas, el menú medía más que la pantalla de una laptop, y Hoy, Agenda,
 * Pacientes y Caja quedaban fuera de vista. En el menú queda una sola entrada, marcada mientras se está en cualquiera de
 * sus pantallas; cada pantalla dice arriba de dónde viene, con el enlace para volver (HasSectionTrail).
 *
 * Es un "cluster" de Filament, pero las direcciones de sus pantallas no cambian (/panel/ajustes sigue siendo
 * /panel/ajustes) y no lleva el submenú de Filament: el menú de la sección son las tarjetas.
 */
abstract class SectionHub extends Cluster
{
    protected string $view = 'filament.pages.section-hub';

    protected static bool $shouldRegisterSubNavigation = false;

    /** Quien no puede abrir ninguna de sus pantallas tampoco abre la sección. */
    public static function canAccess(): bool
    {
        return static::canAccessClusteredComponents();
    }

    /** Filament lleva de frente a la primera pantalla de la sección; aquí se muestran todas. */
    public function mount(): void {}

    /**
     * Sin el submenú de Filament al costado: las tarjetas ya son el menú de la sección.
     *
     * @return array<NavigationItem>
     */
    public function getSubNavigation(): array
    {
        return [];
    }

    public static function prependClusterSlug(Panel $panel, string $slug): string
    {
        return $slug;
    }

    public static function prependClusterRouteBaseName(Panel $panel, string $name): string
    {
        return $name;
    }

    /**
     * La entrada del menú queda marcada en la sección y en todas sus pantallas, también las de adentro (la ficha de
     * un doctor).
     *
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        return array_map(
            fn (NavigationItem $item): NavigationItem => $item->isActiveWhen(fn (): bool => original_request()->routeIs(...self::routesInside())),
            parent::getNavigationItems(),
        );
    }

    /** @return list<string> */
    private static function routesInside(): array
    {
        return [
            static::getRouteName(),
            ...array_map(
                fn (string $screen): string => is_subclass_of($screen, Resource::class) ? $screen::getRouteBaseName().'.*' : $screen::getRouteName(),
                static::getClusteredComponents(),
            ),
        ];
    }

    /**
     * Las tarjetas de la sección en sus grupos, en el orden de siempre: solo las pantallas que la persona puede abrir.
     * El número que antes iba en el menú (lo que falta dejar listo en esa pantalla) va en la tarjeta, con palabras.
     *
     * @return array{groups: array<string, list<array{label: string, about: ?string, url: ?string, icon: string|BackedEnum|Htmlable|null, pending: ?string, pendingHint: ?string}>>}
     */
    protected function getViewData(): array
    {
        $groups = [];

        $items = collect($this->generateNavigationItems(static::getClusteredComponents()))
            ->filter(fn (NavigationItem $item): bool => $item->isVisible())
            ->sortBy(fn (NavigationItem $item): int => $item->getSort());

        foreach ($items as $item) {
            $group = $item->getGroup();
            $hint = $item->getBadgeTooltip();

            $groups[is_string($group) ? $group : ''][] = [
                'label' => (string) $item->getLabel(),
                // Filament le pone a cada entrada, como clave, la clase de su pantalla.
                'about' => PanelScreens::about($item->getKey()),
                'url' => $item->getUrl(),
                'icon' => $item->getIcon(),
                'pending' => self::pendingInWords($item->getBadge()),
                'pendingHint' => is_string($hint) ? $hint : null,
            ];
        }

        return ['groups' => $groups];
    }

    /** "Falta 1" o "Faltan 4": el número solo, sin el menú al lado, no decía de qué. */
    private static function pendingInWords(?string $count): ?string
    {
        return match (true) {
            blank($count) => null,
            ! ctype_digit($count) => $count,
            (int) $count === 1 => 'Falta 1',
            default => 'Faltan '.$count,
        };
    }
}
