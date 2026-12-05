<?php

namespace App\Services\Booking;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\BookingChannel;
use App\Enums\CancelledBy;
use App\Enums\ConfirmationChannel;
use App\Enums\MessageTemplateKey;
use App\Enums\PatientRelationship;
use App\Enums\RescheduleRequestStatus;
use App\Exceptions\BookingException;
use App\Filament\Resources\WhatsappMessages\WhatsappMessageResource;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Campaign;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\RememberedDevice;
use App\Models\Setting;
use App\Models\Treatment;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\Access\MagicLinkService;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\Slot;
use App\Services\Billing\BillingService;
use App\Services\Clinical\TreatmentPlanService;
use App\Services\Inventory\InventoryService;
use App\Services\StaffAlerts;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Dates;
use App\Support\FamilyNames;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reserva, confirmación, cambio de horario y cancelación de citas.
 * Toda escritura en la agenda pasa por aquí para que nunca haya dos citas cruzadas.
 */
class AppointmentService
{
    /** Horas en que un paso marcado por error (llegó, no asistió, confirmar, cancelar) todavía se puede deshacer. */
    public const UNDO_HOURS = 24;

    /** Cuántas citas puede tener, como mucho, una serie que se repite. */
    public const SERIES_MAX_TIMES = 12;

    /** Minutos que, como mínimo, se le tiene que adelantar la cita a quien llega antes para que valga la pena preguntar. */
    public const EARLIER_AT_LEAST_MINUTES = 15;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly PatientChangePolicy $policy,
        private readonly WhatsAppOutbox $outbox,
        private readonly StaffAlerts $alerts,
        private readonly MagicLinkService $links,
        private readonly BillingService $billing,
        private readonly WaitlistService $waitlist,
        private readonly InventoryService $inventory,
        private readonly TreatmentPlanService $plans,
    ) {}

    /**
     * Reserva desde la web: queda reservada al instante si el horario está libre, "Por confirmar".
     *
     * El paciente la confirma con el WhatsApp que recepción le envía. En su primera reserva (un número que el
     * consultorio no tenía) ese WhatsApp no es la confirmación de la cita sino su enlace de Mi cuenta: entra directo a
     * su cuenta, la confirma ahí y desde ahí maneja sus citas.
     */
    public function bookFromWeb(WebBookingData $data, ?RememberedDevice $device = null): Appointment
    {
        $doctor = Doctor::query()->active()->findOrFail($data->doctorId);
        $treatment = Treatment::query()->active()->findOrFail($data->treatmentId);

        if (! $treatment->online_bookable || ! $doctor->accepts_online_booking) {
            throw BookingException::treatmentNotBookableOnline();
        }

        $this->assertDoctorOffers($doctor, $treatment);
        $this->assertWebTimeWindow($data->startsAt);

        $phone = Phone::normalize($data->phone);
        $recognized = $device !== null && $device->account->phone === $phone;
        // El celular que entró sin enlace (su primera reserva) elige a su familia, pero lo que reserva no cuenta como
        // hecho desde el celular de la familia hasta que toque un enlace del número.
        $fromVerifiedDevice = $recognized && $device->isVerified();

        return DB::transaction(function () use ($data, $doctor, $treatment, $phone, $recognized, $fromVerifiedDevice) {
            $account = Account::withTrashed()->firstOrCreate(['phone' => $phone]);
            $isFirstBooking = $account->wasRecentlyCreated;

            if ($account->trashed()) {
                $account->restore();
            }

            if ($account->isBlocked()) {
                throw BookingException::accountBlocked();
            }

            $patient = $this->resolveWebPatient($account, $data, $recognized);
            $this->assertNewPersonFromTheFamily($account, $patient, $recognized);

            if ($patient->exists && $patient->hasActiveTreatment()) {
                throw BookingException::patientInTreatment();
            }

            $this->assertWebLimits($account, $patient);

            $duration = $doctor->durationFor($treatment);
            $buffer = $treatment->bufferMinutes();

            $this->lockAgenda($doctor);

            $availability = $this->availability->forPatient($patient->exists ? $patient->getKey() : null);

            if (! $availability->isFree($doctor, $data->startsAt, $duration, $buffer)) {
                throw BookingException::slotTaken();
            }

            if ($availability->patientClashAt($data->startsAt, $duration) !== null) {
                throw BookingException::alreadyBookedThen();
            }

            $patient->save();

            $account->forceFill([
                'privacy_accepted_at' => $data->acceptsPrivacy ? ($account->privacy_accepted_at ?? now()) : $account->privacy_accepted_at,
                'accepts_promotions' => $data->acceptsPromotions || $account->accepts_promotions,
                'promotions_consent_at' => $data->acceptsPromotions ? now() : $account->promotions_consent_at,
                'last_seen_at' => now(),
            ])->save();

            // La misma campaña que la web le mostró (con su precio): la del código, o la de la página de la que llegó si el
            // código no es de ninguna promoción vigente o la suya ya no tiene cupos. Ese código no impide reservar: queda
            // escrito en la cita y recepción lo revisa.
            $campaign = Campaign::forBooking($data->promoCode, $data->campaignSlug);

            $appointment = Appointment::create([
                'patient_id' => $patient->getKey(),
                'doctor_id' => $doctor->getKey(),
                'treatment_id' => $treatment->getKey(),
                'starts_at' => $data->startsAt,
                'ends_at' => $data->startsAt->copy()->addMinutes($duration),
                'buffer_minutes' => $buffer,
                'status' => AppointmentStatus::Pending,
                'booked_via' => BookingChannel::Web,
                'origin' => $campaign ? AppointmentOrigin::Campaign : $data->origin,
                'campaign_id' => $campaign?->getKey(),
                'promo_code' => $data->promoCode,
                'is_new_patient' => ! $patient->appointments()->where('status', AppointmentStatus::Completed)->exists(),
                'from_verified_device' => $fromVerifiedDevice,
                'patient_note' => $data->note,
            ]);

            $appointment->logEvent('created', 'patient');
            $this->waitlist->settle($appointment);
            $this->tellReceptionAboutWebBooking($appointment, $isFirstBooking);

            return $appointment;
        });
    }

    /**
     * Deja listo el WhatsApp de la cita web nueva y le pide a recepción enviarlo: en su primera reserva, su enlace de Mi
     * cuenta; si no, la confirmación de la cita. El aviso de la campana se va solo cuando ese WhatsApp ya se envió.
     */
    private function tellReceptionAboutWebBooking(Appointment $appointment, bool $isFirstBooking): void
    {
        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var Doctor $doctor */
        $doctor = $appointment->doctor;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;

        $this->outbox->queueForAppointment($appointment, $isFirstBooking ? MessageTemplateKey::FirstWebBooking : MessageTemplateKey::BookingConfirmation);
        $this->alerts->toReception(
            'Nueva cita web',
            "{$patient->full_name} · {$treatment->name} · {$this->when($appointment)} con {$doctor->name}. "
                .($isFirstBooking
                    ? 'Es su primera reserva: envíale por WhatsApp su enlace de Mi cuenta, donde la confirma.'
                    : 'Envíale la confirmación por WhatsApp.')
                .($appointment->hasUnknownPromoCode() ? " Escribió el código {$appointment->promo_code}, que no es de ninguna promoción vigente: revísalo con el paciente." : ''),
            link: ['label' => $isFirstBooking ? 'Enviar el enlace' : 'Enviar la confirmación', 'url' => WhatsappMessageResource::getUrl()],
            about: [StaffAlerts::SEND_CONFIRMATION => $appointment->getKey()],
        );
    }

    /**
     * Cita creada por recepción o por el doctor (por ejemplo, la próxima sesión al
     * terminar la consulta). Queda confirmada y se prepara el aviso al paciente (salvo que se pida que no).
     *
     * Con "overbook" se agenda a propósito encima de otra cita (una urgencia que el doctor aceptó ver): queda marcada
     * como sobrecupo. Un bloqueo de la agenda o un horario apartado de la lista de espera se respetan igual.
     *
     * @param  array{duration_minutes?: int|null, treatment_plan_item_id?: int|null, origin?: mixed, fixed_date?: bool, internal_notes?: string|null, notify?: bool, overbook?: bool, series_id?: string|null}  $options
     */
    public function bookFromStaff(
        User $by,
        Patient $patient,
        Doctor $doctor,
        Treatment $treatment,
        CarbonInterface $startsAt,
        array $options = [],
    ): Appointment {
        $this->assertCanManage($by, $doctor);

        $usual = $doctor->durationFor($treatment);
        $duration = (int) ($options['duration_minutes'] ?? $usual);
        $buffer = $treatment->bufferMinutes();

        return DB::transaction(function () use ($by, $patient, $doctor, $treatment, $startsAt, $options, $usual, $duration, $buffer) {
            $this->lockAgenda($doctor);

            $availability = $this->availability->forPatient($patient->getKey());

            if ($hold = $availability->holdAt($doctor, $startsAt, $duration, $buffer)) {
                throw BookingException::held($hold);
            }

            $clash = $availability->clashAt($doctor, $startsAt, $duration, $buffer);
            $overbooks = ($options['overbook'] ?? false) && $clash instanceof Appointment;

            // El sobrecupo va encima de otra cita, nunca de un bloqueo (vacaciones, feriado).
            $inTheWay = $overbooks ? $availability->blockAt($doctor, $startsAt, $duration) : $clash;

            if ($inTheWay !== null) {
                throw BookingException::overlaps($inTheWay);
            }

            // Ni de sobrecupo: el paciente no puede estar en dos sillones a la vez.
            if ($own = $availability->patientClashAt($startsAt, $duration)) {
                throw BookingException::patientBusy($own);
            }

            $appointment = Appointment::create([
                'patient_id' => $patient->getKey(),
                'doctor_id' => $doctor->getKey(),
                'treatment_id' => $treatment->getKey(),
                'treatment_plan_item_id' => $options['treatment_plan_item_id'] ?? null,
                'series_id' => $options['series_id'] ?? null,
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addMinutes($duration),
                'buffer_minutes' => $buffer,
                'custom_duration' => $duration !== $usual,
                'is_overbooked' => $overbooks,
                'status' => AppointmentStatus::Confirmed,
                'confirmed_at' => now(),
                'confirmed_via' => $by->isDoctor() ? ConfirmationChannel::Doctor : ConfirmationChannel::Reception,
                'booked_via' => $by->isDoctor() ? BookingChannel::Doctor : BookingChannel::Reception,
                'origin' => $options['origin'] ?? null,
                'fixed_date' => (bool) ($options['fixed_date'] ?? false),
                'is_new_patient' => ! $patient->appointments()->where('status', AppointmentStatus::Completed)->exists(),
                'internal_notes' => $options['internal_notes'] ?? null,
                'created_by_user_id' => $by->getKey(),
            ]);

            // Lo que recepción preguntó al agendar queda también en su ficha: no se le vuelve a preguntar.
            if ($appointment->origin !== null && $patient->origin === null) {
                $patient->update(['origin' => $appointment->origin]);
            }

            $appointment->logEvent('created', 'staff', $overbooks ? ['notes' => 'Sobrecupo: encima de la cita de '.$clash->patient->full_name.'.'] : []);
            $this->waitlist->settle($appointment);

            // Una cita anotada en una hora que ya pasó (alguien que vino sin cita) no se le anuncia como "tu próxima cita".
            if (($options['notify'] ?? true) && $startsAt->isFuture()) {
                $this->outbox->queueForAppointment($appointment, MessageTemplateKey::AppointmentScheduled);
            }

            if ($by->isDoctor()) {
                $this->alerts->toReception(
                    "{$doctor->name} agendó una cita",
                    "{$patient->full_name} · {$treatment->name} · {$this->when($appointment)}.",
                );
            }

            return $appointment;
        });
    }

    /**
     * Citas que se repiten ("cada 4 semanas, 6 veces", para los controles de ortodoncia): la primera se agenda como
     * cualquier otra y las siguientes, el mismo día de la semana a la misma hora. Si esa hora ya está ocupada toman
     * la hora libre más cercana de ese día; el día sin lugar (feriado, vacaciones, lleno) se salta. Al paciente se
     * le prepara un solo aviso, el de la primera: de las demás le llega su recordatorio.
     *
     * @param  array<string, mixed>  $options  Las mismas de bookFromStaff.
     * @return array{booked: list<Appointment>, skipped: list<CarbonImmutable>}
     */
    public function bookSeries(
        User $by,
        Patient $patient,
        Doctor $doctor,
        Treatment $treatment,
        CarbonInterface $startsAt,
        int $everyWeeks,
        int $times,
        array $options = [],
    ): array {
        return DB::transaction(function () use ($by, $patient, $doctor, $treatment, $startsAt, $everyWeeks, $times, $options) {
            $options['series_id'] = (string) Str::uuid();
            $booked = [$this->bookFromStaff($by, $patient, $doctor, $treatment, $startsAt, $options)];
            $skipped = [];

            foreach ($this->seriesPlan($doctor, $treatment, $startsAt, $everyWeeks, $times, $patient->getKey(), $options['duration_minutes'] ?? null) as $step) {
                if ($step['startsAt'] === null) {
                    $skipped[] = $step['date'];

                    continue;
                }

                $booked[] = $this->bookFromStaff($by, $patient, $doctor, $treatment, $step['startsAt'], ['notify' => false, 'overbook' => false] + $options);
            }

            return ['booked' => $booked, 'skipped' => $skipped];
        });
    }

    /**
     * Las fechas que siguen a la primera en una serie y la hora que tomaría cada una: la misma si está libre, la
     * libre más cercana de ese día si no ("moved"; entre dos igual de cerca, la de después), o ninguna si ese día no
     * hay lugar.
     *
     * @return list<array{date: CarbonImmutable, startsAt: CarbonImmutable|null, moved: bool}>
     */
    public function seriesPlan(
        Doctor $doctor,
        Treatment $treatment,
        CarbonInterface $startsAt,
        int $everyWeeks,
        int $times,
        ?int $patientId = null,
        ?int $durationMinutes = null,
    ): array {
        $first = CarbonImmutable::instance($startsAt);
        $availability = $this->availability->forPatient($patientId);
        $plan = [];

        for ($i = 1; $i < min($times, self::SERIES_MAX_TIMES); $i++) {
            $wanted = $first->addWeeks($i * max(1, $everyWeeks));
            $slot = $availability
                ->slotsFor($doctor, $treatment, $wanted, earliest: now(), durationMinutes: $durationMinutes)
                // A igual distancia, la de después: quien viene siempre a las 4 llega tarde a una cita adelantada.
                ->sortBy(fn (Slot $slot) => [abs($slot->startsAt->getTimestamp() - $wanted->getTimestamp()), $slot->startsAt->lt($wanted)])
                ->first();

            $plan[] = [
                'date' => $wanted->startOfDay(),
                'startsAt' => $slot?->startsAt,
                'moved' => $slot !== null && ! $slot->startsAt->eq($wanted),
            ];
        }

        return $plan;
    }

    /**
     * Cambia qué se le va a hacer en la cita, cuánto dura, o las dos cosas, sin cancelarla: el paciente que venía
     * por una limpieza y termina en una curación, o el caso que necesita más tiempo. La cita no cambia de hora de
     * inicio ni de doctor. Si con la nueva duración se cruza con lo que sigue, no se guarda y se dice con qué.
     *
     * @param  int|null  $durationMinutes  Null: lo que ese doctor tarda en ese tratamiento.
     */
    public function changeTreatment(Appointment $appointment, User $by, Treatment $treatment, ?int $durationMinutes = null): Appointment
    {
        $doctor = $appointment->doctor;
        $this->assertCanManage($by, $doctor);

        if (! in_array($appointment->status, AppointmentStatus::notYetAttended(), true)) {
            throw BookingException::notChangeable();
        }

        $changesTreatment = $treatment->isNot($appointment->treatment);

        if ($changesTreatment) {
            $this->assertDoctorOffers($doctor, $treatment);
        }

        $usual = $doctor->durationFor($treatment);
        $duration = $durationMinutes ?? $usual;
        $buffer = $treatment->bufferMinutes();
        $endsAt = $appointment->starts_at->copy()->addMinutes($duration);

        return DB::transaction(function () use ($appointment, $doctor, $treatment, $changesTreatment, $usual, $duration, $buffer, $endsAt) {
            $this->lockAgenda($doctor);

            $clash = $this->availability->clashWhenExtending($appointment, $endsAt, $buffer);

            if ($clash instanceof WaitlistEntry) {
                throw BookingException::held($clash);
            }

            if ($clash !== null) {
                throw BookingException::tooLong($clash);
            }

            $before = $appointment->treatment->name.' ('.Dates::duration($appointment->durationMinutes()).')';

            $appointment->update([
                'treatment_id' => $treatment->getKey(),
                // La sesión de su plan era de otro tratamiento: la cita deja de contar como esa sesión.
                'treatment_plan_item_id' => $changesTreatment ? null : $appointment->treatment_plan_item_id,
                'ends_at' => $endsAt,
                'buffer_minutes' => $buffer,
                'custom_duration' => $duration !== $usual,
            ]);

            $appointment->refresh();
            $appointment->logEvent('changed', 'staff', ['notes' => $before.' → '.$treatment->name.' ('.Dates::duration($duration).')']);

            // El aviso que todavía no se envió debe decir el tratamiento nuevo.
            $this->outbox->refreshPending($appointment);

            return $appointment;
        });
    }

    /**
     * Paciente que llega sin cita: se le da el primer hueco de hoy con ese doctor y queda en sala de una vez.
     * No se le prepara el aviso de "cita agendada": lo tenemos delante.
     *
     * @param  array{treatment_plan_item_id?: int|null, origin?: mixed, internal_notes?: string|null}  $options
     */
    public function walkIn(User $by, Patient $patient, Doctor $doctor, Treatment $treatment, array $options = []): Appointment
    {
        $slot = $this->firstRoomToday($doctor, $treatment, $patient->getKey());

        if ($slot === null) {
            throw BookingException::noRoomToday($doctor);
        }

        return DB::transaction(function () use ($by, $patient, $doctor, $treatment, $slot, $options) {
            $appointment = $this->bookFromStaff($by, $patient, $doctor, $treatment, $slot->startsAt, [...$options, 'notify' => false]);
            $this->markArrived($appointment, $by);

            return $appointment;
        });
    }

    /**
     * Está en sala y su doctor no puede atenderlo (no vino, se atrasó): pasa con otro que hace el tratamiento, a la
     * hora en que ese doctor está libre. Sigue en sala y el nuevo doctor recibe "Llegó"; al anterior se le avisa y
     * se le quita su "Llegó". Si su hora le sirve a alguien de la lista de espera, recepción se entera.
     */
    public function handOver(Appointment $appointment, Doctor $doctor, CarbonInterface $startsAt, User $by): Appointment
    {
        /** @var Doctor $previous */
        $previous = $appointment->doctor;
        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;
        /** @var AppointmentStatus $status */
        $status = $appointment->status;
        /** @var User|null $previousUser */
        $previousUser = $previous->user;
        $this->assertCanManage($by, $previous);
        $this->assertCanManage($by, $doctor);

        if ($status !== AppointmentStatus::CheckedIn || $doctor->is($previous)) {
            throw BookingException::notChangeable();
        }

        $this->assertDoctorOffers($doctor, $treatment);

        /** @var CarbonInterface $bookedAt */
        $bookedAt = $appointment->starts_at;
        // Su hora con el doctor anterior, tal como estaba: lo que queda de ella se le puede dar a la lista de espera.
        $freed = $appointment->replicate()->setRelation('doctor', $previous);
        $this->alerts->arrivalAttended($appointment);
        $appointment = $this->move($appointment, $doctor, $startsAt, requireWorkingHours: false, actor: 'staff');
        $appointment->setRelation('doctor', $doctor);
        // Ya libre: desde cuando alguien de la lista alcanza a llegar, si su hora ya empezó.
        $waitlist = $this->waitlist->noShowNotice($freed);

        $this->alerts->patientArrived($appointment, $by);
        $this->alerts->toUser($previousUser, "{$patient->full_name} pasó con {$doctor->name}", 'Estaba en sala para su cita de las '.$bookedAt->format('H:i').'.');

        if ($waitlist) {
            $this->alerts->toReception(
                'Se liberó un horario',
                ucfirst(Dates::shortDayAndTime($waitlist['startsAt']))." con {$previous->name}. {$waitlist['text']}",
                link: $waitlist['link'],
            );
        }

        return $appointment;
    }

    /**
     * Para pasar esta cita con otro doctor: el primer hueco que ese doctor tiene hoy desde ahora, con lo que dura la
     * cita. La cita misma no cuenta como otra del paciente. Null si ya no tiene.
     */
    public function firstRoomTodayFor(Appointment $appointment, Doctor $doctor): ?Slot
    {
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;
        $duration = $appointment->custom_duration ? $appointment->durationMinutes() : $doctor->durationFor($treatment);

        return $this->availability->forPatient($appointment->patient_id)
            ->slotsFor($doctor, $treatment, today(), earliest: now(), ignoreAppointmentId: $appointment->getKey(), durationMinutes: $duration)
            ->first();
    }

    /** El primer hueco que le queda hoy a ese doctor para ese tratamiento, desde ahora. Null si ya no tiene. */
    public function firstRoomToday(Doctor $doctor, Treatment $treatment, ?int $patientId = null): ?Slot
    {
        return $this->availability->forPatient($patientId)->slotsFor($doctor, $treatment, today(), earliest: now())->first();
    }

    /**
     * Llegó antes de su hora: el primer hueco que su doctor tiene desde ahora y al menos un cuarto de hora antes de
     * su cita, con lo que dura esa cita, para pasarlo antes. Null si no es de hoy, si ya es su hora, si ya está en
     * sala o si su doctor no está libre antes (por 5 minutos no vale la pena preguntar).
     */
    public function earlierRoomToday(Appointment $appointment): ?Slot
    {
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        /** @var AppointmentStatus $status */
        $status = $appointment->status;

        if (! $startsAt->isToday() || ! $startsAt->isFuture() || ! $status->isChangeable()) {
            return null;
        }

        /** @var Doctor $doctor */
        $doctor = $appointment->doctor;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;

        return $this->availability
            ->forPatient($appointment->patient_id)
            ->slotsFor($doctor, $treatment, today(), earliest: now(), ignoreAppointmentId: $appointment->getKey(), durationMinutes: $appointment->custom_duration ? $appointment->durationMinutes() : null)
            ->first(fn (Slot $slot) => $slot->startsAt->lte(CarbonImmutable::instance($startsAt)->subMinutes(self::EARLIER_AT_LEAST_MINUTES)));
    }

    /**
     * Llegó antes y su doctor está libre: la cita pasa a esa hora (ya lo sabe, no se le avisa) y queda en sala. Su
     * hora de antes queda libre, y si a alguien de la lista de espera le sirve, recepción se entera.
     */
    public function arriveEarlier(Appointment $appointment, CarbonInterface $startsAt, User $by): Appointment
    {
        return DB::transaction(function () use ($appointment, $startsAt, $by) {
            $moved = $this->rescheduleByStaff($appointment, $startsAt, $by, agreed: true);
            $this->markArrived($moved, $by);

            return $moved;
        });
    }

    /** El paciente confirma su asistencia con el botón de su enlace personal. */
    public function confirmByPatient(Appointment $appointment): void
    {
        if ($appointment->status !== AppointmentStatus::Pending) {
            return;
        }

        $appointment->update([
            'status' => AppointmentStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_via' => ConfirmationChannel::PatientLink,
            'unconfirmed_flagged_at' => null,
        ]);

        $appointment->logEvent('confirmed', 'patient');
    }

    /** Recepción confirma (por ejemplo, después de llamar al paciente). */
    public function confirmByStaff(Appointment $appointment, User $by): void
    {
        $this->assertCanManage($by, $appointment->doctor);

        if ($appointment->status !== AppointmentStatus::Pending) {
            return;
        }

        $appointment->update([
            'status' => AppointmentStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_via' => $by->isDoctor() ? ConfirmationChannel::Doctor : ConfirmationChannel::Reception,
            'unconfirmed_flagged_at' => null,
        ]);

        $appointment->logEvent('confirmed', 'staff');
    }

    /**
     * Nivel 1: el paciente elige otro horario libre y el cambio se hace solo
     * (faltan más de 24 h, mismo doctor y tratamiento, sin fecha fija).
     */
    public function rescheduleByPatient(Appointment $appointment, CarbonInterface $startsAt): Appointment
    {
        if (! $this->policy->canChange($appointment)
            || $this->policy->rescheduleMode($appointment) !== RescheduleMode::Automatic) {
            throw BookingException::notChangeable();
        }

        $this->assertWebTimeWindow($startsAt);

        [$freedDoctor, $freedAt] = [$appointment->doctor, $appointment->starts_at];
        $appointment = $this->move($appointment, $appointment->doctor, $startsAt, requireWorkingHours: true, actor: 'patient');

        $appointment->update([
            'status' => AppointmentStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_via' => ConfirmationChannel::PatientLink,
            'unconfirmed_flagged_at' => null,
        ]);

        // Lo eligió él mismo: el aviso de un cambio anterior ya no sirve.
        $this->outbox->discardPending($appointment, MessageTemplateKey::CHANGE_NOTICES);
        $this->closeRescheduleRequests($appointment, 'El paciente movió su cita a otro horario.', 'patient');

        $waitlist = $this->waitlist->freedSlotNotice($freedDoctor, $freedAt, $appointment->patient_id);
        $this->alerts->toReception(
            'Un paciente cambió su horario',
            "{$appointment->patient->full_name} movió su cita a {$this->when($appointment)} con {$appointment->doctor->name}."
                .($waitlist ? ' En el horario que dejó, '.lcfirst($waitlist['text']) : ''),
            link: $waitlist['link'] ?? null,
        );

        return $appointment;
    }

    /**
     * Recepción o el doctor mueven la cita. El paciente recibe el aviso con el
     * nuevo horario y lo confirma con su enlace.
     */
    /**
     * @param  bool  $agreed  El nuevo horario ya se acordó con el paciente (por teléfono, en persona): queda
     *                        confirmada y no se le pide confirmar de nuevo. Lo mismo si se mueve a una hora que
     *                        ya pasó: no hay nada que confirmar ni que avisar.
     */
    public function rescheduleByStaff(Appointment $appointment, CarbonInterface $startsAt, User $by, ?Doctor $doctor = null, bool $agreed = false): Appointment
    {
        $doctor ??= $appointment->doctor;
        $agreed = $agreed || $startsAt->isPast();
        $this->assertCanManage($by, $appointment->doctor);
        $this->assertCanManage($by, $doctor);

        if (! $appointment->status->isChangeable()) {
            throw BookingException::notChangeable();
        }

        if ($doctor->isNot($appointment->doctor)) {
            $this->assertDoctorOffers($doctor, $appointment->treatment);
        }

        [$freedDoctor, $freedAt] = [$appointment->doctor, $appointment->starts_at];
        $appointment = $this->move($appointment, $doctor, $startsAt, requireWorkingHours: false, actor: 'staff');

        $appointment->update($agreed ? [
            'status' => AppointmentStatus::Confirmed,
            'confirmed_at' => now(),
            'confirmed_via' => $by->isDoctor() ? ConfirmationChannel::Doctor : ConfirmationChannel::Reception,
            'unconfirmed_flagged_at' => null,
        ] : [
            'status' => AppointmentStatus::Pending,
            'confirmed_at' => null,
            'confirmed_via' => null,
            'unconfirmed_flagged_at' => null,
        ]);

        if ($agreed) {
            // Ya lo sabe: no se le pide confirmar, y el aviso de un cambio anterior ya no sirve.
            $this->outbox->discardPending($appointment, MessageTemplateKey::CHANGE_NOTICES);
        } else {
            $this->outbox->queueForAppointment($appointment, MessageTemplateKey::Rescheduled);
        }

        $this->closeRescheduleRequests($appointment, 'La cita se movió a otro horario.', 'staff', $by);

        $waitlist = $this->waitlist->freedSlotNotice($freedDoctor, $freedAt, $appointment->patient_id);

        if ($by->isDoctor()) {
            $this->alerts->toReception(
                "{$doctor->name} movió una cita",
                "{$appointment->patient->full_name} ahora va el {$this->when($appointment)}."
                    .($agreed ? '' : ' El aviso al paciente está listo para enviar.')
                    .($waitlist ? ' En el horario que dejó, '.lcfirst($waitlist['text']) : ''),
                link: $waitlist['link'] ?? null,
            );
        } elseif ($waitlist) {
            $this->alerts->toReception(
                'Se liberó un horario',
                ucfirst(Dates::shortDayAndTime($freedAt))." con {$freedDoctor->name}. {$waitlist['text']}",
                link: $waitlist['link'],
            );
        }

        return $appointment;
    }

    /**
     * Lo que impediría al personal mover la cita a ese horario, sin moverla: la agenda lo dice apenas se suelta la
     * cita ahí, antes de preguntar nada. Null si cabe.
     */
    public function clashWhenMovedByStaff(Appointment $appointment, Doctor $doctor, CarbonInterface $startsAt): ?BookingException
    {
        return $this->clashOf($appointment, $doctor, $startsAt, requireWorkingHours: false, actor: 'staff');
    }

    public function cancelByPatient(Appointment $appointment, ?string $reason = null): void
    {
        if (! $this->policy->canSelfCancel($appointment)) {
            throw BookingException::tooLateToCancel($this->policy->selfCancelMinHours());
        }

        $this->cancel($appointment, CancelledBy::Patient, $reason);

        $waitlist = $this->waitlistNotice($appointment);
        $this->alerts->toReception(
            'Un paciente canceló su cita',
            "{$appointment->patient->full_name} canceló {$this->when($appointment)} con {$appointment->doctor->name}."
                .($waitlist ? ' '.$waitlist['text'] : ''),
            link: $waitlist['link'] ?? null,
        );
    }

    /**
     * El personal cancela la cita: porque el consultorio no podrá atender, o porque el paciente llamó o escribió para
     * cancelar (así se sabe por qué se pierden las citas).
     *
     * @param  CancelledBy  $onBehalfOf  Quién decidió cancelar.
     * @param  bool  $withLaterInSeries  También las que le siguen en su serie ("cada 4 semanas"), sin más avisos al paciente.
     * @return int Cuántas citas se cancelaron.
     */
    public function cancelByStaff(
        Appointment $appointment,
        User $by,
        ?string $reason = null,
        bool $notifyPatient = true,
        CancelledBy $onBehalfOf = CancelledBy::Clinic,
        bool $withLaterInSeries = false,
    ): int {
        $this->assertCanManage($by, $appointment->doctor);

        return DB::transaction(function () use ($appointment, $by, $reason, $notifyPatient, $onBehalfOf, $withLaterInSeries) {
            $later = $withLaterInSeries
                ? Appointment::query()->laterInSeries($appointment)->with(['doctor', 'patient'])->orderBy('starts_at')->get()
                : collect();

            $this->cancelOneByStaff($appointment, $by, $reason, $notifyPatient, $onBehalfOf);
            $later->each(fn (Appointment $next) => $this->cancelOneByStaff($next, $by, $reason, false, $onBehalfOf));

            return 1 + $later->count();
        });
    }

    private function cancelOneByStaff(Appointment $appointment, User $by, ?string $reason, bool $notifyPatient, CancelledBy $onBehalfOf): void
    {
        $this->assertCanManage($by, $appointment->doctor);

        $this->cancel($appointment, $onBehalfOf, $reason, $by);

        if ($notifyPatient) {
            $this->outbox->queueForAppointment($appointment, MessageTemplateKey::Cancelled);
        }

        $waitlist = $this->waitlistNotice($appointment);

        if ($by->isDoctor()) {
            $this->alerts->toReception(
                "{$appointment->doctor->name} canceló una cita",
                "{$appointment->patient->full_name} · {$this->when($appointment)}.".($waitlist ? ' '.$waitlist['text'] : ''),
                link: $waitlist['link'] ?? null,
            );
        } elseif ($waitlist) {
            $this->alerts->toReception(
                'Se liberó un horario',
                "{$this->when($appointment)} con {$appointment->doctor->name}. {$waitlist['text']}",
                link: $waitlist['link'],
            );
        }
    }

    /** El paciente llegó y está en sala de espera. */
    public function markArrived(Appointment $appointment, User $by): void
    {
        $this->transition($appointment, $by, AppointmentStatus::CheckedIn, [AppointmentStatus::Pending, AppointmentStatus::Confirmed], [
            'checked_in_at' => now(),
        ]);

        $this->alerts->patientArrived($appointment, $by);
    }

    /**
     * Empieza la atención (se guarda la hora real para comparar con lo programado). Si la cita era de un día
     * anterior y se registra después, se toma la hora programada: la real ya no se sabe.
     */
    public function markStarted(Appointment $appointment, User $by): void
    {
        $at = $appointment->isFromAnEarlierDay() ? $appointment->starts_at : now();

        $this->transition($appointment, $by, AppointmentStatus::InProgress, [AppointmentStatus::Pending, AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn], [
            'checked_in_at' => $appointment->checked_in_at ?? $at,
            'started_at' => $at,
        ]);
    }

    /**
     * Se atendió. Una cita cuya hora ya terminó (de hoy o de un día anterior) y que quedó sin cerrar también se
     * puede marcar después, aunque no se confirmara ni se anotara que llegó.
     */
    public function markCompleted(Appointment $appointment, User $by): void
    {
        $from = [AppointmentStatus::Confirmed, AppointmentStatus::CheckedIn, AppointmentStatus::InProgress];

        $this->transition($appointment, $by, AppointmentStatus::Completed, $appointment->ends_at->isPast() ? AppointmentStatus::open() : $from, [
            'started_at' => $appointment->started_at ?? $appointment->checked_in_at ?? $appointment->starts_at,
            'finished_at' => $appointment->isFromAnEarlierDay() ? $appointment->ends_at : now(),
        ]);

        // Cuándo vino de verdad: si se atendió antes de su hora, la hora de la cita todavía no llegó (y la ficha decía
        // "Última atención: en 20 minutos"). Cerrar tarde una cita de otro día no mueve atrás su última visita.
        /** @var CarbonInterface $startedAt */
        $startedAt = $appointment->started_at ?? $appointment->starts_at;
        $visitedAt = $startedAt->min(now());
        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var CarbonInterface|null $lastVisit */
        $lastVisit = $patient->last_visit_at;
        $patient->forceFill([
            'first_visit_at' => $patient->first_visit_at ?? $visitedAt,
            'last_visit_at' => $lastVisit?->max($visitedAt) ?? $visitedAt,
        ])->save();

        // Sin atención escrita (la cerró recepción), se carga el tratamiento de la cita, se descuentan sus materiales
        // y, si era una sesión de su plan, el plan avanza: lo programado se da por hecho.
        $this->billing->chargeAppointment($appointment, $by);
        $this->inventory->useForAppointment($appointment, $by);
        $this->plans->syncAppointment($appointment);

        // Los cuidados de ese tratamiento quedan listos en Avisos. Si la cita se cierra días después, ya no sirven.
        if (! $appointment->isFromAnEarlierDay() && filled($appointment->treatment?->aftercare)) {
            $this->outbox->queueForAppointment($appointment, MessageTemplateKey::Aftercare, extra: ['cuidados' => trim($appointment->treatment->aftercare)]);
        }
    }

    /**
     * No vino. Si todavía queda tiempo de su cita y alguien de la lista de espera puede llegar, recepción se entera
     * con el botón para ofrecérselo, como cuando se cancela (antes ese rato se perdía sin avisar a nadie).
     */
    public function markNoShow(Appointment $appointment, User $by): void
    {
        $this->transition($appointment, $by, AppointmentStatus::NoShow, AppointmentStatus::changeable(), [
            'no_show_at' => now(),
        ]);

        $waitlist = $this->waitlist->noShowNotice($appointment);

        if ($waitlist === null) {
            return;
        }

        /** @var Patient $patient */
        $patient = $appointment->patient;
        /** @var Doctor $doctor */
        $doctor = $appointment->doctor;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;

        $this->alerts->toReception(
            'Se liberó un horario',
            "{$patient->full_name} no vino a su cita de las {$startsAt->format('H:i')} con {$doctor->name}."
                ." Hay lugar desde las {$waitlist['startsAt']->format('H:i')}: {$waitlist['text']}",
            link: $waitlist['link'],
        );
    }

    /**
     * El último paso de la cita que todavía se puede deshacer, por si se marcó por error: "llegó", "no asistió",
     * "confirmar" (a mano, no la cita que nace confirmada al agendarla el personal) o "cancelar" (lo anotó alguien
     * del consultorio, aunque lo pidiera el paciente), hecho hace menos de un día. Null si no hay nada que deshacer.
     */
    public function undoableStep(Appointment $appointment): ?AppointmentStatus
    {
        $at = match ($appointment->status) {
            AppointmentStatus::CheckedIn => $appointment->checked_in_at,
            AppointmentStatus::NoShow => $appointment->no_show_at,
            AppointmentStatus::Cancelled => $appointment->cancelled_by === CancelledBy::Clinic || $appointment->cancelled_by_user_id !== null ? $appointment->cancelled_at : null,
            AppointmentStatus::Confirmed => $this->wasConfirmedByHand($appointment) ? $appointment->confirmed_at : null,
            default => null,
        };

        return $at !== null && $at->gte(now()->subHours(self::UNDO_HOURS)) ? $appointment->status : null;
    }

    /**
     * Deshace el último paso (ver undoableStep): la cita vuelve a como estaba antes y queda anotado en su historial.
     * Una cita cancelada solo vuelve a la agenda si su horario sigue libre.
     *
     * @return AppointmentStatus El paso que se deshizo.
     */
    public function undoLastStep(Appointment $appointment, User $by): AppointmentStatus
    {
        $this->assertCanManage($by, $appointment->doctor);

        $step = $this->undoableStep($appointment);

        if ($step === null) {
            throw BookingException::nothingToUndo();
        }

        return DB::transaction(function () use ($appointment, $step) {
            if ($step === AppointmentStatus::Cancelled) {
                $this->assertStillFree($appointment);
            }

            $before = $appointment->confirmed_at ? AppointmentStatus::Confirmed : AppointmentStatus::Pending;

            $appointment->update(match ($step) {
                AppointmentStatus::Confirmed => ['status' => AppointmentStatus::Pending, 'confirmed_at' => null, 'confirmed_via' => null],
                AppointmentStatus::CheckedIn => ['status' => $before, 'checked_in_at' => null],
                AppointmentStatus::NoShow => ['status' => $before, 'no_show_at' => null],
                AppointmentStatus::Cancelled => ['status' => $before, 'cancelled_at' => null, 'cancelled_by' => null, 'cancelled_by_user_id' => null, 'cancellation_reason' => null],
            });

            $appointment->logEvent('undone', 'staff', ['meta' => ['step' => $step->value]]);

            if ($step === AppointmentStatus::CheckedIn) {
                // El doctor ya no tiene a nadie esperando: su aviso de "llegó" queda como leído.
                $this->alerts->arrivalAttended($appointment);
            }

            if ($step === AppointmentStatus::Cancelled) {
                // El aviso de la cancelación que aún no se envió ya no corresponde.
                $this->outbox->discardPending($appointment, MessageTemplateKey::Cancelled);
            }

            return $step;
        });
    }

    /**
     * Una solicitud de cambio pendiente deja de tener sentido cuando la cita se mueve por otro lado, se cancela,
     * sigue su curso o ya pasó: se cierra sola, con el motivo, y queda anotado en el historial de la cita.
     *
     * @param  string  $actor  Quién lo provocó: patient | staff | system.
     * @return int Cuántas solicitudes cerró.
     */
    public function closeRescheduleRequests(Appointment $appointment, string $why, string $actor = 'system', ?User $by = null): int
    {
        $closed = $appointment->rescheduleRequests()
            ->where('status', RescheduleRequestStatus::Pending)
            ->update([
                'status' => RescheduleRequestStatus::Expired,
                'resolved_at' => now(),
                'resolved_by_user_id' => $by?->getKey(),
                'response_note' => $why,
            ]);

        if ($closed > 0) {
            $appointment->events()->create(['type' => 'reschedule_expired', 'actor' => $actor, 'user_id' => $by?->getKey(), 'notes' => $why]);
        }

        return $closed;
    }

    /** Asegura que el doctor (o recepción) solo toque las agendas que le corresponden. */
    public function assertCanManage(User $user, Doctor $doctor): void
    {
        if ($user->managesAllAgendas()) {
            return;
        }

        if ($user->isDoctor() && $user->doctorId() === $doctor->getKey()) {
            return;
        }

        throw new AuthorizationException('Solo puedes manejar tu propia agenda.');
    }

    /** La confirmó una persona del consultorio después de creada (la que agenda el personal ya nace confirmada). */
    private function wasConfirmedByHand(Appointment $appointment): bool
    {
        return in_array($appointment->confirmed_via, [ConfirmationChannel::Reception, ConfirmationChannel::Doctor], true)
            && $appointment->confirmed_at !== null
            && ($appointment->created_at === null || $appointment->confirmed_at->gt($appointment->created_at));
    }

    /** Antes de devolver una cita cancelada a la agenda: su horario no debe haberse ocupado ni apartado mientras tanto. */
    private function assertStillFree(Appointment $appointment): void
    {
        $this->lockAgenda($appointment->doctor);

        $duration = $appointment->durationMinutes();
        $availability = $this->availability->forPatient($appointment->patient_id);

        if ($hold = $availability->holdAt($appointment->doctor, $appointment->starts_at, $duration, $appointment->buffer_minutes)) {
            throw BookingException::held($hold);
        }

        // Un sobrecupo ya iba encima de otra cita: para volver solo importa que no haya un bloqueo.
        $clash = $appointment->is_overbooked
            ? $availability->blockAt($appointment->doctor, $appointment->starts_at, $duration)
            : $availability->clashAt($appointment->doctor, $appointment->starts_at, $duration, $appointment->buffer_minutes, $appointment->getKey());

        if ($clash !== null) {
            throw BookingException::slotNoLongerFree();
        }

        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;

        if ($own = $availability->patientClashAt($startsAt, $duration, $appointment->getKey())) {
            throw BookingException::patientBusy($own);
        }
    }

    /**
     * Lo que la cita ocuparía con ese doctor: la duración que se le puso a mano se conserva (si no, la que ese doctor
     * tarda en el tratamiento) y el tiempo para preparar el sillón que pide el tratamiento.
     *
     * @return array{0: int, 1: int} Minutos de la cita y minutos de esterilización.
     */
    private function lengthWith(Appointment $appointment, Doctor $doctor): array
    {
        $treatment = $appointment->treatment;

        return [
            $appointment->custom_duration ? $appointment->durationMinutes() : $doctor->durationFor($treatment),
            $treatment->bufferMinutes(),
        ];
    }

    /**
     * Lo que impide poner la cita en ese horario: está apartado para alguien de la lista de espera, se cruza con otra
     * cita o con un bloqueo, o el paciente ya está a esa hora en otro sillón. Null si cabe. Al paciente no se le dice
     * con quién se cruza.
     */
    private function clashOf(Appointment $appointment, Doctor $doctor, CarbonInterface $startsAt, bool $requireWorkingHours, string $actor): ?BookingException
    {
        [$duration, $buffer] = $this->lengthWith($appointment, $doctor);
        $availability = $this->availability->forPatient($appointment->patient_id);

        if ($actor !== 'patient' && ($hold = $availability->holdAt($doctor, $startsAt, $duration, $buffer))) {
            return BookingException::held($hold);
        }

        if (! $availability->isFree($doctor, $startsAt, $duration, $buffer, $appointment->getKey(), $requireWorkingHours)) {
            return $actor === 'patient'
                ? BookingException::slotTaken()
                : BookingException::overlaps($availability->clashAt($doctor, $startsAt, $duration, $buffer, $appointment->getKey()));
        }

        if ($own = $availability->patientClashAt($startsAt, $duration, $appointment->getKey())) {
            return $actor === 'patient' ? BookingException::alreadyBookedThen() : BookingException::patientBusy($own);
        }

        return null;
    }

    private function move(Appointment $appointment, Doctor $doctor, CarbonInterface $startsAt, bool $requireWorkingHours, string $actor): Appointment
    {
        [$duration, $buffer] = $this->lengthWith($appointment, $doctor);

        return DB::transaction(function () use ($appointment, $doctor, $startsAt, $requireWorkingHours, $actor, $duration, $buffer) {
            $this->lockAgenda($doctor);

            if ($clash = $this->clashOf($appointment, $doctor, $startsAt, $requireWorkingHours, $actor)) {
                throw $clash;
            }

            $from = $appointment->starts_at;

            $appointment->update([
                'doctor_id' => $doctor->getKey(),
                'starts_at' => $startsAt,
                'ends_at' => $startsAt->copy()->addMinutes($duration),
                'buffer_minutes' => $buffer,
                // Solo se mueve a un horario libre: deja de ser un sobrecupo.
                'is_overbooked' => false,
                'reschedule_count' => $appointment->reschedule_count + 1,
            ]);

            $appointment->logEvent('rescheduled', $actor, ['from_starts_at' => $from, 'to_starts_at' => $startsAt]);

            // Adelantarle la cita es justo lo que esperaba en la lista.
            if ($startsAt->lt($from)) {
                $this->waitlist->settle($appointment);
            }

            $appointment->refresh();

            // Lo que todavía no se envió dice el horario y el doctor nuevos, venga de donde venga el cambio. El
            // recordatorio sigue (con la hora nueva) solo si a esa hora ya le toca; si no, sale el día que le toque.
            if (! app(AppointmentReminders::class)->isTimeToRemind($appointment)) {
                $this->outbox->discardPending($appointment, MessageTemplateKey::Reminder);
            }

            // Ya tiene otro horario: el aviso que le pedía elegir uno (ese día no se atendía) ya no sirve.
            $this->outbox->discardPending($appointment, MessageTemplateKey::DayClosed);
            $this->outbox->rebuildPending($appointment);

            // El enlace sigue sirviendo para el nuevo horario.
            $this->links->extendForAppointment($appointment);

            return $appointment;
        });
    }

    /** @param  list<AppointmentStatus>  $from */
    private function transition(Appointment $appointment, User $by, AppointmentStatus $to, array $from, array $attributes): void
    {
        $this->assertCanManage($by, $appointment->doctor);

        if (! in_array($appointment->status, $from, true)) {
            throw BookingException::notChangeable();
        }

        $wasWaiting = $appointment->status === AppointmentStatus::CheckedIn;

        $appointment->update(['status' => $to] + $attributes);
        $appointment->logEvent($to->value, 'staff');
        $this->closeRescheduleRequests(
            $appointment,
            $to === AppointmentStatus::NoShow ? 'El paciente no asistió a la cita.' : 'El paciente vino a la cita.',
            'staff',
            $by,
        );

        // Ya pasó con el doctor (o no vino): lo que no se envió sobre la fecha ya no sirve. Un "Su cita es mañana" o un
        // "Su cita quedó como estaba" que sale después de atenderla solo confunde. Al llegar todavía no: "Llegó" se
        // puede deshacer, y si llega antes, sus avisos se rehacen con la hora nueva.
        if (in_array($to, [AppointmentStatus::InProgress, AppointmentStatus::Completed, AppointmentStatus::NoShow], true)) {
            $this->outbox->discardPending($appointment, [...MessageTemplateKey::TELLS_THE_DATE, MessageTemplateKey::RescheduleRejected, MessageTemplateKey::DayClosed]);
        }

        if ($wasWaiting) {
            $this->alerts->arrivalAttended($appointment);
        }
    }

    private function cancel(Appointment $appointment, CancelledBy $by, ?string $reason, ?User $user = null): void
    {
        if (! $appointment->status->isChangeable()) {
            throw BookingException::notChangeable();
        }

        $appointment->update([
            'status' => AppointmentStatus::Cancelled,
            'cancelled_at' => now(),
            'cancelled_by' => $by,
            'cancelled_by_user_id' => $user?->getKey(),
            'cancellation_reason' => $reason,
        ]);

        // Lo anotó alguien del consultorio, aunque cancelara por pedido del paciente.
        $actor = $user === null && $by === CancelledBy::Patient ? 'patient' : 'staff';

        $appointment->logEvent('cancelled', $actor, ['notes' => $reason]);
        $this->outbox->discardPending($appointment);
        $this->closeRescheduleRequests($appointment, 'La cita se canceló.', $actor, $user);
    }

    /**
     * Desde un dispositivo no recordado no se muestran ni se eligen familiares
     * (para no exponer datos). Se reutiliza el paciente si el nombre coincide.
     */
    private function resolveWebPatient(Account $account, WebBookingData $data, bool $recognized): Patient
    {
        if ($data->patientId !== null) {
            if (! $recognized) {
                throw new AuthorizationException('Para elegir a un familiar registrado, abre la web desde tu enlace de WhatsApp.');
            }

            return $account->patients()->findOrFail($data->patientId);
        }

        // "Maria quispe" y "María  Quispe" son la misma persona: sin esto, cada forma de escribirlo crea otro paciente.
        $existing = $account->patients()->get()->first(
            fn (Patient $patient) => FamilyNames::comparable((string) $patient->first_name) === FamilyNames::comparable((string) $data->firstName)
                && FamilyNames::comparable((string) $patient->last_name) === FamilyNames::comparable((string) $data->lastName)
        );

        if ($existing) {
            return $existing;
        }

        $hasHolder = $account->patients()->where('relationship', PatientRelationship::Self)->exists();

        return new Patient([
            'account_id' => $account->getKey(),
            'first_name' => trim((string) $data->firstName),
            'last_name' => trim((string) $data->lastName),
            'birth_date' => $data->birthDate,
            'relationship' => $hasHolder && $data->relationship === PatientRelationship::Self
                ? PatientRelationship::Other
                : $data->relationship,
            'origin' => $data->origin,
        ]);
    }

    /**
     * Una persona nueva en un número ya registrado la agrega la familia: desde su celular, o entrando a Mi cuenta con
     * su enlace. Desde otro celular solo se reserva para quien ya está en ese número (escribiendo su nombre). Antes
     * cualquiera podía escribir un número ajeno y crear ahí un paciente con cada nombre que inventara. La web no
     * muestra quiénes están en el número: diría quién se atiende en el consultorio a quien escriba un número ajeno.
     *
     * @throws BookingException
     */
    private function assertNewPersonFromTheFamily(Account $account, Patient $patient, bool $recognized): void
    {
        if (! $recognized && ! $patient->exists && $account->patients()->exists()) {
            throw BookingException::newPersonNeedsMyAccount();
        }
    }

    private function assertWebLimits(Account $account, Patient $patient): void
    {
        $futureWeb = fn () => Appointment::query()
            ->where('booked_via', BookingChannel::Web)
            ->whereIn('status', AppointmentStatus::changeable())
            ->where('starts_at', '>=', now());

        $perPatient = (int) Setting::get('booking.max_web_appointments_per_patient', 2);

        if ($patient->exists && $futureWeb()->whereBelongsTo($patient)->count() >= $perPatient) {
            throw BookingException::patientLimit($perPatient);
        }

        $perPhone = $account->webBookingLimit();
        $accountCount = $futureWeb()->whereHas('patient', fn ($q) => $q->whereBelongsTo($account))->count();

        if ($accountCount >= $perPhone) {
            throw BookingException::phoneLimit($perPhone);
        }
    }

    private function assertWebTimeWindow(CarbonInterface $startsAt): void
    {
        if ($startsAt->lt(now()->addMinutes((int) Setting::get('booking.min_lead_minutes', 120)))) {
            throw BookingException::tooSoon();
        }

        $horizon = (int) Setting::get('booking.horizon_days', 45);

        if ($startsAt->gt(now()->addDays($horizon)->endOfDay())) {
            throw BookingException::tooFar($horizon);
        }
    }

    private function assertDoctorOffers(Doctor $doctor, Treatment $treatment): void
    {
        if (! $doctor->treatments()->whereKey($treatment->getKey())->exists()) {
            throw BookingException::doctorDoesNotOfferTreatment();
        }
    }

    /** Bloquea la fila del doctor mientras dura la transacción: dos reservas no pueden cruzarse. */
    private function lockAgenda(Doctor $doctor): void
    {
        Doctor::query()->whereKey($doctor->getKey())->lockForUpdate()->first();
    }

    /**
     * Si alguien de la lista de espera puede tomar el horario que se liberó: el texto para la alerta
     * y el botón que abre la agenda con el horario ofrecido al primero que lo espera.
     *
     * @return array{text: string, link: array{label: string, url: string}}|null
     */
    private function waitlistNotice(Appointment $appointment): ?array
    {
        return $this->waitlist->freedSlotNotice($appointment->doctor, $appointment->starts_at, $appointment->patient_id);
    }

    private function when(Appointment $appointment): string
    {
        return Dates::shortDayAndTime($appointment->starts_at);
    }
}
