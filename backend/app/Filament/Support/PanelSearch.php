<?php

namespace App\Filament\Support;

use App\Enums\AppointmentStatus;
use App\Filament\Pages\Agenda;
use App\Filament\Pages\CashClosing;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Treatment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Ctrl + K busca y también hace: arriba, lo que se puede hacer con lo escrito ("nueva cita", "llegó sin cita",
 * "cobrar", "nuevo paciente", "anotar gasto", "cerrar el día", ir a la agenda de una fecha como "mañana", "viernes"
 * o "25/11"); después, lo de siempre (pacientes, doctores, insumos, proveedores) con las próximas citas de los
 * pacientes que coinciden; y al final las pantallas del panel ("ajustes", "feriados", "deudas"). Sin IA: palabras y
 * fechas.
 */
final class PanelSearch extends DefaultGlobalSearchProvider
{
    /** Cuántas citas se muestran como mucho. */
    private const APPOINTMENTS = 5;

    /** Cuántas pantallas se muestran como mucho: con una o dos letras coinciden muchas. */
    private const SCREENS = 6;

    /** Palabras que se escriben sin que digan nada de lo que se busca: "cierre de caja" busca "cierre" y "caja". */
    private const FILLER = ['a', 'al', 'de', 'del', 'el', 'en', 'la', 'las', 'los', 'para', 'por', 'un', 'una', 'y'];

