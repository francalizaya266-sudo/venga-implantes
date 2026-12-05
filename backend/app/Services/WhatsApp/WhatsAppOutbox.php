<?php

namespace App\Services\WhatsApp;

use App\Enums\AppointmentStatus;
use App\Enums\MagicLinkPurpose;
use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\MessageTemplate;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Models\WhatsappMessage;
use App\Services\Access\MagicLinkService;
use App\Services\Web\ClinicInfo;
use App\Support\CampaignText;
use App\Support\Dates;
use App\Support\Phone;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Bandeja de avisos de WhatsApp.
 *
 * Etapa 1 (ahora): el panel prepara el mensaje y lo abre en el WhatsApp del
 * consultorio ya escrito; recepción o el doctor solo presiona Enviar.
 * Etapa 2: con la API oficial, el comando whatsapp:enviar los manda solos.
 */
class WhatsAppOutbox
{
    public function __construct(private readonly MagicLinkService $links) {}

    public function queueForAppointment(
        Appointment $appointment,
        MessageTemplateKey $key,
        ?CarbonInterface $dueAt = null,
        array $extra = [],
    ): ?WhatsappMessage {
        $message = $this->draftForAppointment($appointment, $key, $extra);

        if ($message === null) {
            return null; // paciente sin celular registrado
        }

        // Un solo aviso pendiente por tipo y cita (si la mueven dos veces, vale el último). El de un cambio de horario, o
        // el que pide elegir otro porque ese día no se atiende, reemplaza además a los que todavía decían el horario
        // anterior: la confirmación, el recordatorio, otro cambio.
        $this->discardPending($appointment, in_array($key, MessageTemplateKey::REPLACE_THE_DATE, true) ? [...MessageTemplateKey::TELLS_THE_DATE, $key] : $key);

        // Los recordatorios de una familia con varias citas ese día salen juntos, en un solo mensaje (sentTogether()).
        $message->fill(['due_at' => $dueAt, 'family_key' => $key === MessageTemplateKey::Reminder ? $this->familyKey($appointment) : null])->save();

        return $message;
    }

    /**
     * La marca que junta los recordatorios de una familia: el celular y el día de la cita. Ninguna para quien está
     * "por confirmar" en ese celular (su cita llega aparte, para que el dueño diga si la reconoce), ni con la API de
     * WhatsApp, donde cada recordatorio sale solo, con sus botones.
     */
    public function familyKey(Appointment $appointment): ?string
    {
        /** @var Account|null $account */
        $account = self::patientOf($appointment)->account;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;

        if ($account === null || $this->channel() !== MessageChannel::ClickToChat || in_array((int) $appointment->patient_id, $account->guestIds(), true)) {
            return null;
        }

        return $account->getKey().':'.$startsAt->toDateString();
    }

    /**
     * Aviso de una cita armado pero sin guardar: se muestra para retocarlo y se guarda recién al enviarlo, así
     * no queda en "Por enviar" algo que nadie decidió mandar. Null si el paciente no tiene celular.
     */
    public function draftForAppointment(Appointment $appointment, MessageTemplateKey $key, array $extra = []): ?WhatsappMessage
    {
        $appointment->loadMissing('patient.account', 'doctor', 'treatment', 'campaign');
        $account = $appointment->patient->account;

        if ($account === null) {
            return null;
        }

        return new WhatsappMessage([
            'account_id' => $account->getKey(),
            'patient_id' => $appointment->patient_id,
            'appointment_id' => $appointment->getKey(),
            'template_key' => $key,
            'phone' => $account->phone,
            'params' => $this->appointmentParams($appointment) + $extra,
            'status' => MessageStatus::Pending,
            'channel' => $this->channel(),
        ]);
    }

    public function queueForAccount(Account $account, MessageTemplateKey $key, array $params = [], ?int $patientId = null): WhatsappMessage
    {
        return tap($this->draftForAccount($account, $key, $params, $patientId))->save();
    }

    /** Aviso armado pero sin guardar: se muestra para retocarlo y se guarda recién al enviarlo. */
    public function draftForAccount(Account $account, MessageTemplateKey $key, array $params = [], ?int $patientId = null): WhatsappMessage
    {
        return new WhatsappMessage([
            'account_id' => $account->getKey(),
            'patient_id' => $patientId,
            'template_key' => $key,
            'phone' => $account->phone,
            'params' => $params + ['consultorio' => Setting::get('clinic.name')],
            'status' => MessageStatus::Pending,
            'channel' => $this->channel(),
        ]);
    }

