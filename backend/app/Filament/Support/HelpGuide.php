<?php

namespace App\Filament\Support;

use App\Filament\Pages\Settings;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Lo que sale al tocar "?" arriba (App\Livewire\PanelHelp): el video del manual del puesto de cada uno, con sus partes
 * para saltar a la que hace falta; respuestas cortas a lo que más se pregunta, cada una con el minuto del video donde
 * se ve; y cinco pasos para la primera semana.
 *
 * Los videos pesan demasiado para ir dentro del sistema: se suben a YouTube (como "No listado"), a Google Drive o a
 * otra dirección, y el enlace se pega en Ajustes › Ayuda. Las partes son los capítulos con que se grabaron.
 *
 * @phpstan-type Player array{kind: 'youtube'|'drive'|'file'|'link', src: string, seekable: bool}
 * @phpstan-type Chapter array{at: int, time: string, title: string}
 * @phpstan-type Video array{title: string, length: string, chapters: list<Chapter>, player: Player|null}
 * @phpstan-type Answer array{question: string, answer: string, video: string|null, at: int, cue: string|null}
 * @phpstan-type AnswerGroup array{title: string, answers: list<Answer>}
 */
final class HelpGuide
{
    /** La ventana de la ayuda: el "?" de arriba la abre con este nombre. */
    public const MODAL_ID = 'panel-help';

    /**
     * Cada video del manual: su título, cuánto dura y sus partes (segundo en que empieza => título), tal como se grabaron.
     *
     * @var array<string, array{title: string, seconds: int, chapters: array<int, string>}>
     */
    public const VIDEOS = [
        'reception' => [
            'title' => 'Manual de recepción',
            'seconds' => 1142,
            'chapters' => [0 => 'Inicio', 32 => 'Entrar al panel', 90 => 'La pantalla Hoy', 161 => 'Recibir pacientes', 294 => 'Agendar una cita', 433 => 'Cobrar', 510 => 'La agenda', 746 => 'Pacientes', 892 => 'Caja y cierre del día', 981 => 'Avisos por WhatsApp', 1021 => 'Inventario', 1080 => 'Tu perfil y otros atajos'],
        ],
        'doctor' => [
            'title' => 'Manual del doctor',
            'seconds' => 886,
            'chapters' => [0 => 'Inicio', 28 => 'Entrar y tu pantalla Hoy', 97 => 'Empezar la atención', 247 => 'Motivo y examen', 310 => 'El odontograma', 391 => 'Diagnóstico y plan', 466 => 'Indicaciones y receta', 525 => 'Terminar la atención', 639 => 'La historia clínica', 719 => 'Atenciones, presupuestos y laboratorio', 763 => 'Tu agenda y tus bloqueos', 809 => 'Configuración y tu perfil'],
        ],
        'admin' => [
            'title' => 'Manual de administración',
            'seconds' => 694,
            'chapters' => [0 => 'Inicio', 37 => 'Tu pantalla Hoy', 154 => 'Puesta a punto', 190 => 'Ajustes del consultorio', 275 => 'Copias de seguridad e historial', 342 => 'Doctores y usuarios', 431 => 'Tratamientos y textos', 492 => 'Reportes', 565 => 'La página web', 622 => 'Campañas, casos y opiniones'],
        ],
        'patient' => [
            'title' => 'Lo que ve el paciente en la web',
            'seconds' => 612,
            'chapters' => [0 => 'Inicio', 26 => 'La página de inicio', 122 => 'Reservar una cita', 264 => 'Tu cita en Mi cuenta', 398 => 'Todo en Mi cuenta', 517 => 'Servicios, promociones y más'],
        ],
    ];

