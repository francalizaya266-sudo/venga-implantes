<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/**
 * "Configuración": lo que se deja listo una vez y se cambia de vez en cuando, en cuatro grupos (Consultorio, Catálogo,
 * Equipo y Textos). Cada pantalla dice su grupo con $navigationGroup; el doctor ve solo las que puede abrir.
 */
class SettingsHub extends SectionHub
{
    protected static ?string $title = 'Configuración';

    protected static ?string $slug = 'configuracion';

    protected static ?int $navigationSort = 7;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected ?string $subheading = 'Lo que se deja listo una vez y se cambia de vez en cuando.';
}