    /**
     * Aviso a un celular del equipo y no de un paciente, como el resumen del día para quien administra. Queda en
     * "Por enviar" como los demás y se envía igual.
     *
     * @param  array<string, string>  $params
     */
    public function queueForPhone(string $phone, MessageTemplateKey $key, array $params = []): WhatsappMessage
    {
        return WhatsappMessage::create([
            'template_key' => $key,
            'phone' => Phone::normalize($phone),
            'params' => $params + ['consultorio' => Setting::get('clinic.name')],
            'status' => MessageStatus::Pending,
            'channel' => $this->channel(),
        ]);
    }

    /**
     * Descarta avisos pendientes de una cita (por ejemplo, al cancelarla o moverla): todos, los de un tipo o los de
     * varios.
     *
     * @param  MessageTemplateKey|list<MessageTemplateKey>|null  $key
     */
    public function discardPending(Appointment $appointment, MessageTemplateKey|array|null $key = null): void
    {
        WhatsappMessage::query()
            ->where('appointment_id', $appointment->getKey())
            ->when($key !== null, fn ($q) => $q->whereIn('template_key', is_array($key) ? $key : [$key]))
            ->pending()
            ->update(['status' => MessageStatus::Cancelled]);
    }

    /**
     * La cita cambió de horario o de doctor: lo que todavía no se envió vuelve a armarse con la fecha, la hora y el
     * doctor nuevos, y sale el aviso de que la cita seguía como estaba (ya no es cierto).
     */
    public function rebuildPending(Appointment $appointment): void
    {
        $this->discardPending($appointment, MessageTemplateKey::RescheduleRejected);
        $this->refreshPending($appointment);
    }

    /**
     * Los avisos de la cita que todavía no se enviaron vuelven a tomar sus datos (por ejemplo, cuando le cambian el
     * tratamiento, el horario o el doctor): así no sale un mensaje con lo que ya no es.
     */
    public function refreshPending(Appointment $appointment): void
    {
        $appointment->unsetRelation('treatment')->unsetRelation('doctor');
        $params = $this->appointmentParams($appointment->loadMissing('patient', 'doctor', 'treatment', 'campaign'));

        WhatsappMessage::query()
            ->where('appointment_id', $appointment->getKey())
            ->pending()
            ->get()
            ->each(fn (WhatsappMessage $message) => $message->update([
                'params' => $params + ($message->params ?? []),
                // Si la cita cambió de día, su recordatorio sale con los de la familia de ese día.
                'family_key' => $message->family_key === null ? null : $this->familyKey($appointment),
            ]));
    }

    /** Arma el texto final. Si lleva {enlace}, se genera un enlace personal nuevo. */
    public function render(WhatsappMessage $message, ?User $by = null): string
    {
        return $this->prepare($message, $by)['body'];
    }

    /**
     * El texto para revisar antes de abrir WhatsApp. Deja {enlace} como está: el enlace personal se crea
     * recién al abrirlo, para no dejar enlaces sueltos si se cancela.
     */
    public function draft(WhatsappMessage $message): string
    {
        return $this->prepare($message, issueLink: false)['body'];
    }