    /**
     * Lo que más se pregunta en cada puesto, con la respuesta corta y dónde se ve en el video (cuál y desde qué segundo).
     * Los nombres entre «» son los de los botones, tal cual.
     *
     * @var array<string, array{title: string, answers: list<array{question: string, answer: string, video?: string, at?: int}>}>
     */
    private const ANSWERS = [
        'reception' => [
            'title' => 'Recepción',
            'answers' => [
                [
                    'question' => '¿Cómo agendo una cita?',
                    'answer' => 'Toca «Nueva cita» en Hoy o en la Agenda (en la Agenda también puedes tocar una hora libre). Busca al paciente, o regístralo ahí mismo si es nuevo, elige el tratamiento y la hora, y toca «Agendar cita». El aviso para el paciente queda listo en Avisos.',
                    'video' => 'reception',
                    'at' => 294,
                ],
                [
                    'question' => '¿Cómo muevo una cita?',
                    'answer' => 'En la Agenda, arrastra la cita a su nueva hora, o ábrela y toca «Mover cita». Si ya lo hablaste con el paciente, marca «Ya lo acordé con el paciente»; si no, se prepara el aviso para que confirme.',
                    'video' => 'reception',
                    'at' => 510,
                ],
                [
                    'question' => '¿Qué hago si el doctor no puede venir un día?',
                    'answer' => 'Bloquea ese día: en la Agenda, «Más» › «Bloquear horario». Si había citas, toca «Avisar a los pacientes»: a cada uno le llega su enlace para elegir otro horario, y quien elige sale de ese día solo. A quien no tiene celular, o no elige, avísale tú.',
                ],
                [
                    'question' => '¿Cómo marco que llegó?',
                    'answer' => 'En Hoy, junto a su cita, toca «Llegó» y pasa a la sala de espera. Si vino sin cita, toca «Llegó sin cita»: se le da el primer hueco de hoy.',
                    'video' => 'reception',
                    'at' => 161,
                ],
                [
                    'question' => '¿Cómo cobro?',
                    'answer' => 'Toca «Cobrar» en Hoy o en la ficha del paciente. Elige cuánto paga y cómo (efectivo, Yape, Plin, tarjeta o transferencia) y toca «Cobrar» otra vez. Ahí mismo abres su constancia y agendas su próxima cita.',
                    'video' => 'reception',
                    'at' => 433,
                ],
                [
                    'question' => '¿Cómo le escribo por WhatsApp?',
                    'answer' => 'Abre su cita y toca «WhatsApp»: el mensaje sale ya escrito. Envíalo y, al volver al panel, responde si se envió. Los recordatorios de las citas se preparan solos en Avisos.',
                    'video' => 'reception',
                    'at' => 981,
                ],
                [
                    'question' => '¿Por qué un solo recordatorio para varios pacientes?',
                    'answer' => 'Cuando varios de una familia comparten el celular y tienen cita el mismo día, en Avisos sale un solo «Recordatorio de la familia» con las citas de todos. Lo envías una vez y su enlace abre Mi cuenta, donde confirma cada cita.',
                ],
                [
                    'question' => '¿Cómo sé si vio su presupuesto?',
                    'answer' => 'El presupuesto que envías por WhatsApp lleva un enlace que lo abre en su celular, con sus opciones. En Presupuestos y planes, debajo del estado, dice «lo vio hace 2 horas» o «no abrió el enlace». Si no lo abrió, mejor llámalo.',
                ],
                [
                    'question' => '¿Cómo cierro la caja?',
                    'answer' => 'Al final del día, entra a Caja › Cierre del día. Revisa lo que falta cobrar, cuenta el efectivo y toca «Cerrar el día».',
                    'video' => 'reception',
                    'at' => 892,
                ],
            ],
        ],
        'doctor' => [
            'title' => 'Atención',
            'answers' => [
                [
                    'question' => '¿Cómo empiezo la atención?',
                    'answer' => 'En Hoy, toca «Atender» en tu paciente. Se abre su atención con el odontograma de la vez anterior.',
                    'video' => 'doctor',
                    'at' => 97,
                ],
                [
                    'question' => '¿Cómo marco el odontograma?',
                    'answer' => 'En la atención, en Odontograma, toca la pieza y elige lo que encontraste. Cada toque se guarda solo.',
                    'video' => 'doctor',
                    'at' => 310,
                ],
                [
                    'question' => '¿Cómo hago el presupuesto?',
                    'answer' => 'Debajo del odontograma, en «Para el diagnóstico y el plan», deja lo que va y toca «Agregar al diagnóstico y al plan». Al terminar la atención queda listo para mostrarlo, imprimirlo o enviarlo por WhatsApp. También puedes hacer uno desde su ficha, con «Nuevo presupuesto».',
                    'video' => 'doctor',
                    'at' => 391,
                ],
                [
                    'question' => '¿Cómo le doy a elegir entre implante, puente o prótesis?',
                    'answer' => 'En su historia, en Presupuestos y planes, abre el menú del presupuesto y toca «Agregar otra opción»: viene con lo mismo, cambias lo que es distinto. Al imprimirlo o enviarlo salen todas juntas, lado a lado. El paciente firma la que elige y las demás quedan guardadas.',
                ],
                [
                    'question' => '¿Cómo le explico su tratamiento?',
                    'answer' => 'En la atención, toca «Mostrar» arriba y gira la pantalla hacia el paciente: ve lo que encontraste en palabras simples y su tratamiento, paso a paso.',
                ],
                [
                    'question' => '¿Cómo hago la receta?',
                    'answer' => 'En la atención, baja a Indicaciones y receta y toca «Agregar medicamento» por cada uno. Al terminar la atención salen «Imprimir receta» y «Enviar receta por WhatsApp».',
                    'video' => 'doctor',
                    'at' => 466,
                ],
                [
                    'question' => '¿Qué reviso antes de la cirugía del implante?',
                    'answer' => 'En la atención de la cirugía, arriba, está la lista de la cirugía: el consentimiento, la tomografía, la medicación previa y el implante a usar. Marca cada punto con un toque. Ya terminada la atención, toca «Informe de la cirugía» para imprimir la hoja con todo.',
                ],
                [
                    'question' => '¿Dónde dejo la tomografía?',
                    'answer' => 'No hace falta subirla: el centro de imágenes da un enlace para verla. En la historia, «Radiografías y fotos» › «Enlace de tomografía», pégalo. Queda a un toque, sin ocupar espacio, y en la lista de la cirugía sale «Abrir la tomografía».',
                ],
                [
                    'question' => '¿Cómo termino la atención?',
                    'answer' => 'Toca «Terminar atención». Arriba te queda lo que sigue: su presupuesto para que lo acepte, el aviso a recepción para que cobre y la fecha de su próxima sesión.',
                    'video' => 'doctor',
                    'at' => 525,
                ],
            ],
        ],
        'admin' => [
            'title' => 'Administración',
            'answers' => [
                [
                    'question' => '¿Cómo agrego a alguien del equipo?',
                    'answer' => 'Para recepción o administración: en Configuración › Usuarios, toca «Nuevo usuario» y ponle una contraseña temporal; al entrar, elige la suya. Un doctor se crea en Configuración › Doctores, con su acceso.',
                    'video' => 'admin',
                    'at' => 342,
                ],
                [
                    'question' => '¿Cómo cambio un precio?',
                    'answer' => 'En Configuración › Tratamientos, abre el tratamiento y cambia su precio.',
                    'video' => 'admin',
                    'at' => 431,
                ],
                [
                    'question' => '¿Dónde veo cuánto entró?',
                    'answer' => 'En Reportes ves el resumen del mes, y en Reportes › Ingresos, el detalle de lo cobrado.',
                    'video' => 'admin',
                    'at' => 492,
                ],
                [
                    'question' => '¿Están al día las copias de seguridad?',
                    'answer' => 'La copia de los datos se crea sola cada madrugada. En Configuración › Copias de seguridad ves la última y puedes crear una al momento.',
                    'video' => 'admin',
                    'at' => 275,
                ],
                [
                    'question' => '¿Qué nota le ponen los pacientes a su atención?',
                    'answer' => 'En Reportes › Encuesta, por doctor y por mes: es la pregunta del 0 al 10 que les llega al día siguiente. Quien pone 6 o menos te sale en la campana para que lo llames; después toca «Ya llamé» y anota qué se habló. La encuesta se enciende en Configuración › Ajustes, pestaña Avisos.',
                ],
                [
                    'question' => '¿Cuánto esperan los pacientes para pasar?',
                    'answer' => 'En Reportes › Espera en sala, por doctor y por día. La demora se cuenta desde la hora de la cita (o desde que llegó, si llegó tarde) hasta que pasa a consulta. Sale de lo que marca recepción: para que sea fiel, toca «Llegó» apenas entra el paciente.',
                ],
                [
                    'question' => '¿Cómo pongo el botón para reservar desde Google?',
                    'answer' => 'En Página web › Puesta a punto de la web, en «Reservar desde Google», están tu enlace para copiar y los pasos. Se hace una sola vez, en el perfil del consultorio en Google.',
                ],
                [
                    'question' => '¿Dónde pongo los videos de esta ayuda?',
                    'answer' => 'En Configuración › Ajustes, pestaña Ayuda: pega el enlace de cada video (YouTube o Google Drive).',
                ],
            ],
        ],
    ];