    private const MONTHS = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];

    private const WEEKDAYS = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'domingo' => 7];

    public function getResults(string $query): GlobalSearchResults
    {
        $results = GlobalSearchResults::make();
        $actions = $this->actions($query);

        if ($actions !== []) {
            $results->category('Acciones', $actions);
        }

        $appointments = $this->appointments($query);

        // Las citas del paciente van junto a él, antes de los doctores, insumos y proveedores.
        foreach (parent::getResults($query)?->getCategories() ?? [] as $name => $found) {
            $results->category($name, $found);

            if ($name === PatientResource::getPluralModelLabel() && $appointments !== []) {
                $results->category('Próximas citas', $appointments);
                $appointments = [];
            }
        }

        if ($appointments !== []) {
            $results->category('Próximas citas', $appointments);
        }

        // Las pantallas van al final: lo que más se busca es un paciente, y sus resultados no bajan por una pantalla
        // que empieza con las mismas letras.
        $screens = $this->screens($query);

        if ($screens !== []) {
            $results->category('Pantallas', $screens);
        }

        return $results;
    }

    /**
     * Lo que se puede hacer con lo escrito: cada palabra tiene que ser el comienzo de una palabra de la acción. Primero
     * la fecha, después los atajos que coinciden por su nombre y al final los que coinciden por sus otras palabras
     * ("pago" es Cobrar).
     *
     * @return list<GlobalSearchResult>
     */
    private function actions(string $query): array
    {
        $words = self::words($query);
        $actions = [];

        if ($words === []) {
            return [];
        }

        if (Agenda::canAccess() && ($date = self::dateIn($query))) {
            $actions[] = new GlobalSearchResult(
                title: 'Ver la agenda del '.$date->translatedFormat('l j \d\e F'),
                url: Agenda::getUrl(['date' => $date->toDateString(), 'mode' => 'day']),
                details: ['Ir a' => $date->isToday() ? 'Hoy' : ($date->isTomorrow() ? 'Mañana' : ucfirst($date->translatedFormat('l')))],
            );
        }

        $typed = self::withoutFiller($words);
        $letters = mb_strlen(implode('', $typed));

        // Con una letra no sale ningún atajo y con dos solo cuenta el nombre ("co" es Cobrar): así el comienzo de un
        // nombre ("re" de Renato, "pa" de Paola) no llena de acciones la lista antes que los pacientes.
        return [
            ...$actions,
            ...collect($letters < 2 ? [] : self::shortcuts())
                ->where('allowed', true)
                ->map(fn (array $shortcut): array => [...$shortcut, 'rank' => self::rank($typed, $shortcut['title'], $letters < 3 ? '' : $shortcut['words'])])
                ->whereNotNull('rank')
                ->sortBy('rank')
                ->map(fn (array $shortcut): GlobalSearchResult => new GlobalSearchResult(title: $shortcut['title'], url: $shortcut['url'](), details: ['Abre' => $shortcut['opens']]))
                ->values()
                ->all(),
        ];
    }

    /**
     * Los atajos: lo que más se hace en el día, a un Ctrl + K de cualquier pantalla. Cada uno sale solo para quien
     * puede hacerlo. "words" son las otras palabras con que se lo busca, además de su nombre.
     *
     * @return list<array{title: string, words: string, opens: string, allowed: bool, url: Closure(): string}>
     */
    private static function shortcuts(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $canBook = Agenda::canAccess() && AppointmentResource::canCreate();

        return [
            [
                'title' => 'Nueva cita',
                'words' => 'agendar reservar separar dar hora',
                'opens' => 'La ventana para agendar, sobre la agenda',
                'allowed' => $canBook,
                'url' => fn (): string => AppointmentResource::newUrl(),
            ],
            [
                'title' => 'Llegó sin cita',
                'words' => 'paciente atender ahora walk in',
                'opens' => 'El primer hueco de hoy, y queda en sala',
                'allowed' => $canBook,
                'url' => fn (): string => Agenda::getUrl(['action' => 'walkIn']),
            ],
            [
                'title' => 'Cobrar',
                'words' => 'cobro registrar pago pagar',
                'opens' => 'La ventana para cobrar, en Caja',
                'allowed' => PaymentResource::canAccess() && $user->can('create', Payment::class),
                'url' => fn (): string => PaymentResource::getUrl('index', ['action' => 'registerPayment']),
            ],
            [
                'title' => 'Nuevo paciente',
                'words' => 'registrar crear agregar',
                'opens' => 'La ficha en blanco para registrarlo',
                'allowed' => PatientResource::canCreate(),
                'url' => fn (): string => PatientResource::getUrl('create'),
            ],
            [
                'title' => 'Anotar gasto',
                'words' => 'nuevo registrar egreso',
                'opens' => 'La ventana para anotarlo, en Gastos',
                'allowed' => ExpenseResource::canAccess() && ExpenseResource::canCreate(),
                'url' => fn (): string => ExpenseResource::getUrl('index', ['action' => 'create']),
            ],
            [
                'title' => 'Cerrar el día',
                'words' => 'cierre cuadrar cuadre arqueo',
                'opens' => 'El cierre de caja de hoy',
                'allowed' => CashClosing::canAccess(),
                'url' => fn (): string => CashClosing::getUrl(),
            ],
        ];
    }

    /**
     * Las pantallas que la persona puede abrir y que coinciden con lo escrito: primero las que coinciden por su
     * nombre ("caja" es Caja) y después las que coinciden por las palabras con que se las busca ("caja" también es
     * Cierre del día), en el orden del menú. Debajo del nombre, dónde está y para qué sirve: "Caja: Quién debe…";
     * si es una entrada del menú, "Menú: …".
     *
     * @return list<GlobalSearchResult>
     */
    private function screens(string $query): array
    {
        $words = self::withoutFiller(self::words($query));

        if (mb_strlen(implode('', $words)) < 2) {
            return [];
        }

        return collect(PanelScreens::forCurrentUser())
            ->map(fn (array $screen): array => [...$screen, 'rank' => self::rank($words, $screen['label'], $screen['words'])])
            ->whereNotNull('rank')
            ->sortBy('rank')
            ->take(self::SCREENS)
            ->map(fn (array $screen): GlobalSearchResult => new GlobalSearchResult(
                title: $screen['label'],
                url: $screen['url'],
                details: [$screen['in'] ?? 'Menú' => $screen['about']],
            ))
            ->values()
            ->all();
    }

    /**
     * Las próximas citas (de hoy en adelante, sin cerrar) de los pacientes con ese nombre, documento o celular. Abren
     * el panel de la cita sobre su día en la agenda.
     *
     * @return list<GlobalSearchResult>
     */
    private function appointments(string $query): array
    {
        if (mb_strlen(trim($query)) < 3 || ! AppointmentResource::canViewAny() || ! Agenda::canAccess()) {
            return [];
        }

        /** @var Builder<Appointment> $appointments */
        $appointments = AppointmentResource::getEloquentQuery();

        return $appointments
            ->with(['patient', 'treatment', 'doctor'])
            ->whereIn('patient_id', Patient::query()->search($query)->select('id'))
            ->whereIn('status', AppointmentStatus::open())
            ->where('starts_at', '>=', today())
            ->orderBy('starts_at')
            ->limit(self::APPOINTMENTS)
            ->get()
            ->map(function (Appointment $appointment): GlobalSearchResult {
                /** @var CarbonInterface $startsAt */
                $startsAt = $appointment->starts_at;
                /** @var AppointmentStatus $status */
                $status = $appointment->status;
                /** @var Patient $patient */
                $patient = $appointment->patient;
                /** @var Treatment $treatment */
                $treatment = $appointment->treatment;
                /** @var Doctor $doctor */
                $doctor = $appointment->doctor;

                return new GlobalSearchResult(
                    title: $patient->full_name.' · '.self::when($startsAt),
                    url: Agenda::getUrl([
                        'date' => $startsAt->toDateString(),
                        'mode' => 'day',
                        'action' => 'appointment',
                        'actionArguments' => ['id' => $appointment->getKey()],
                    ]),
                    details: [
                        'Tratamiento' => $treatment->name,
                        'Doctor' => $doctor->name,
                        'Estado' => $status->getLabel(),
                    ],
                );
            })
            ->values()
            ->all();
    }

    /** "Hoy 10:30", "Mañana 9:00" o "Lunes 23 de noviembre, 11:00". */
    private static function when(CarbonInterface $startsAt): string
    {
        return match (true) {
            $startsAt->isToday() => 'Hoy '.$startsAt->format('H:i'),
            $startsAt->isTomorrow() => 'Mañana '.$startsAt->format('H:i'),
            default => ucfirst($startsAt->translatedFormat('l j \d\e F')).', '.$startsAt->format('H:i'),
        };
    }

    /**
     * Una fecha escrita como se dice: "hoy", "mañana", "pasado mañana", "ayer", "viernes" (el próximo, o hoy si es
     * viernes), "25", "25/11", "25/11/2026", "2026-11-25", "25 de noviembre" o "25 nov". Puede ir con "ir a", "el",
     * "agenda del". Un día y mes sin año que ya pasó hace más de un mes es del año que viene.
     */
    public static function dateIn(string $query): ?CarbonImmutable
    {
        $text = preg_replace('/^(ir( a)?( la)?( agenda)?( del?| al)?|agenda( del?)?|ver( la agenda)?( del?)?|el|este|proximo)\s+/', '', implode(' ', self::words($query))) ?? '';
        $today = CarbonImmutable::today();

        return self::namedDay($text, $today) ?? self::numericDate($text, $today) ?? self::spelledDate($text, $today);
    }

    /** "hoy", "mañana", "pasado mañana", "ayer" o un día de la semana (el próximo, o hoy si es ese día). */
    private static function namedDay(string $text, CarbonImmutable $today): ?CarbonImmutable
    {
        $offsets = ['hoy' => 0, 'manana' => 1, 'pasado manana' => 2, 'ayer' => -1];

        return match (true) {
            array_key_exists($text, $offsets) => $today->addDays($offsets[$text]),
            array_key_exists($text, self::WEEKDAYS) => $today->addDays((self::WEEKDAYS[$text] - $today->dayOfWeekIso + 7) % 7),
            default => null,
        };
    }

    /**
     * "2026-11-25", "25/11/26", "25/11" o "25" (un día de este mes). Un número de más de dos cifras es un DNI o un
     * celular, no una fecha.
     */
    private static function numericDate(string $text, CarbonImmutable $today): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
            return self::safeDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (! preg_match('/^(\d{1,2})(?:[\/\-.](\d{1,2})(?:[\/\-.](\d{2}|\d{4}))?)?$/', $text, $m)) {
            return null;
        }

        return self::dated((int) $m[1], isset($m[2]) ? (int) $m[2] : $today->month, isset($m[3]) ? (int) str_pad($m[3], 4, '20', STR_PAD_LEFT) : null, $today);
    }

    /** "25 de noviembre", "25 nov" o "25 de noviembre de 2026": del mes basta con las tres primeras letras. */
    private static function spelledDate(string $text, CarbonImmutable $today): ?CarbonImmutable
    {
        if (! preg_match('/^(\d{1,2})\s+(?:de\s+)?([a-z]{3,})(?:\s+(?:del?\s+)?(\d{4}))?$/', $text, $m)) {
            return null;
        }

        $month = collect(self::MONTHS)->first(fn (int $number, string $name) => str_starts_with($name, $m[2]));

        return $month ? self::dated((int) $m[1], $month, isset($m[3]) ? (int) $m[3] : null, $today) : null;
    }

    private static function dated(int $day, int $month, ?int $year, CarbonImmutable $today): ?CarbonImmutable
    {
        $date = self::safeDate($year ?? $today->year, $month, $day);

        // "5/1" escrito en noviembre es el enero que viene, no el que pasó.
        if ($date !== null && $year === null && $date->lt($today->subMonth())) {
            $date = self::safeDate($today->year + 1, $month, $day);
        }

        return $date;
    }

    private static function safeDate(int $year, int $month, int $day): ?CarbonImmutable
    {
        return checkdate($month, $day, $year) && $year >= 2000 && $year <= 2100 ? CarbonImmutable::create($year, $month, $day) : null;
    }

    /**
     * Qué tan bien coincide lo escrito: 0 si coincide con el nombre, 1 si hace falta contar las otras palabras con que
     * se lo busca y null si no coincide.
     *
     * @param  list<string>  $typed
     */
    private static function rank(array $typed, string $name, string $otherWords): ?int
    {
        $name = implode(' ', self::words($name));

        return match (true) {
            self::matches($typed, $name) => 0,
            $otherWords !== '' && self::matches($typed, $name.' '.$otherWords) => 1,
            default => null,
        };
    }

    /**
     * Cada palabra escrita es el comienzo de alguna palabra de la acción: "nue", "cita nueva" o "llego" sirven.
     *
     * @param  list<string>  $words
     */
    private static function matches(array $words, string $keywords): bool
    {
        $known = explode(' ', $keywords);

        return collect($words)->every(fn (string $word) => collect($known)->contains(fn (string $keyword) => str_starts_with($keyword, $word)));
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function withoutFiller(array $words): array
    {
        return array_values(array_diff($words, self::FILLER));
    }

    /** @return list<string> Lo escrito en minúsculas, sin tildes ni signos. */
    private static function words(string $query): array
    {
        $plain = Str::of($query)->ascii()->lower()->replaceMatches('/[^a-z0-9\/\-.\s]+/', ' ')->squish()->toString();

        return $plain === '' ? [] : explode(' ', $plain);
    }
}
