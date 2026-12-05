<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Avisos de WhatsApp que prepara el sistema. Los textos se editan en el panel. */
enum MessageTemplateKey: string implements HasLabel
{
    case BookingConfirmation = 'booking_confirmation';
    case FirstWebBooking = 'first_web_booking';
    case AppointmentScheduled = 'appointment_scheduled';
    case Reminder = 'appointment_reminder';
    case FamilyReminder = 'family_reminder';
    case Rescheduled = 'appointment_rescheduled';
    case Cancelled = 'appointment_cancelled';
    case DayClosed = 'day_closed';
    case RescheduleApproved = 'reschedule_approved';
    case RescheduleRejected = 'reschedule_rejected';
    case AccessLink = 'access_link';
    case Prescription = 'prescription';
    case TreatmentPlan = 'treatment_plan';
    case WaitlistOffer = 'waitlist_offer';
    case InstallmentReminder = 'installment_reminder';
    case InstallmentOverdue = 'installment_overdue';
    case PlanFollowUp = 'plan_follow_up';
    case PlanNextSession = 'plan_next_session';
    case CheckupRecall = 'checkup_recall';
    case Birthday = 'birthday';
    case PaymentReceipt = 'payment_receipt';
    case ReviewRequest = 'review_request';
    case CampaignAnnouncement = 'campaign_announcement';
    case Aftercare = 'aftercare';
    case MissedVisit = 'missed_visit';
    case DaySummary = 'day_summary';
    case ImplantCard = 'implant_card';
    case SatisfactionSurvey = 'satisfaction_survey';

    /** Avisos que le dicen al paciente cuándo es su cita y con quién. */
    public const TELLS_THE_DATE = [
        self::Reminder,
        self::BookingConfirmation,
        self::FirstWebBooking,
        self::AppointmentScheduled,
        self::Rescheduled,
        self::RescheduleApproved,
    ];

    /** Avisos de que la cita cambió de horario: el nuevo reemplaza a los que todavía decían el horario anterior. */
    public const CHANGE_NOTICES = [
        self::Rescheduled,
        self::RescheduleApproved,
    ];

    /**
     * Avisos que dejan sin valor lo que se le dijo de la fecha: el nuevo reemplaza a los que todavía decían el horario
     * anterior (la confirmación, el recordatorio, otro cambio). Los de un cambio de horario y el que le pide elegir
     * otro porque ese día no se atiende.
     */
    public const REPLACE_THE_DATE = [
        ...self::CHANGE_NOTICES,
        self::DayClosed,
    ];

    /**
     * Avisos que también pueden salir en la pantalla del celular del paciente (y solo ahí, si así lo eligió): los de
     * sus citas y sus cuotas. Los enlaces para entrar, las recetas, los planes y lo que pide una respuesta siguen por
     * WhatsApp.
     */
    public const PHONE_NOTICES = [
        self::BookingConfirmation,
        self::AppointmentScheduled,
        self::Reminder,
        self::Rescheduled,
        self::RescheduleApproved,
        self::RescheduleRejected,
        self::Cancelled,
        self::InstallmentReminder,
        self::InstallmentOverdue,
    ];

    /** Avisos que se arman con una cita: además de los datos de su texto, saben llenar los demás datos de la cita. */
    private const ABOUT_AN_APPOINTMENT = [
        self::BookingConfirmation,
        self::FirstWebBooking,
        self::AppointmentScheduled,
        self::Reminder,
        self::Rescheduled,
        self::Cancelled,
        self::RescheduleApproved,
        self::RescheduleRejected,
        self::Aftercare,
        self::DayClosed,
    ];

    /** Los datos de la cita que cualquiera de esos avisos puede llevar, aunque su texto original no los use. */
    private const APPOINTMENT_DATA = ['tratamiento', 'cuando', 'fecha', 'hora', 'doctor', 'donde', 'precio', 'indicaciones', 'consultorio', 'paciente'];