    /**
     * La primera semana de cada puesto, del segundo paso al quinto: el primero es ver su video (o, sin video, leer las
     * preguntas rápidas).
     *
     * @var array<string, list<string>>
     */
    private const FIRST_WEEK = [
        'reception' => [
            'Cada tarde, mira la agenda de mañana y escribe a quien no ha confirmado.',
            'Cuando llegue cada paciente, toca «Llegó»: su doctor ve que ya está en sala.',
            'Cobra con «Cobrar» y entrega la constancia.',
            'Antes de irte, cierra la caja en Caja › Cierre del día.',
        ],
        'doctor' => [
            'Empieza cada atención con «Atender», desde Hoy.',
            'Marca en el odontograma lo que encuentras, y en «Lo que se hizo», lo que hiciste.',
            'Explica el tratamiento con «Mostrar» y deja su presupuesto guardado.',
            'Cierra cada atención con «Terminar atención»: recepción cobra y agenda lo que sigue.',
        ],
        'admin' => [
            'Completa la Puesta a punto del consultorio, en Configuración: lo que falta sale ahí con su enlace.',
            'Crea las cuentas del equipo: recepción en Usuarios y cada doctor en Doctores.',
            'Revisa los tratamientos y sus precios en Configuración › Tratamientos.',
            'Al terminar la semana, mira Reportes y revisa que la copia de seguridad esté al día.',
        ],
    ];

