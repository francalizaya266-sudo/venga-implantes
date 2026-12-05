<?php

namespace App\Filament\Forms;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Filament\Forms\Components\Field;
use Throwable;

/**
 * La fecha de nacimiento en tres campos: día, mes y año, como en la reserva de la página web. El calendario del
 * navegador abría en el mes actual (llegar a 1985 tomaba decenas de toques) y en una computadora en inglés se leía
 * mes/día/año. El valor sigue siendo una sola fecha (aaaa-mm-dd), o nada si los tres campos están vacíos.
 */
class BirthDateInput extends Field
{
    /** Lo que vale el campo mientras falta el día, el mes o el año: así al guardar se avisa, en vez de perder la fecha. */
    public const INCOMPLETE = 'incompleta';

    /** @var list<string> */
    public const MONTHS = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    protected string $view = 'filament.forms.birth-date-input';

    protected function setUp(): void
    {
        parent::setUp();

        $this->afterStateHydrated(fn (BirthDateInput $component, mixed $state) => $component->state(self::dayFromSaved($state)));
        $this->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            if (($problem = self::problem($value)) !== null) {
                $fail($problem);
            }
        });
    }

    /** La fecha escrita, si los tres campos forman una fecha que existe; si no, null. */
    public static function date(mixed $state): ?CarbonImmutable
    {
        if ($state instanceof CarbonInterface) {
            return CarbonImmutable::instance($state)->startOfDay();
        }

        if (! is_string($state) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $state, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? CarbonImmutable::createStrict((int) $parts[1], (int) $parts[2], (int) $parts[3], 0, 0, 0)
            : null;
    }

    /** La fecha en que nació, si lo escrito se puede guardar: una fecha que existe, que ya pasó y con un año creíble. */
    public static function born(mixed $state): ?CarbonImmutable
    {
        return self::problem($state) === null ? self::date($state) : null;
    }

    /** Qué corregir en lo escrito, con las palabras que se leen en la pantalla; null si está bien o vacío. */
    public static function problem(mixed $state): ?string
    {
        if (blank($state)) {
            return null;
        }

        $date = self::date($state);

        return match (true) {
            $state === self::INCOMPLETE => 'Completa el día, el mes y el año, o deja los tres vacíos.',
            $date === null => 'Esa fecha no existe. Revisa el día y el mes.',
            $date->isFuture() => 'La fecha de nacimiento no puede ser futura.',
            $date->year < 1900 => 'Revisa el año. Va con sus cuatro cifras.',
            default => null,
        };
    }

    /** Lo guardado llega como fecha con hora: al campo le basta el día, en la hora del consultorio. */
    private static function dayFromSaved(mixed $state): ?string
    {
        if (blank($state)) {
            return null;
        }

        if (($date = self::date($state)) !== null) {
            return $date->format('Y-m-d');
        }

        try {
            return CarbonImmutable::parse($state)->setTimezone(config('app.timezone'))->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }
}