    /** Donde empiezan los enlaces de ejemplo. En la vista previa se cambia por la dirección de la página web. */
    public const EXAMPLE_SITE = 'https://tu-pagina-web';

    /** @var array<string, string> Qué pone cada dato entre llaves. Donde un aviso lo usa para otra cosa, lo dice ownPlaceholderHelp(). */
    private const PLACEHOLDER_HELP = [
        'nombre' => 'el nombre de quien recibe el aviso',
        'paciente' => 'el nombre completo del paciente',
        'consultorio' => 'el nombre del consultorio',
        'donde' => '"Te esperamos en" y la dirección del consultorio. Si en Ajustes no hay dirección, no pone nada',
        'tratamiento' => 'el tratamiento de la cita',
        'fecha' => 'el día de la cita, como "lunes 16 de noviembre"',
        'hora' => 'la hora de la cita',
        'cuando' => 'el día contado desde hoy, como "de mañana lunes 16 de noviembre"',
        'doctor' => 'el nombre del doctor',
        'precio' => 'el precio del tratamiento y cómo se paga. Si el tratamiento no muestra su precio, no pone nada',
        'indicaciones' => 'lo que el tratamiento tiene escrito en "Antes de venir". Si está vacío, no pone nada',
        'cuidados' => 'lo que el tratamiento tiene escrito en "Cuidados después de la atención"',
        'enlace' => 'su enlace personal para confirmar, cambiar o cancelar la cita',
        'pacientes' => 'los nombres de quienes tienen cita, como "María, Rosa y Mateo"',
        'citas' => 'una línea por cita, con quién va, a qué y a qué hora, y el doctor que los atiende',
        'receta' => 'los medicamentos con sus indicaciones',
        'plan' => 'los procedimientos del plan con sus precios y las formas de pago',
        'total' => 'el total del presupuesto',
        'vigencia' => 'hasta cuándo vale el presupuesto. Si no tiene fecha, no pone nada',
        'hasta' => 'hasta cuándo vale',
        'cuota' => 'qué cuota es, como "cuota 2 de 6"',
        'monto' => 'el monto',
        'pendiente' => 'lo que falta hacer de su plan',
        'control' => 'el control que le toca, como "control y limpieza"',
        'medio' => 'cómo pagó: Yape, efectivo…',
        'numero' => 'el número de la constancia',
        'detalle' => 'lo que pagó, renglón por renglón',
        'saldo' => 'lo que le queda por pagar',
        'opinion' => 'el enlace para opinar en Google, el que está en Ajustes',
        'promocion' => 'el nombre de la promoción y lo que ofrece',
        'pagina' => 'el enlace a la página de la promoción',
        'que_paso' => '"No pudimos verte en tu cita de…" si faltó, o "Se canceló tu cita de…" si se canceló',
        'motivo' => 'por qué no se atiende, como "El Dr. Vega no podrá atender el lunes 7 de diciembre." Se escribe al avisar',
        'cobrado' => 'lo cobrado en el día, por medio de pago',
        'arqueo' => 'cómo salió el arqueo de caja',
        'cerro' => 'quién cerró la caja',
        'atendidos' => 'cuántos pacientes se atendieron',
        'faltas' => 'cuántos faltaron',
        'sin_cerrar' => 'cuántas citas quedaron sin cerrar',
        'descuentos' => 'los descuentos puestos antes de cobrar',
        'precios' => 'los precios cambiados y los descuentos al cobrar',
        'siguiente' => 'el siguiente día de atención',
        'sin_confirmar' => 'cuántas citas de ese día siguen sin confirmar',
        'implantes' => 'cada implante con su pieza, marca, medida, lote, serie, fecha y quién lo colocó',
        'encuesta' => 'el enlace donde responde la pregunta con un toque',
    ];

