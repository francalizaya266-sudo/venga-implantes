<?php

namespace App\Filament\Pages;

use App\Enums\AppointmentOrigin;
use App\Filament\Concerns\HasSectionTrail;
use App\Filament\Forms\WebPhotoUpload;
use App\Filament\Pages\Concerns\EditsSettings;
use App\Filament\Support\CopyLink;
use App\Services\Web\ClinicInfo;
use App\Services\Web\OpeningHours;
use App\Services\Web\PublicImages;
use App\Services\Web\SetupChecklist;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Lo que la página web dice del consultorio: el inicio, el logo, las estrellas de Google, el botón para reservar desde
 * Google y los enlaces. Va en el grupo Página web, junto a campañas, casos y opiniones: la web se edita desde un solo lugar.
 *
 * @property-read Schema $form
 */
class WebSetup extends Page
{
    use EditsSettings, HasSectionTrail;

    /** Las pestañas en la dirección (?tab=…), con la clave que Filament les da por su nombre y el de la hoja. */
    public const HOME_TAB = 'inicio::data::tab';

    public const GOOGLE_TAB = 'google::data::tab';

    public const DIRECTIONS_TAB = 'como-llegar-y-redes::data::tab';

    /** Hay dos puestas a punto (la del consultorio y esta): el nombre dice cuál es, también en su tarjeta y en el buscador. */
    protected static ?string $title = 'Puesta a punto de la web';

    protected static ?string $slug = 'pagina-web';

    protected static ?string $cluster = WebHub::class;

    protected static ?int $navigationSort = 0;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    /** Cuántas cosas faltan para que la web dé confianza: se ve en su tarjeta de Página web sin tener que entrar. */
    public static function getNavigationBadge(): ?string
    {
        $missing = count(app(SetupChecklist::class)->missing());

        return $missing > 0 ? (string) $missing : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Lo que falta configurar para la web';
    }

    public function getSubheading(): string
    {
        return 'Lo que la página dice del consultorio. El horario de atención sale solo de los horarios de los doctores.';
    }

    protected static function settingKeys(): array
    {
        return [
            'web.tagline' => 'string',
            'web.headline' => 'string',
            'web.intro' => 'string',
            'web.about' => 'string',
            'web.hero_image' => 'string',
            'web.logo' => 'string',
            'clinic.maps_url' => 'string',
            'clinic.reviews_url' => 'string',
            SetupChecklist::GOOGLE_BOOKING => 'bool',
            'clinic.google_rating' => 'rating',
            'clinic.google_reviews_count' => 'optional_int',
            'clinic.instagram' => 'string',
            'clinic.facebook' => 'string',
            'clinic.tiktok' => 'string',
            'clinic.hours_note' => 'string',
        ];
    }

    protected function savedMessage(): string
    {
        return 'Página web guardada';
    }

    /**
     * El enlace que va en el botón «Reserva» del perfil de Google: la reserva de la web, marcada para que esas citas
     * salgan como llegadas por Google en Reportes y a ese paciente no se le pregunte cómo nos encontró.
     */
    public static function googleBookingLink(): string
    {
        return route('site.booking', ['origen' => AppointmentOrigin::Google->value]);
    }