    /**
     * El texto y sus datos. El recordatorio de una familia que sale junto con otros se arma con el texto de la familia
     * y las citas de todos.
     *
     * @return array{body: string, params: array<string, string>}
     */
    public function prepare(WhatsappMessage $message, ?User $by = null, bool $issueLink = true): array
    {
        $together = $this->sentTogether($message);
        $key = $this->sendsAs($message, $together);
        $template = MessageTemplate::query()->where('key', $key)->where('is_active', true)->first();
        $body = $template?->body ?? $key->defaultBody();

        // Un aviso preparado antes de que el recordatorio llevara {indicaciones} no las trae: va sin ellas.
        $params = ($together->count() > 1 ? $this->familyParams($together) : ($message->params ?? [])) + ['indicaciones' => ''];

        // "de mañana lunes 16 de noviembre" se arma al enviarlo: un recordatorio que sale el sábado dice "del lunes 16".
        if (str_contains($body, '{cuando}')) {
            $startsAt = $message->loadMissing('appointment')->appointment?->starts_at;
            $params['cuando'] = $startsAt ? Dates::ofDay($startsAt, withDate: true) : 'del '.($params['fecha'] ?? '');
        }

        // "Te esperamos en Av. Larco 345, Miraflores." sale de Ajustes al enviarlo: sin dirección, el aviso va sin esa línea.
        if (str_contains($body, '{donde}')) {
            $params['donde'] = self::whereWeAre();
        }

        if ($issueLink && str_contains($body, '{enlace}') && ($link = $this->linkFor($message, $by, $key))) {
            $params['enlace'] = $link;
        }

        $replacements = collect($params)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => (string) $v])->all();

        return ['body' => self::fill($body, $replacements), 'params' => $params];
    }

    /**
     * Cómo queda un texto con datos de ejemplo, para verlo mientras se escribe: María, su limpieza del lunes 16… El
     * nombre y la dirección del consultorio son los de Ajustes, y los enlaces empiezan con la dirección de la página
     * web. Un dato que este aviso no sabe llenar se queda entre llaves, igual que al enviarlo.
     */
    public function example(MessageTemplateKey $key, string $body): string
    {
        $examples = array_map(fn (string $example): string => str_replace(MessageTemplateKey::EXAMPLE_SITE, rtrim(url('/'), '/'), $example), $key->examples());
        $replacements = [
            ...$examples,
            '{consultorio}' => (string) Setting::get('clinic.name'),
            '{donde}' => self::whereWeAre(),
            '{direccion}' => (string) Setting::get('clinic.address'),
        ];

        return trim(self::fill($body, array_diff_key($replacements, array_flip($key->unknownPlaceholders($body)))));
    }

    /**
     * Pone cada dato en su lugar y limpia lo que deja un dato vacío.
     *
     * @param  array<string, string>  $replacements  "{dato}" => lo que pone.
     */
    private static function fill(string $body, array $replacements): string
    {
        // Un dato vacío (como {precio} si el tratamiento no muestra su precio) no deja líneas en blanco de más.
        $body = (string) preg_replace("/\n{3,}/", "\n\n", strtr($body, $replacements));

        // "a las {hora}." no deja "a. m..": la hora ya termina en punto.
        return str_replace(["a.\u{00A0}m..", "p.\u{00A0}m.."], ["a.\u{00A0}m.", "p.\u{00A0}m."], $body);
    }

    /** "Te esperamos en" y la dirección del consultorio con su distrito, o nada si en Ajustes no hay dirección. */
    public static function whereWeAre(): string
    {
        $clinic = app(ClinicInfo::class);

        return $clinic->address() ? 'Te esperamos en '.rtrim((string) $clinic->fullAddress(), '. ').'.' : '';
    }

    /**
     * Enlace wa.me con el mensaje ya escrito. Quien lo abre es quien lo envía:
     * en WhatsApp solo falta presionar Enviar.
     *
     * @param  bool  $markSent  Lo da por enviado al abrirlo. Sin eso queda abierto y en "Por enviar" hasta que
     *                          quien lo abrió diga si se envió (markSent o markNotSent).
     */
    public function clickToChatUrl(WhatsappMessage $message, User $by, ?string $body = null, bool $markSent = true): string
    {
        $body ??= $this->render($message, $by);

        // El texto revisado trae {enlace} sin llenar: el enlace personal se crea ahora, al abrir WhatsApp.
        if (str_contains($body, '{enlace}') && ($link = $this->linkFor($message, $by, $this->sendsAs($message)))) {
            $body = str_replace('{enlace}', $link, $body);
        }

        // Los demás de la familia que van en el mismo mensaje quedan como él: se abre uno, el primero.
        if ($markSent) {
            $this->markSent($message, $by);
        }

        $message->forceFill(['opened_at' => now(), 'opened_by_user_id' => $by->getKey()])->save();

        return 'https://wa.me/'.Phone::forWhatsApp($message->phone).'?text='.rawurlencode($body);
    }

    /**
     * Se abrió WhatsApp pero el mensaje no llegó a enviarse: vuelve a "Por enviar", como si no se hubiera abierto. Con
     * los demás recordatorios de la familia que iban en ese mismo mensaje.
     */
    public function markNotSent(WhatsappMessage $message): void
    {
        $this->updateTogether($message, [
            'status' => MessageStatus::Pending,
            'opened_at' => null,
            'opened_by_user_id' => null,
            'sent_at' => null,
            'sent_by_user_id' => null,
        ]);
    }

    /** Descarta un aviso por enviar: el de una familia, con los de las demás citas que iban en el mismo mensaje. */
    public function discard(WhatsappMessage $message): void
    {
        $this->updateTogether($message, ['status' => MessageStatus::Cancelled]);
    }

    /** Se abrió en WhatsApp y nadie dijo todavía si se envió: sigue en "Por enviar", con la pregunta pendiente. */
    public static function isOpenedUnconfirmed(WhatsappMessage $message): bool
    {
        /** @var MessageStatus $status */
        $status = $message->status;

        return $status === MessageStatus::Pending && $message->opened_at !== null;
    }

    /** Lo abrió una persona con WhatsApp hace poco: todavía puede decir que no llegó a enviarse. */
    public static function canUndoSend(WhatsappMessage $message): bool
    {
        return $message->status === MessageStatus::Sent
            && $message->sent_by_user_id !== null
            && $message->sent_at?->gt(now()->subDays(2));
    }

    /**
     * Enlace personal nuevo para quien recibe el aviso: a su presupuesto, a su cita, o a "Mi cuenta" (el aviso de su
     * primera reserva también, para que entre directo a su cuenta).
     */
    private function linkFor(WhatsappMessage $message, ?User $by, MessageTemplateKey $key): ?string
    {
        if (! $message->account) {
            return null;
        }

        // El de un presupuesto abre esa hoja y nada más: no entra a Mi cuenta ni toca citas. El presupuesto se carga
        // solo entonces: el envío automático trae los avisos sin él.
        if ($message->treatment_plan_id !== null) {
            /** @var Account $account */
            $account = $message->account;
            /** @var TreatmentPlan $plan */
            $plan = $message->loadMissing('plan')->plan;

            return $this->links->issueForPlan($account, $plan, $by);
        }

        // El que pide elegir otro horario abre directo "Cambiar el horario" de su cita.
        return $message->appointment && ! $key->opensMyAccount()
            ? $this->links->issue($message->account, MagicLinkPurpose::Appointment, $message->appointment, $by, toChangeTime: $key === MessageTemplateKey::DayClosed)
            : $this->links->issue($message->account, MagicLinkPurpose::Access, null, $by);
    }

    /** Quedó enviado, con los demás recordatorios de la familia que iban en el mismo mensaje. */
    public function markSent(WhatsappMessage $message, ?User $by = null, ?string $providerId = null): void
    {
        $this->updateTogether($message, [
            'status' => MessageStatus::Sent,
            // La misma hora para todos: así se sabe cuáles salieron juntos.
            'sent_at' => now()->startOfSecond(),
            'sent_by_user_id' => $by?->getKey(),
            'provider_message_id' => $providerId,
        ]);
    }

    /**
     * Los avisos que salen en un solo mensaje: los recordatorios de una familia (un mismo celular) con varias citas el
     * mismo día que siguen por enviar, o los que se enviaron juntos. Para cualquier otro aviso, solo él.
     *
     * @return EloquentCollection<int, WhatsappMessage> Por la hora de la cita.
     */
    public function sentTogether(WhatsappMessage $message): EloquentCollection
    {
        /** @var MessageStatus $status */
        $status = $message->status;
        $alone = new EloquentCollection([$message]);

        if ($message->family_key === null || ! in_array($status, [MessageStatus::Pending, MessageStatus::Sent], true) || $message->wasShownOnPhone()) {
            return $alone;
        }

        /** @var EloquentCollection<int, WhatsappMessage> $family */
        $family = $message->relationLoaded('family')
            ? $message->getRelation('family')
            : $message->family()->with(['appointment.patient', 'appointment.doctor', 'appointment.treatment'])->get();
        /** @var CarbonInterface|null $sentAt */
        $sentAt = $message->sent_at;

        $together = $family
            ->filter(fn (WhatsappMessage $member) => self::wentWith($member, $status, $sentAt))
            ->sortBy([
                fn (WhatsappMessage $a, WhatsappMessage $b) => self::startOf($a) <=> self::startOf($b),
                fn (WhatsappMessage $a, WhatsappMessage $b) => $a->getKey() <=> $b->getKey(),
            ])
            ->values();

        return $together->count() > 1 ? $together : $alone;
    }

    /** Por enviar, van todos juntos; enviados, los que salieron en el mismo mensaje (a la misma hora). */
    private static function wentWith(WhatsappMessage $member, MessageStatus $status, ?CarbonInterface $sentAt): bool
    {
        /** @var MessageStatus $memberStatus */
        $memberStatus = $member->status;
        /** @var CarbonInterface|null $memberSentAt */
        $memberSentAt = $member->sent_at;

        return $memberStatus === $status
            && ! $member->wasShownOnPhone()
            && ($status === MessageStatus::Pending || ($sentAt !== null && $memberSentAt?->equalTo($sentAt) === true));
    }

    /** Cuándo es la cita del recordatorio. */
    private static function startOf(WhatsappMessage $message): ?CarbonInterface
    {
        /** @var Appointment|null $appointment */
        $appointment = $message->appointment;
        /** @var CarbonInterface|null $startsAt */
        $startsAt = $appointment?->starts_at;

        return $startsAt;
    }

    /**
     * Para quién es: el paciente; en el recordatorio de una familia, los que tienen cita ("María Quispe y Rosa Huamán",
     * o "María y Rosa" donde hay poco espacio, como en la lista); sin paciente, el celular.
     */
    public function recipient(WhatsappMessage $message, bool $firstNames = false): string
    {
        $together = $this->sentTogether($message);

        if ($together->count() > 1) {
            $appointments = self::appointmentsOf($together);

            return $firstNames
                ? collect(self::familyNames($appointments))->join(', ', ' y ')
                : $appointments->map(fn (Appointment $appointment) => self::patientOf($appointment)->short_name)->unique()->join(', ', ' y ');
        }

        /** @var Patient|null $patient */
        $patient = $message->patient;

        return $patient->full_name ?? Phone::display($message->phone);
    }

    /** El nombre del aviso como sale: "Recordatorio de la cita" o, el de varias citas de una familia, "Recordatorio de la familia". */
    public function label(WhatsappMessage $message): string
    {
        return $this->sendsAs($message)->getLabel();
    }

    /**
     * Con qué texto sale: el de la familia si va junto con otros recordatorios, o el suyo.
     *
     * @param  EloquentCollection<int, WhatsappMessage>|null  $together
     */
    private function sendsAs(WhatsappMessage $message, ?EloquentCollection $together = null): MessageTemplateKey
    {
        /** @var MessageTemplateKey $key */
        $key = $message->template_key;

        return ($together ?? $this->sentTogether($message))->count() > 1 ? MessageTemplateKey::FamilyReminder : $key;
    }

    /**
     * Cambia el aviso y, si va en un mensaje junto con otros recordatorios de la familia, también a ellos.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updateTogether(WhatsappMessage $message, array $attributes): void
    {
        foreach ($this->sentTogether($message) as $member) {
            if ($member->isNot($message)) {
                $member->forceFill($attributes)->save();
            }
        }

        $message->forceFill($attributes)->save();
    }

    /**
     * Los datos del recordatorio de una familia: quiénes van, una línea por cita y lo que cada uno debe traer o hacer
     * antes de venir.
     *
     * @param  EloquentCollection<int, WhatsappMessage>  $together
     * @return array<string, string>
     */
    private function familyParams(EloquentCollection $together): array
    {
        $appointments = self::appointmentsOf($together);
        $names = self::familyNames($appointments);
        $doctors = $appointments->map(fn (Appointment $appointment) => self::doctorOf($appointment)->name)->unique();

        $lines = $appointments->map(fn (Appointment $appointment) => '• '.$names[$appointment->patient_id].': '
            .mb_strtolower(self::treatmentOf($appointment)->name).' a las '.Dates::time($appointment->starts_at)
            .($doctors->count() === 1 ? '' : ' con '.self::doctorOf($appointment)->name));

        // Lo que pide cada tratamiento, una vez por texto: "• María y Mateo: Ven con los dientes cepillados."
        $before = $appointments
            ->groupBy(fn (Appointment $appointment) => trim((string) self::treatmentOf($appointment)->before_instructions))
            ->filter(fn (Collection $same, string $instructions) => $instructions !== '')
            ->map(fn (Collection $same, string $instructions) => '• '.$same->map(fn (Appointment $appointment) => $names[$appointment->patient_id])->unique()->join(', ', ' y ').': '.$instructions);

        return [
            'pacientes' => collect($names)->join(', ', ' y '),
            'citas' => $lines->implode("\n").($doctors->count() === 1 ? "\nTodas con ".$doctors->first().'.' : ''),
            'indicaciones' => $before->isEmpty() ? '' : "Antes de venir:\n".$before->implode("\n"),
            'consultorio' => (string) Setting::get('clinic.name'),
        ];
    }

    /**
     * Las citas de los recordatorios que van juntos, en el mismo orden.
     *
     * @param  EloquentCollection<int, WhatsappMessage>  $together
     * @return Collection<int, Appointment>
     */
    private static function appointmentsOf(EloquentCollection $together): Collection
    {
        return $together->toBase()
            ->map(function (WhatsappMessage $member): ?Appointment {
                /** @var Appointment|null $appointment */
                $appointment = $member->appointment;

                return $appointment;
            })
            ->filter()
            ->values();
    }

    private static function patientOf(Appointment $appointment): Patient
    {
        /** @var Patient $patient */
        $patient = $appointment->patient;

        return $patient;
    }

    private static function doctorOf(Appointment $appointment): Doctor
    {
        /** @var Doctor $doctor */
        $doctor = $appointment->doctor;

        return $doctor;
    }

    private static function treatmentOf(Appointment $appointment): Treatment
    {
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;

        return $treatment;
    }

    /**
     * El nombre con que va cada uno en el mensaje, por paciente: el primer nombre ("María"), o nombre y apellido si dos
     * de la familia se llaman igual.
     *
     * @param  Collection<int, Appointment>  $appointments
     * @return array<int, string> Por id del paciente, en el orden de las citas.
     */
    private static function familyNames(Collection $appointments): array
    {
        $patients = $appointments->map(fn (Appointment $appointment) => self::patientOf($appointment))->unique('id');
        $firstNames = $patients->map(fn (Patient $patient) => trim($patient->first_name));
        $repeated = $firstNames->duplicates()->isNotEmpty();

        return $patients->mapWithKeys(fn (Patient $patient) => [$patient->getKey() => $repeated ? $patient->short_name : trim($patient->first_name)])->all();
    }

    public function channel(): MessageChannel
    {
        return config('consultorio.whatsapp.driver') === 'cloud_api'
            ? MessageChannel::CloudApi
            : MessageChannel::ClickToChat;
    }

    /** @return array<string, string> */
    private function appointmentParams(Appointment $appointment): array
    {
        return [
            'nombre' => $appointment->patient->first_name,
            'paciente' => $appointment->patient->full_name,
            'fecha' => $appointment->starts_at->translatedFormat('l j \d\e F'),
            'hora' => Dates::time($appointment->starts_at),
            'doctor' => $appointment->doctor->name,
            'tratamiento' => mb_strtolower($appointment->treatment->name),
            // "Precio con la promoción …: desde S/ 120 (normal desde S/ 150). Pagas en el consultorio con …", o nada.
            'precio' => ($price = CampaignText::price($appointment->treatment, $appointment->campaign)) ? $price.' '.CampaignText::HOW_TO_PAY : '',
            'consultorio' => (string) Setting::get('clinic.name'),
            'direccion' => (string) Setting::get('clinic.address'),
            // Lo que ese tratamiento pide antes de venir ("Antes de venir: ven habiendo comido…"), o nada.
            'indicaciones' => filled($appointment->treatment->before_instructions) ? 'Antes de venir: '.trim($appointment->treatment->before_instructions) : '',
            'que_paso' => $this->whatHappened($appointment),
        ];
    }

    /**
     * Qué pasó con la cita, para el aviso a quien faltó o canceló: "No pudimos verte en tu cita de limpieza dental
     * del martes 27 de octubre." si no vino, o "Se canceló tu cita de…" si se canceló (también la que todavía no
     * llegaba: no se le dice que no lo vimos). Vacío para una cita que no faltó ni se canceló.
     */
    public function whatHappened(Appointment $appointment): string
    {
        /** @var AppointmentStatus $status */
        $status = $appointment->status;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;
        $visit = 'tu cita de '.mb_strtolower($treatment->name).' del '.$startsAt->translatedFormat('l j \d\e F').'.';

        return match ($status) {
            AppointmentStatus::NoShow => 'No pudimos verte en '.$visit,
            AppointmentStatus::Cancelled => 'Se canceló '.$visit,
            default => '',
        };
    }
}