    /**
     * Un valor de ejemplo por dato, escrito como sale de verdad en el aviso: con eso se arma la vista previa al editar
     * un texto. El nombre y la dirección del consultorio no van aquí: son los de Ajustes (WhatsAppOutbox::example()).
     *
     * @var array<string, string>
     */
    private const PLACEHOLDER_EXAMPLES = [
        'nombre' => 'María',
        'paciente' => 'María Quispe Mamani',
        'tratamiento' => 'limpieza dental',
        'fecha' => 'lunes 16 de noviembre',
        'hora' => "4:00\u{00A0}p.\u{00A0}m.",
        'cuando' => 'de mañana lunes 16 de noviembre',
        'doctor' => 'Dra. Ana Torres',
        'precio' => 'Precio: desde S/ 120. Pagas en el consultorio con Yape, Plin, tarjeta o efectivo.',
        'indicaciones' => 'Antes de venir: ven con los dientes cepillados.',
        'cuidados' => "- Hoy no comas ni tomes nada con colorante.\n- Si sientes sensibilidad, usa pasta para dientes sensibles.",
        'enlace' => self::EXAMPLE_SITE.'/c/k3x9…',
        'pacientes' => 'María, Rosa y Mateo',
        'citas' => "• María: limpieza dental a las 4:00\u{00A0}p.\u{00A0}m.\n• Rosa: control de ortodoncia a las 4:30\u{00A0}p.\u{00A0}m.\n• Mateo: evaluación a las 5:00\u{00A0}p.\u{00A0}m.\nTodas con Dra. Ana Torres.",
        'receta' => "• Ibuprofeno 400 mg: 1 tableta cada 8 horas por 3 días\n• Clorhexidina 0.12 %: enjuague 2 veces al día por 7 días",
        'plan' => "• Limpieza dental: S/ 120.00\n• 2 resinas: S/ 300.00\nTotal: S/ 420.00",
        'total' => 'S/ 420.00',
        'vigencia' => ' (vale hasta el 30 de noviembre)',
        'hasta' => 'lunes 30 de noviembre',
        'cuota' => 'cuota 2 de 6',
        'monto' => 'S/ 250.00',
        'pendiente' => '2 resinas y 1 control',
        'control' => 'control y limpieza',
        'medio' => 'yape',
        'numero' => 'N.º 000128',
        'detalle' => '• Limpieza dental: S/ 120.00',
        'saldo' => 'Al día',
        'opinion' => 'https://g.page/r/tu-consultorio/review',
        'promocion' => 'Blanqueamiento de verano: 20 % de descuento.',
        'pagina' => self::EXAMPLE_SITE.'/promociones/blanqueamiento-de-verano',
        'que_paso' => 'No pudimos verte en tu cita de limpieza dental del lunes 16 de noviembre.',
        'motivo' => 'La Dra. Ana Torres no podrá atender el lunes 16 de noviembre.',
        'cobrado' => 'S/ 1,240.00 (Efectivo S/ 540.00 · Yape S/ 700.00)',
        'arqueo' => 'cuadra',
        'cerro' => 'Rosa Mamani',
        'atendidos' => '9',
        'faltas' => '1',
        'sin_cerrar' => '0',
        'descuentos' => 'ninguno',
        'precios' => 'ninguno',
        'siguiente' => 'martes 17',
        'sin_confirmar' => '2',
        'implantes' => '• Pieza 36: Neodent, 4.3 × 10 mm. Lote 2291, serie A1552. Colocado el 16/11/2026 por Dra. Ana Torres.',
        'encuesta' => self::EXAMPLE_SITE.'/e/k3x9…',
    ];