    /** El horario que la web ya muestra, en una línea, para que la nota solo agregue lo que falta. */
    private static function hoursOnTheWeb(): string
    {
        $hours = OpeningHours::fromSchedules();

        if ($hours->isEmpty()) {
            return 'La web todavía no muestra ningún horario: ponlo en la ficha de cada doctor. Esta nota va debajo.';
        }

        $lines = collect($hours->lines())
            ->reject(fn (array $line) => $line['hours'] === ['Cerrado'])
            ->map(fn (array $line) => $line['days'].' '.implode(' y ', $line['hours']))
            ->implode('; ');

        return "La web ya muestra el horario de los doctores ({$lines}). Esta nota va debajo, para lo que el horario no dice.";
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Lo que falta para que la web dé confianza, cada cosa con su enlace. Desaparece cuando está todo.
                View::make('filament.pages.setup-checklist')
                    ->viewData(fn () => ['items' => app(SetupChecklist::class)->items()])
                    ->visible(fn () => app(SetupChecklist::class)->missing() !== []),
                // Tres pestañas en vez de una hoja de 3,103 píxeles: cada tema a un clic, y la lista de arriba lleva a
                // la pestaña de lo que falta.
                Tabs::make('Puesta a punto')
                    ->contained(false)
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Inicio')
                            ->icon(Heroicon::OutlinedHome)
                            ->schema([
                                Section::make('Inicio')
                                    ->id('inicio')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('web.tagline')
                                            ->label('Frase arriba del título')
                                            ->maxLength(40)
                                            ->helperText('Opcional, y mejor un dato que un lema (por ejemplo, desde qué año atienden). Sale en mayúsculas, arriba del título y junto al aviso de si está abierto, que se pone solo. Vacía = no sale.')
                                            ->columnSpanFull(),
                                        // Vacíos, el título y la frase son los del sistema, con la ciudad de Ajustes: si la ciudad cambia, cambian solos.
                                        TextInput::make('web.headline')
                                            ->label('Título del inicio')
                                            ->maxLength(60)
                                            ->placeholder(fn () => app(ClinicInfo::class)->defaultHeadline())
                                            ->helperText(fn () => 'Corto: que entre en dos líneas en el celular. Vacío = «'.app(ClinicInfo::class)->defaultHeadline().'».'),
                                        Textarea::make('web.intro')
                                            ->label('Frase bajo el título')
                                            ->rows(2)
                                            ->maxLength(220)
                                            ->placeholder(fn () => app(ClinicInfo::class)->defaultIntro())
                                            ->helperText(fn () => 'Vacía = «'.rtrim(app(ClinicInfo::class)->defaultIntro(), '.').'».'),
                                        Textarea::make('web.about')
                                            ->label('Sobre el consultorio')
                                            ->rows(4)
                                            ->maxLength(1200)
                                            ->helperText('Quiénes son y cómo atienden. Abre la página Equipo; sin doctores publicados, sale en el inicio.')
                                            ->columnSpanFull(),
                                        WebPhotoUpload::make('web.hero_image', 'inicio')
                                            ->label('Foto del inicio')
                                            ->imageEditor()
                                            ->helperText('Una foto real del doctor en el consultorio o del equipo, horizontal. Sale en la portada del inicio, en lugar del implante: en computadora, a la derecha del título. Sin ella, sale la foto del primer doctor del equipo, si la tiene. También sale arriba de las demás páginas (Servicios, Equipo, Contacto, Reservar cita…) que no tienen foto propia; la de cada una se pone en Página web › Textos de las páginas.')
                                            ->columnSpanFull(),
                                        // El logo se guarda tal cual (PNG con fondo transparente, JPG o WebP): no se pasa a JPG como las fotos.
                                        FileUpload::make('web.logo')
                                            ->label('Logo')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->disk(PublicImages::DISK)
                                            ->directory('marca')
                                            ->visibility('public')
                                            ->maxSize(2 * 1024)
                                            ->helperText('Sale arriba en la página web y en este panel, en lugar del nombre. Mejor en PNG con fondo transparente. Si lo quitas, vuelve el nombre.')
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tab::make('Google')
                            ->icon(Heroicon::OutlinedStar)
                            ->schema([
                                Section::make('Opiniones en Google')
                                    ->id('opiniones')
                                    ->description('Las estrellas salen en el inicio, con enlace a las opiniones.')
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('clinic.reviews_url')
                                            ->label('Enlace a sus opiniones en Google')
                                            ->url()
                                            ->helperText('También va en el WhatsApp con que recepción pide su opinión a los pacientes que vienen seguido y están al día. Sin enlace, no se pide.')
                                            ->columnSpanFull(),
                                        TextInput::make('clinic.google_rating')
                                            ->label('Puntaje en Google')
                                            ->placeholder('4,9')
                                            ->rule(fn () => function (string $attribute, $value, $fail) {
                                                if (filled($value) && self::rating($value) === null) {
                                                    $fail('Escribe un puntaje de 1 a 5, por ejemplo 4,9.');
                                                }
                                            })
                                            ->helperText('Cópialo tal como sale en Google. Vacío = no se muestran estrellas.'),
                                        TextInput::make('clinic.google_reviews_count')
                                            ->label('Cantidad de opiniones en Google')
                                            ->numeric()
                                            ->integer()
                                            ->minValue(1)
                                            ->suffix('opiniones'),
                                    ]),
                                // El botón se pone en Google y no por sistema (Google no deja hacerlo así): aquí va el enlace listo
                                // para copiar, los pasos y la marca de que ya está, para que salga de la lista de lo que falta.
                                Section::make('Reservar desde Google')
                                    ->id('reservar-desde-google')
                                    ->description('Quien busca el consultorio en Google o en Google Maps ve el botón «Reservar» y llega directo a la reserva de la web. Se pone una sola vez, en el perfil del consultorio en Google.')
                                    ->schema([
                                        TextEntry::make('google_booking_link')
                                            ->label('El enlace para el botón')
                                            ->state(fn () => self::googleBookingLink())
                                            ->copyable()
                                            ->copyMessage('Enlace copiado')
                                            ->helperText('Las citas que lleguen por ese botón salen como «Google» en Reportes, en «Origen de las citas».'),
                                        TextEntry::make('google_booking_only_here')
                                            ->label('Solo funciona en esta computadora')
                                            ->hiddenLabel()
                                            ->state('Este enlace es de esta computadora y Google no puede abrirlo. Abre el panel con su dirección de internet y copia el enlace de ahí.')
                                            ->color('warning')
                                            ->visible(fn () => CopyLink::isOnlyOnThisComputer(self::googleBookingLink())),
                                        TextEntry::make('google_booking_steps')
                                            ->label('Cómo ponerlo')
                                            ->state([
                                                'Entra a business.google.com con la cuenta de Google que administra el perfil del consultorio.',
                                                'Toca «Reserva». Si lo haces desde Google Maps, toca «Editar perfil» y después «Reserva».',
                                                'Toca «Agregar vínculo», pega el enlace y toca «Guardar».',
                                                'Si ya había otro enlace para reservar, toca «Establecer vínculo preferido» y elige este.',
                                            ])
                                            ->listWithLineBreaks()
                                            ->bulleted()
                                            ->extraAttributes(['class' => 'is-steps']),
                                        Actions::make([
                                            Action::make('copyGoogleBookingLink')
                                                ->label('Copiar el enlace')
                                                ->icon(Heroicon::OutlinedClipboardDocument)
                                                // Celeste suave: el botón relleno de esta pantalla es "Guardar".
                                                ->extraAttributes(['class' => 'tonal-step'], merge: true)
                                                ->alpineClickHandler(fn () => CopyLink::js(self::googleBookingLink())),
                                            Action::make('openGoogleBusiness')
                                                ->label('Abrir mi perfil de Google')
                                                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                                ->color('gray')
                                                ->url('https://business.google.com/')
                                                ->openUrlInNewTab(),
                                        ])->key('googleBookingActions'),
                                        Toggle::make(SetupChecklist::GOOGLE_BOOKING)
                                            ->label('Ya lo puse en Google')
                                            ->helperText('El sistema no puede ver tu perfil de Google: márcalo tú y deja de salir en la lista de lo que falta.'),
                                    ]),
                            ]),
                        Tab::make('Cómo llegar y redes')
                            ->icon(Heroicon::OutlinedMapPin)
                            ->schema([
                                Section::make('Cómo llegar y redes')
                                    ->id('como-llegar')
                                    // El nombre, la dirección y los teléfonos que la web muestra se cambian en Ajustes: se llega con un enlace.
                                    ->description('La dirección y los teléfonos que salen en la web son los de Configuración › Ajustes.')
                                    ->headerActions([
                                        Action::make('clinicData')
                                            ->label('Nombre, dirección y teléfonos: en Ajustes')
                                            ->link()
                                            ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                                            ->url(fn () => Settings::getUrl()),
                                    ])
                                    ->columns(2)
                                    ->schema([
                                        TextInput::make('clinic.maps_url')
                                            ->label('Enlace de Google Maps')
                                            ->url()
                                            ->helperText('Para el botón "Cómo llegar". Vacío = se busca la dirección.'),
                                        // El horario de la web sale de los horarios de los doctores: se muestra aquí para que la nota
                                        // no lo repita a mano, solo diga lo que el horario no dice.
                                        TextInput::make('clinic.hours_note')
                                            ->label('Nota sobre el horario')
                                            ->placeholder('Feriados: con cita previa')
                                            ->helperText(fn () => self::hoursOnTheWeb()),
                                        TextInput::make('clinic.instagram')
                                            ->label('Instagram')
                                            ->url()
                                            ->placeholder('https://instagram.com/…'),
                                        TextInput::make('clinic.facebook')
                                            ->label('Facebook')
                                            ->url()
                                            ->placeholder('https://facebook.com/…'),
                                        TextInput::make('clinic.tiktok')
                                            ->label('TikTok')
                                            ->url()
                                            ->placeholder('https://tiktok.com/@…'),
                                    ]),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }
}