    /** Para quién es la ayuda, debajo del título. */
    private const AUDIENCE = [
        'reception' => 'Para recepción',
        'doctor' => 'Para el doctor',
        'admin' => 'Para administración',
    ];

    /**
     * Todo lo que muestra la ayuda para esta persona: su video primero, sus preguntas (las de su puesto primero) y su
     * primera semana. El administrador ve también cómo cargar los videos.
     *
     * @return array{for: string, main: string, videos: array<string, Video>, groups: list<AnswerGroup>, firstWeek: list<string>, settingsUrl: string|null}
     */
    public static function for(User $user): array
    {
        $role = self::job($user);
        $videos = [];

        foreach ([$role, ...array_keys(self::VIDEOS)] as $key) {
            $videos[$key] ??= self::video($key);
        }

        $groups = array_values(array_filter([
            $user->isAdmin() ? 'admin' : null,
            $user->canSeeClinical() ? 'doctor' : null,
            $user->managesAllAgendas() ? 'reception' : null,
        ]));
        usort($groups, fn (string $a, string $b) => ($b === $role) <=> ($a === $role));

        return [
            'for' => self::AUDIENCE[$role],
            'main' => $role,
            'videos' => $videos,
            'groups' => array_map(fn (string $group) => self::group($group, $videos), $groups),
            'firstWeek' => [
                $videos[$role]['player'] !== null
                    ? 'Mira tu video completo ('.$videos[$role]['length'].'). Después vuelve aquí a la parte que necesites.'
                    : 'Lee las preguntas rápidas de aquí arriba: es lo que más vas a hacer.',
                ...self::FIRST_WEEK[$role],
            ],
            'settingsUrl' => $user->isAdmin() ? Settings::getUrl(['tab' => Settings::HELP_TAB]) : null,
        ];
    }