    /** Su {enlace} abre Mi cuenta, aunque el aviso sea de una cita: así entra directo a su cuenta y la maneja desde ahí. */
    public function opensMyAccount(): bool
    {
        return in_array($this, [self::AccessLink, self::FirstWebBooking, self::FamilyReminder], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::BookingConfirmation => 'Confirmación de reserva web',
            self::FirstWebBooking => 'Primera reserva web: su enlace de Mi cuenta',
            self::AppointmentScheduled => 'Cita programada por el consultorio',
            self::Reminder => 'Recordatorio de la cita',
            self::FamilyReminder => 'Recordatorio de la familia',
            self::Rescheduled => 'Cambio de horario',
            self::Cancelled => 'Cita cancelada por el consultorio',
            self::DayClosed => 'Elegir otro horario: ese día no se atiende',
            self::RescheduleApproved => 'Solicitud de cambio aprobada',
            self::RescheduleRejected => 'Solicitud de cambio no aprobada',
            self::AccessLink => 'Enlace de acceso a Mi cuenta',
            self::Prescription => 'Receta e indicaciones',
            self::TreatmentPlan => 'Plan de tratamiento (presupuesto)',
            self::WaitlistOffer => 'Horario libre para lista de espera',
            self::InstallmentReminder => 'Aviso de cuota por vencer',
            self::InstallmentOverdue => 'Cuota atrasada',
            self::PlanFollowUp => 'Presupuesto sin respuesta',
            self::PlanNextSession => 'Plan sin próxima cita',
            self::CheckupRecall => 'Le toca control',
            self::Birthday => 'Saludo de cumpleaños',
            self::PaymentReceipt => 'Constancia de pago',
            self::ReviewRequest => 'Pedido de opinión en Google',
            self::CampaignAnnouncement => 'Promoción a quien acepta recibirlas',
            self::Aftercare => 'Cuidados después de la atención',
            self::MissedVisit => 'Faltó o canceló y no tiene otra cita',
            self::DaySummary => 'Resumen del día para quien administra',
            self::ImplantCard => 'Carné de implantes',
            self::SatisfactionSurvey => 'Encuesta de una pregunta al día siguiente',
        };
    }

    /**
     * Los datos entre llaves que este aviso sabe llenar, cada uno con lo que pone: los de su texto original y, si se
     * arma con una cita, también los demás datos de la cita. Es lo que se explica al editar su texto.
     *
     * @return array<string, string> "{dato}" => qué pone.
     */
    public function placeholders(): array
    {
        preg_match_all('/\{(\w+)\}/', $this->defaultBody(), $used);
        $names = in_array($this, self::ABOUT_AN_APPOINTMENT, true) ? [...$used[1], ...self::APPOINTMENT_DATA] : $used[1];
        // El presupuesto ya no lo trae en su texto (va en el enlace), pero sigue sabiendo ponerlo.
        $names = $this === self::TreatmentPlan ? [...$names, 'plan'] : $names;
        $help = [...self::PLACEHOLDER_HELP, ...$this->ownPlaceholderHelp()];

        return collect($names)->unique()->mapWithKeys(fn (string $name) => ['{'.$name.'}' => $help[$name]])->all();
    }

    /**
     * Lo que en este aviso un dato pone distinto que en los demás: {fecha} es la de la cita, la de la cuota o la del pago.
     *
     * @return array<string, string>
     */
    private function ownPlaceholderHelp(): array
    {
        return match ($this) {
            self::AccessLink, self::FirstWebBooking => ['enlace' => 'su enlace personal para entrar a Mi cuenta'],
            self::FamilyReminder => [
                'enlace' => 'su enlace personal para entrar a Mi cuenta, donde confirma cada cita',
                'indicaciones' => 'lo que cada tratamiento tiene escrito en "Antes de venir", con el nombre de quien va. Si ninguno tiene, no pone nada',
            ],
            self::DayClosed => ['enlace' => 'su enlace personal, que abre directo «Cambiar el horario» de esa cita'],
            self::TreatmentPlan, self::PlanFollowUp => ['enlace' => 'su enlace personal para ver el presupuesto en su celular, con sus opciones si tiene. Así sabes si lo abrió'],
            self::WaitlistOffer => [
                'fecha' => 'el día del horario que se liberó',
                'hora' => 'la hora del horario que se liberó',
                'hasta' => 'hasta qué hora se le guarda ese horario',
            ],
            self::InstallmentReminder, self::InstallmentOverdue => [
                'plan' => 'el nombre de su plan de tratamiento',
                'fecha' => 'el día en que vence la cuota',
                'monto' => 'lo que falta pagar de esa cuota',
            ],
            self::PaymentReceipt => ['fecha' => 'el día del pago', 'monto' => 'cuánto pagó'],
            self::CampaignAnnouncement => ['hasta' => 'el último día de la promoción'],
            self::MissedVisit => ['tratamiento' => 'el tratamiento de la cita que perdió', 'fecha' => 'el día de esa cita'],
            self::DaySummary => ['fecha' => 'el día del resumen'],
            default => [],
        };
    }

