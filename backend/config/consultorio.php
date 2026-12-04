<?php

/*
| Valores por defecto del consultorio. Todo lo que está en "defaults" se puede
| cambiar desde el panel (tabla settings) sin tocar código.
*/

return [

    'defaults' => [
        'clinic' => [
            'name' => env('APP_NAME', 'Clínica Vega Implant'),
            'whatsapp' => env('CLINIC_WHATSAPP', '+51918874568'),
            'address' => 'Jr. Apurímac 648',
            // Distrito o ciudad: Google lo usa para "dentista en …".
            'district' => 'Juliaca',
            // Sale al pie de las recetas.
            'slogan' => 'Tu sonrisa, nuestra pasión',
            // Razón social y RUC: salen en las hojas impresas, bajo el nombre.
            'legal_name' => null,
            'ruc' => null,
            'phone' => null,
            'email' => null,
            // Enlace de Google Maps del consultorio ("Cómo llegar") y de sus opiniones en Google.
            'maps_url' => null,
            'reviews_url' => null,
            // Puntaje y cantidad de opiniones en Google, copiados a mano (sale con estrellas en el inicio).
            'google_rating' => null,
            'google_reviews_count' => null,
            'instagram' => null,
            'facebook' => null,
            'tiktok' => null,
            // Feriados, horario de verano u otra aclaración bajo el horario de atención.
            'hours_note' => null,
        ],

        // Textos de la página de inicio.
        'web' => [
            // La frase corta que va arriba del título del inicio. Viene vacía (un lema no le dice nada al paciente) y así no sale.
            'tagline' => null,
            // El título y la frase bajo él. Vacíos, salen "Implantes y odontología en Juliaca" y "Tu dentista en
            // Juliaca. Reserva en 2 minutos.", con la ciudad de arriba (App\Services\Web\ClinicInfo).
            'headline' => null,
            'intro' => null,
            'about' => null,
            // Foto real del consultorio o del equipo, arriba del inicio.
            'hero_image' => null,
            // Ya pusieron el enlace de la reserva en el botón «Reserva» de su perfil de Google (Página web › Puesta a
            // punto): lo marcan a mano, porque el sistema no ve el perfil de Google.
            'google_booking' => false,
            // El encabezado y la franja de cierre de cada página (Página web › Textos de las páginas). En el título,
            // la última palabra sale en azul; para elegir otra parte se encierra entre asteriscos. La frase corta sobre
            // el título (kicker) viene vacía: el título ya dice qué hay y un lema encima solo suma ruido.
            'pages' => [
                // El cierre del inicio y de las páginas que no tienen el suyo.
                'inicio' => [
                    'closing_title' => 'Tu salud bucal, en buenas manos',
                    'closing_text' => 'Reserva tu cita hoy y luce una sonrisa saludable.',
                ],
                'servicios' => [
                    'kicker' => null,
                    'title' => 'Nuestros servicios',
                    'lead' => 'Cuánto dura cada uno y desde cuánto cuesta. El precio exacto te lo da el doctor en tu evaluación, antes de empezar, y se paga en el consultorio.',
                    'photo' => null,
                    'closing_title' => '¿Listo para cuidar tu sonrisa?',
                    'closing_text' => 'Reserva tu cita en línea y te confirmamos por WhatsApp.',
                ],
                'equipo' => [
                    'kicker' => null,
                    'title' => 'Nuestro equipo',
                    'lead' => 'Conoce a quienes te atienden: su especialidad, su formación y su número de colegiatura.',
                    'photo' => null,
                    // Lo que distingue al equipo, en una franja bajo los doctores. Un punto sin título no sale: vienen vacíos,
                    // porque la colegiatura y los estudios ya van en cada doctor y un adjetivo ("Compromiso") no informa.
                    'value1_title' => null,
                    'value1_text' => null,
                    'value2_title' => null,
                    'value2_text' => null,
                    'value3_title' => null,
                    'value3_text' => null,
                    'value4_title' => null,
                    'value4_text' => null,
                    'closing_title' => 'Reserva tu cita con nuestro equipo',
                    'closing_text' => 'Estamos listos para cuidar de tu sonrisa.',
                ],
                'contacto' => [
                    'kicker' => null,
                    'title' => 'Contácta*nos*',
                    'lead' => 'Escríbenos, llámanos o visítanos. Con gusto resolvemos tus dudas y reservamos tu cita.',
                    'photo' => null,
                    'closing_title' => 'Reserva tu cita hoy',
                    'closing_text' => 'Elige el día y la hora en línea; te confirmamos por WhatsApp.',
                ],
                'preguntas' => [
                    'kicker' => null,
                    'title' => 'Preguntas frecuentes',
                    'lead' => 'Encuentra aquí las respuestas a las dudas más comunes sobre nuestros servicios y tus citas.',
                    'photo' => null,
                    'closing_title' => '¿No encontraste tu respuesta?',
                    'closing_text' => 'Escríbenos y con gusto te ayudamos.',
                ],
                'promociones' => [
                    'kicker' => null,
                    'title' => 'Promociones',
                    'lead' => 'Las promociones se aplican al pagar en el consultorio. Reserva desde aquí y el código queda guardado en tu cita.',
                    'photo' => null,
                ],
                'casos' => [
                    'kicker' => null,
                    'title' => 'Antes y después',
                    'lead' => 'Resultados de pacientes que nos autorizaron a mostrar sus fotos. Cada caso es distinto: en tu evaluación el doctor te dice qué puedes esperar.',
                    'photo' => null,
                ],
                'opiniones' => [
                    'kicker' => null,
                    'title' => 'Opiniones de pacientes',
                    'lead' => 'Copiadas tal como las escribieron nuestros pacientes.',
                    'photo' => null,
                ],
                'cuenta' => [
                    'kicker' => null,
                    'title' => 'Mi cuenta',
                    'lead' => 'Consulta las citas de tu familia, cambia el horario o cancela, y revisa tus pagos.',
                    'photo' => null,
                    'closing_title' => '¿Necesitas una nueva cita?',
                    'closing_text' => 'Reserva en línea en pocos pasos.',
                ],
                // Mientras se reserva, el cierre ofrece ayuda por WhatsApp en vez de invitar a reservar.
                'reservar' => [
                    'kicker' => null,
                    'title' => 'Reservar cita',
                    'lead' => 'Elige el servicio, el día y la hora que prefieras. Te confirmamos por WhatsApp.',
                    'photo' => null,
                    'closing_title' => '¿Necesitas ayuda?',
                    'closing_text' => 'Escríbenos por WhatsApp y te ayudamos con tu reserva.',
                ],
            ],
        ],

        'agenda' => [
            // Limpieza y esterilización entre citas.
            'buffer_minutes' => 10,
            // Cada cuántos minutos se ofrecen horarios cuando no hay citas cerca.
            'slot_step_minutes' => 15,
            // Huecos menores a esto se consideran tiempo perdido.
            'min_useful_gap_minutes' => 30,
        ],

        'booking' => [
            // Anticipación mínima para reservar desde la web.
            'min_lead_minutes' => 120,
            // Hasta cuántos días adelante se puede reservar en la web.
            'horizon_days' => 45,
            // La web ofrece solo horas "redondas": cada 15 (9:00, 9:15…) o cada 30 minutos (9:00, 9:30…).
            'web_slot_step_minutes' => 15,
            'max_web_appointments_per_patient' => 2,
            'max_web_appointments_per_phone' => 6,
            // Cambio automático si faltan más de estas horas (nivel 1).
            'self_reschedule_min_hours' => 24,
            // El paciente cancela solo hasta estas horas antes.
            'self_cancel_min_hours' => 12,
            'max_reschedule_options' => 3,
        ],

        // La encuesta de una pregunta al día siguiente de la atención. Viene encendida cuando los avisos salen solos: a
        // mano, recepción tendría que enviarla una por una (se puede encender igual en Ajustes › Avisos).
        'surveys' => [
            'enabled' => env('WHATSAPP_DRIVER', 'click_to_chat') === 'cloud_api',
        ],

        // Las horas de los avisos. Se cambian en Ajustes › Avisos; lo del .env es solo el valor con que nacen.
        'reminders' => [
            // Desde qué hora del día anterior (el último en que se atiende antes de la cita) queda listo el recordatorio.
            'day_before_at' => env('REMINDERS_AT', '09:00'),
            // A qué hora del día anterior una cita sin confirmar pasa a "llamar".
            'flag_unconfirmed_at' => env('FLAG_UNCONFIRMED_AT', '16:00'),
            // Cuántos días antes de que venza una cuota se prepara su aviso.
            'installment_days_before' => (int) env('INSTALLMENT_REMINDER_DAYS', 3),
        ],

        'backups' => [
            // Cuántas copias diarias de la base de datos se guardan en storage/app/private/respaldos. Se cambia en
            // Copias de seguridad; lo del .env es solo el valor con que nace.
            'keep' => (int) env('BACKUPS_KEEP', 14),
        ],

        'devices' => [
            // El celular deja de estar recordado tras estos días sin entrar; cada visita los renueva. Los navegadores
            // no guardan una cookie más de 400 días.
            'remember_days' => 400,
        ],

        'plans' => [
            // Días que vale el precio de un presupuesto sin aceptar (sale en la hoja y en el WhatsApp).
            'valid_days' => 30,
        ],

        'reports' => [
            // Si los doctores ven sus propias ganancias y gráficos (la administración siempre ve todo).
            'doctors_see_own' => false,
            // Meta de cobro del mes en soles, para la tarjeta de "Hoy". Null es sin meta.
            'monthly_goal' => null,
        ],

        // El QR de Yape y de Plin que se muestra al cobrar (ruta en el disco "web") y a nombre de quién está.
        'payments' => [
            'yape_qr' => null,
            'yape_holder' => null,
            'plin_qr' => null,
            'plin_holder' => null,
        ],

        'inventory' => [
            // Si al terminar una atención el doctor revisa los materiales que usó y salen del inventario.
            // Apagado, el inventario se mueve solo con lo que se anota a mano: compras, bajas y el conteo.
            'deduct_on_close' => true,
        ],

        'links' => [
            'appointment_link_days_after' => 2,
            'access_link_hours' => 72,
            // El enlace del presupuesto: más que lo que vale su precio, para que al abrirlo tarde diga que venció.
            'plan_link_days' => 60,
        ],

        'security' => [
            // La doble verificación del panel: además de la contraseña, el código del celular. El administrador la
            // apaga para todo el equipo en Ajustes › Seguridad, o para una sola persona en Usuarios.
            'double_check_required' => true,
        ],

        // El enlace de cada video del manual (YouTube, Google Drive o un archivo .mp4) que sale al tocar "?" arriba.
        // Los videos pesan demasiado para ir dentro del sistema: se suben aparte y se pegan en Ajustes › Ayuda.
        'help' => [
            'video_reception' => null,
            'video_doctor' => null,
            'video_admin' => null,
            'video_patient' => null,
        ],
    ],

    'backups' => [
        // Tamaño máximo de cada .zip de radiografías, fotos y firmas: si hay más, se baja en partes.
        'files_part_mb' => (int) env('BACKUPS_FILES_PART_MB', 200),
    ],

    'whatsapp' => [
        // click_to_chat: el panel abre WhatsApp con el mensaje escrito (etapa 1).
        // cloud_api: los avisos salen solos por la API oficial de Meta (etapa 2).
        'driver' => env('WHATSAPP_DRIVER', 'click_to_chat'),
        'cloud_api' => [
            'token' => env('WHATSAPP_CLOUD_TOKEN'),
            'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
            'version' => env('WHATSAPP_API_VERSION', 'v21.0'),
        ],
    ],

    // Avisos en el celular: los de las citas y cuotas también salen en la pantalla del paciente que los activó en
    // Mi cuenta. Las claves se crean una vez con `php artisan avisos:crear-claves`; sin ellas, la opción no aparece.
    // Solo funciona con la web en https (en local, en http://localhost).
    'push' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        // Cómo ubicar a quien envía si el servicio de avisos (Google, Apple, Mozilla) tiene un problema: la web o un correo.
        'subject' => env('VAPID_SUBJECT'),
    ],

    // Proxies en los que se confía para saber la IP real del paciente y si la conexión es HTTPS. En Azure es el
    // proxy de la DMZ (10.20.3.4, ver infra/); vacío en un hosting compartido o en local. Varios, separados por coma.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Consulta de DNI (RENIEC por Decolecta): la lupa junto al DNI llena los nombres y apellidos del paciente.
    // Sin clave, la lupa no aparece y los nombres se escriben a mano.
    'dni_lookup' => [
        'token' => env('DNI_LOOKUP_TOKEN'),
        'url' => env('DNI_LOOKUP_URL', 'https://api.decolecta.com/v1/reniec/dni'),
    ],

];