    /** "Para recepción": para quién es la ayuda, debajo del título. */
    public static function audience(User $user): string
    {
        return self::AUDIENCE[self::job($user)];
    }

    /**
     * Cómo se ve un enlace pegado en Ajustes › Ayuda: YouTube y Drive dentro de la ayuda (YouTube desde la parte
     * tocada; Drive siempre desde el inicio), un archivo de video en el reproductor del navegador y cualquier otra
     * dirección en otra pestaña. Sin enlace, o si no es una dirección web, no hay video.
     *
     * @return Player|null
     */
    public static function player(?string $url): ?array
    {
        $url = trim((string) $url);

        if (! in_array(Str::lower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || blank(parse_url($url, PHP_URL_HOST))) {
            return null;
        }

        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:[^#]*&)?v=|embed/|shorts/|live/)|youtu\.be/)([\w-]{11})~i', $url, $match)) {
            return ['kind' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/'.$match[1], 'seekable' => true];
        }

        if (preg_match('~^https?://drive\.google\.com/(?:file/d/([\w-]+)|(?:open|uc)\?(?:[^#]*&)?id=([\w-]+))~i', $url, $match)) {
            return ['kind' => 'drive', 'src' => 'https://drive.google.com/file/d/'.($match[1] ?: $match[2]).'/preview', 'seekable' => false];
        }

        if (preg_match('~\.(mp4|m4v|webm|mov)$~i', (string) parse_url($url, PHP_URL_PATH))) {
            return ['kind' => 'file', 'src' => $url, 'seekable' => true];
        }

        return ['kind' => 'link', 'src' => $url, 'seekable' => false];
    }

    /** Los nombres de los botones («Cobrar») resaltados como botones, para encontrarlos en la pantalla. */
    public static function emphasize(string $text): HtmlString
    {
        return new HtmlString((string) preg_replace('/«([^»]+)»/u', '<b class="help-btn">$1</b>', e($text)));
    }

    /** "7:13": el minuto y segundo de una parte del video. */
    public static function time(int $seconds): string
    {
        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    /** El puesto de cada uno, con el nombre que llevan su video, sus respuestas y su primera semana. */
    private static function job(User $user): string
    {
        return match (true) {
            $user->isAdmin() => 'admin',
            $user->isDoctor() => 'doctor',
            default => 'reception',
        };
    }

    /** @return Video */
    private static function video(string $key): array
    {
        $video = self::VIDEOS[$key];
        $chapters = [];

        foreach ($video['chapters'] as $at => $title) {
            $chapters[] = ['at' => $at, 'time' => self::time($at), 'title' => $title];
        }

        $setting = Setting::get('help.video_'.$key);

        return [
            'title' => $video['title'],
            'length' => (int) round($video['seconds'] / 60).' min',
            'chapters' => $chapters,
            'player' => self::player(is_string($setting) ? $setting : null),
        ];
    }

    /**
     * Las respuestas de un puesto. La que se ve en un video cargado lleva cómo llegar a ese minuto: "Verlo en el video ·
     * 7:13", o "desde el minuto 7:13" si el video no salta solo a esa parte.
     *
     * @param  array<string, Video>  $videos
     * @return AnswerGroup
     */
    private static function group(string $key, array $videos): array
    {
        $answers = [];

        foreach (self::ANSWERS[$key]['answers'] as $answer) {
            $video = isset($answer['video']) && $videos[$answer['video']]['player'] !== null ? $answer['video'] : null;
            $at = $answer['at'] ?? 0;

            $answers[] = [
                'question' => $answer['question'],
                'answer' => $answer['answer'],
                'video' => $video,
                'at' => $at,
                'cue' => match (true) {
                    $video === null => null,
                    $videos[$video]['player']['seekable'] ?? false => 'Verlo en el video · '.self::time($at),
                    default => 'Verlo en el video, desde el minuto '.self::time($at),
                },
            ];
        }

        return ['title' => self::ANSWERS[$key]['title'], 'answers' => $answers];
    }
}