    /**
     * Las palabras entre llaves de un texto que este aviso no sabe llenar (casi siempre, una mal escrita): saldrían
     * tal cual en el mensaje. Se avisa al editar el texto.
     *
     * @return list<string> Como están escritas: "{nonbre}".
     */
    public function unknownPlaceholders(string $body): array
    {
        preg_match_all('/\{\w+\}/', $body, $written);
        // La dirección sola: no se ofrece (para eso está {donde}), pero los avisos de una cita la siguen llenando.
        $known = [...array_keys($this->placeholders()), ...(in_array($this, self::ABOUT_AN_APPOINTMENT, true) ? ['{direccion}'] : [])];

        return array_values(array_unique(array_diff($written[0], $known)));
    }

    /**
     * Un ejemplo de cada dato que este aviso sabe llenar, para la vista previa de su texto: los mismos datos que
     * placeholders(), con un valor como el que recibe el paciente.
     *
     * @return array<string, string> "{dato}" => ejemplo.
     */
    public function examples(): array
    {
        $examples = [...self::PLACEHOLDER_EXAMPLES, ...$this->ownPlaceholderExamples()];

        return collect(array_keys($this->placeholders()))
            ->mapWithKeys(fn (string $placeholder) => [$placeholder => $examples[trim($placeholder, '{}')] ?? ''])
            ->all();
    }

    /**
     * El ejemplo de un dato que en este aviso pone otra cosa que en los demás (como en ownPlaceholderHelp()).
     *
     * @return array<string, string>
     */
    private function ownPlaceholderExamples(): array
    {
        return match ($this) {
            self::FamilyReminder => ['indicaciones' => "Antes de venir:\n• María y Mateo: ven con los dientes cepillados."],
            self::WaitlistOffer => ['hasta' => "6:00\u{00A0}p.\u{00A0}m."],
            self::InstallmentReminder, self::InstallmentOverdue => ['plan' => 'ortodoncia completa'],
            self::PaymentReceipt => ['fecha' => '16/11/2026', 'monto' => 'S/ 120.00'],
            default => [],
        };
    }

    /** Texto inicial; el administrador puede cambiarlo desde el panel. */
    public function defaultBody(): string
    {
        return match ($this) {
            self::BookingConfirmation => "Hola {nombre} 👋, te escribimos de {consultorio}.\nTu cita de {tratamiento} quedó reservada para el {fecha} a las {hora} con {doctor}.\n{donde}\n{precio}\n\nConfirma tu asistencia, cambia el horario o cancela aquí:\n{enlace}",
            // Su primera reserva: el enlace no es el de la cita sino el de su cuenta, donde la confirma y ve todo lo demás.
            self::FirstWebBooking => "Hola {nombre} 👋, te escribimos de {consultorio}.\nTu cita de {tratamiento} quedó reservada para el {fecha} a las {hora} con {doctor}.\n{donde}\n{precio}\n\nYa tienes tu cuenta con nosotros. Entra a Mi cuenta para confirmar tu asistencia, cambiar el horario o cancelar:\n{enlace}\n\nNo compartas este enlace con nadie.",
            self::AppointmentScheduled => "Hola {nombre}, te escribimos de {consultorio}.\nTu próxima cita de {tratamiento} es el {fecha} a las {hora} con {doctor}.\n{donde}\n\nPuedes confirmarla aquí:\n{enlace}",
            self::Reminder => "Hola {nombre}, te recordamos tu cita de {tratamiento} {cuando} a las {hora} con {doctor} en {consultorio}.\n{donde}\n{indicaciones}\n\nConfirma tu asistencia aquí:\n{enlace}",
            // Varios de un mismo celular con cita el mismo día: un solo mensaje, que va a quien tiene el celular.
            self::FamilyReminder => "Hola, te recordamos las citas de {pacientes} {cuando} en {consultorio}:\n{citas}\n{donde}\n{indicaciones}\n\nConfirma cada cita aquí:\n{enlace}",
            self::Rescheduled => "Hola {nombre}, tu cita de {tratamiento} cambió al {fecha} a las {hora} con {doctor}.\n\nConfirma el nuevo horario aquí:\n{enlace}",
            self::Cancelled => 'Hola {nombre}, lamentamos avisarte que tu cita del {fecha} a las {hora} fue cancelada. Escríbenos y te ayudamos a elegir otro horario.',
            // El consultorio cerró ese horario (bloqueo): el enlace abre directo "Cambiar el horario" (DayClosed).
            self::DayClosed => "Hola {nombre}, te escribimos de {consultorio}. {motivo}\nPor eso tenemos que cambiar tu cita de {tratamiento} del {fecha} a las {hora}. Elige el horario que te quede mejor aquí, con un toque:\n{enlace}\n\nDisculpa las molestias.",
            self::RescheduleApproved => "Hola {nombre}, aprobamos tu cambio. Tu cita de {tratamiento} ahora es el {fecha} a las {hora} con {doctor}.\n\nDetalles aquí:\n{enlace}",
            self::RescheduleRejected => 'Hola {nombre}, no pudimos mover tu cita a los horarios que propusiste. Tu cita sigue el {fecha} a las {hora}. Escríbenos y buscamos otra opción.',
            self::AccessLink => "Hola, este es tu enlace para entrar a Mi cuenta en {consultorio}:\n{enlace}\n\nNo lo compartas con nadie.",
            self::Prescription => "Hola {nombre}, te enviamos tu receta e indicaciones de {doctor}:\n\n{receta}\n\nSi tienes alguna duda o una reacción al medicamento, escríbenos.",
            // Lo que incluye va en la página del enlace, con cada opción lado a lado: así también se sabe si lo vio. {plan}
            // sigue sirviendo para quien prefiera el presupuesto entero en el mensaje.
            self::TreatmentPlan => "Hola {nombre}, te enviamos tu plan de tratamiento con {doctor}.\nTotal: {total}{vigencia}\n\nMíralo completo aquí, con lo que incluye y las formas de pago:\n{enlace}\n\nEs un presupuesto referencial: si en el camino el tratamiento cambia, te lo explicamos antes. Cualquier duda, escríbenos.",
            self::WaitlistOffer => 'Hola {nombre}, se liberó un horario para {tratamiento} el {fecha} a las {hora} con {doctor}. Te lo guardamos hasta las {hasta}: ¿lo quieres? Respóndenos y te lo reservamos.',
            self::InstallmentReminder => "Hola {nombre}, te escribimos de {consultorio}.\nEl {fecha} vence tu {cuota} de {plan}: {monto}.\n\nPuedes pagarla en el consultorio con Yape, Plin, tarjeta o efectivo. Si ya la pagaste, no te preocupes.",
            self::InstallmentOverdue => "Hola {nombre}, te escribimos de {consultorio}.\nTu {cuota} de {plan} venció el {fecha} y queda {monto} por pagar.\n\nPuedes pagarla en el consultorio con Yape, Plin, tarjeta o efectivo. Si ya la pagaste, avísanos y lo revisamos.",
            self::PlanFollowUp => "Hola {nombre}, te escribimos de {consultorio}.\n¿Pudiste revisar tu plan de tratamiento con {doctor}? Aquí lo tienes otra vez:\n{enlace}\n\nSi tienes dudas sobre el tratamiento o las formas de pago, escríbenos y te ayudamos. Cuando quieras, te reservamos la primera cita.",
            self::PlanNextSession => "Hola {nombre}, te escribimos de {consultorio}.\nEn tu tratamiento queda pendiente: {pendiente}.\n\n¿Te reservamos tu próxima cita? Respóndenos con el día y la hora que te acomodan.",
            self::CheckupRecall => "Hola {nombre}, te escribimos de {consultorio}.\nYa es momento de tu {control}. ¿Te reservamos una cita? Respóndenos con el día y la hora que te acomodan.",
            self::Birthday => '¡Feliz cumpleaños, {nombre}! 🎂 Todo el equipo de {consultorio} te desea un gran día.',
            self::PaymentReceipt => "Hola {nombre}, te escribimos de {consultorio}.\nRecibimos tu pago de {monto} ({medio}) el {fecha}. Constancia {numero}:\n{detalle}\n\nSaldo: {saldo}. ¡Gracias!",
            self::ReviewRequest => "Hola {nombre}, gracias por confiar en {consultorio}. Si te gustó cómo te atendimos, ¿nos dejas tu opinión en Google? Toma un minuto y ayuda a otras personas a encontrarnos:\n{opinion}",
            self::CampaignAnnouncement => "Hola {nombre}, te escribimos de {consultorio}.\n{promocion}\nVale hasta el {hasta}.\n\nMira los detalles y reserva aquí:\n{pagina}\n\nSi prefieres no recibir promociones, respóndenos «no» y no te escribimos más.",
            // {que_paso}: "No pudimos verte en tu cita de…" si no vino, o "Se canceló tu cita de…" si se canceló.
            self::MissedVisit => "Hola {nombre}, te escribimos de {consultorio}.\n{que_paso} ¿Te reservamos otro horario? Respóndenos con el día y la hora que te acomodan.",
            self::Aftercare => "Hola {nombre}, gracias por venir hoy a {consultorio}. Estos son los cuidados después de tu {tratamiento}:\n\n{cuidados}\n\nSi tienes dolor fuerte, sangrado que no para o fiebre, escríbenos.",
            // Al cerrar la caja, a quien administra (DaySummary): lo cobrado por medio, el arqueo y quién cerró, cómo fue el día, lo que se cambió al cobrar y lo que queda.
            self::DaySummary => "Resumen del {fecha} en {consultorio}\nCobrado: {cobrado}\nArqueo: {arqueo} · cerró {cerro}\nPacientes atendidos: {atendidos} · Faltas: {faltas} · Citas sin cerrar: {sin_cerrar}\nDescuentos puestos antes de cobrar: {descuentos}\nPrecios cambiados y descuentos al cobrar: {precios}\nCitas del {siguiente} sin confirmar: {sin_confirmar}",
            // El carné de implantes: lo que el paciente le muestra a otro dentista (ImplantCard).
            self::ImplantCard => "Hola {nombre}, te escribimos de {consultorio}.\nEste es tu carné de implantes. Guárdalo y muéstraselo a cualquier dentista que te atienda:\n\n{implantes}\n\nTe esperamos cada año para el control de tu implante.",
            // Al día siguiente de la atención (SatisfactionSurvey): una sola pregunta, que se responde con un toque.
            self::SatisfactionSurvey => "Hola {nombre}, gracias por venir a {consultorio}. Una sola pregunta: del 0 al 10, ¿qué tan probable es que nos recomiendes a un familiar o amigo?\n\nResponde con un toque aquí:\n{encuesta}",
        };
    }
}
