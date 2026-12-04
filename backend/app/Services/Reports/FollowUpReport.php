<?php

namespace App\Services\Reports;

use App\Enums\AppointmentStatus;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Models\Appointment;
use App\Models\FollowUpContact;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\TreatmentPlan;
use App\Models\WhatsappMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lo que dio el seguimiento en el período: a quién se contactó desde "Por hacer hoy" (con "Resultado" o con su
 * WhatsApp de seguimiento, así cuenta aunque no se anote el resultado), qué pasó, por qué no les interesa, quién
 * volvió (pidió cita o aceptó el presupuesto desde el día del contacto) y cuánto pagó desde entonces. Lo que pasó
 * después se mira hasta hoy: un contacto de fin de mes puede volver en el mes que sigue.
 *
 * @phpstan-type Contact array{patient_id: int, topic: FollowUpTopic, at: CarbonImmutable, result: FollowUpContact|null}
 * @phpstan-type Row array{patient: Patient, topic: FollowUpTopic, since: CarbonImmutable, last_at: CarbonImmutable, result: FollowUpContact|null, came_back: string|null, paid: float}
 */
final class FollowUpReport
{
    public function __construct(public readonly ReportPeriod $period) {}

    /**
     * Una fila por paciente y por motivo, el contacto más reciente primero.
     *
     * @return Collection<int, Row>
     */
    public function rows(): Collection
    {
        $contacts = $this->recorded()->concat($this->written());
        $patients = Patient::query()->whereKey($contacts->pluck('patient_id')->unique()->values()->all())->get()->keyBy('id');

        if ($patients->isEmpty()) {
            return collect();
        }

        $ids = $patients->keys()->all();
        $from = $this->period->from;
        $visits = Appointment::query()->whereIn('patient_id', $ids)->whereIn('status', AppointmentStatus::occupying())->where('created_at', '>=', $from)->orderBy('created_at')->get()->groupBy('patient_id');
        $accepted = TreatmentPlan::query()->whereIn('patient_id', $ids)->where('accepted_at', '>=', $from)->orderBy('accepted_at')->get()->groupBy('patient_id');
        $payments = Payment::query()->whereIn('patient_id', $ids)->whereNull('voided_at')->where('paid_at', '>=', $from)->get()->groupBy('patient_id');

        $byPatient = $contacts->groupBy('patient_id');

        return $patients->toBase()
            ->flatMap(fn (Patient $patient) => $byPatient->get($patient->getKey(), collect())
                ->groupBy(fn (array $contact) => $contact['topic']->value)
                ->map(fn (Collection $same) => self::row(
                    $patient,
                    $same,
                    $visits->get($patient->getKey(), collect()),
                    $accepted->get($patient->getKey(), collect()),
                    $payments->get($patient->getKey(), collect()),
                ))
                ->values())
            ->sortByDesc(fn (array $row) => $row['last_at']->getTimestamp())
            ->values();
    }

    /**
     * Los contactos con un paciente por un mismo motivo, en una fila: desde el primero (el día entero: si primero se
     * le dio la cita y después se anotó "Agendó", igual cuenta), lo último que se anotó y lo que hizo después.
     *
     * @param  Collection<int, Contact>  $same
     * @param  Collection<int, Appointment>  $visits
     * @param  Collection<int, TreatmentPlan>  $accepted
     * @param  Collection<int, Payment>  $payments
     * @return Row
     */
    private static function row(Patient $patient, Collection $same, Collection $visits, Collection $accepted, Collection $payments): array
    {
        $same = $same->sortBy(fn (array $contact) => $contact['at']->getTimestamp())->values();
        $topic = $same->first()['topic'];
        $since = $same->first()['at']->startOfDay();
        $cameBack = self::cameBack($topic, $since, $visits, $accepted);

        return [
            'patient' => $patient,
            'topic' => $topic,
            'since' => $since,
            'last_at' => $same->last()['at'],
            'result' => $same->map(fn (array $contact): ?FollowUpContact => $contact['result'])->filter()->last(),
            'came_back' => $cameBack,
            'paid' => $cameBack === null ? 0.0 : round((float) $payments
                ->filter(fn (Payment $payment) => CarbonImmutable::parse($payment->paid_at)->gte($since))
                ->sum('amount'), 2),
        ];
    }

    /**
     * Los números del período: contactos, cuántos volvieron, lo que pagaron (cada paciente una vez, aunque se le
     * buscara por dos motivos), qué pasó y por qué no les interesa.
     *
     * @param  Collection<int, Row>  $rows
     * @return array{contacted: int, came_back: int, recovered: float, results: array<string, int>, reasons: array<string, int>}
     */
    public static function summary(Collection $rows): array
    {
        $results = collect(FollowUpResult::cases())
            ->mapWithKeys(fn (FollowUpResult $result) => [$result->getLabel() => $rows->filter(fn (array $row) => $row['result']?->result === $result)->count()]);
        $reasons = collect(FollowUpReason::cases())
            ->mapWithKeys(fn (FollowUpReason $reason) => [$reason->getLabel() => $rows->filter(fn (array $row) => $row['result']?->result === FollowUpResult::Declined && $row['result']->reason === $reason)->count()]);

        return [
            'contacted' => $rows->count(),
            'came_back' => $rows->whereNotNull('came_back')->count(),
            'recovered' => round((float) $rows->groupBy(fn (array $row) => $row['patient']->getKey())->sum(fn (Collection $same) => $same->max('paid')), 2),
            'results' => $results->put('Sin resultado anotado', $rows->whereNull('result')->count())->filter()->all(),
            'reasons' => $reasons->filter()->sortDesc()->all(),
        ];
    }

    /**
     * Lo que se anotó con "Resultado" en el período.
     *
     * @return Collection<int, Contact>
     */
    private function recorded(): Collection
    {
        return FollowUpContact::query()
            ->whereBetween('contacted_at', [$this->period->from, $this->period->to])
            ->get()
            ->map(fn (FollowUpContact $contact) => self::contact((int) $contact->patient_id, $contact->topic, CarbonImmutable::instance($contact->contacted_at), $contact))
            ->toBase();
    }

    /**
     * Los WhatsApp de seguimiento que se enviaron en el período: también son un contacto, aunque no se anote qué pasó.
     *
     * @return Collection<int, Contact>
     */
    private function written(): Collection
    {
        return WhatsappMessage::query()
            ->whereIn('template_key', array_map(fn (FollowUpTopic $topic) => $topic->template(), FollowUpTopic::cases()))
            ->where('status', MessageStatus::Sent)
            ->whereBetween('sent_at', [$this->period->from, $this->period->to])
            ->whereNotNull('patient_id')
            ->get()
            ->map(function (WhatsappMessage $message): ?array {
                $key = data_get($message, 'template_key');
                $topic = $key instanceof MessageTemplateKey ? FollowUpTopic::fromTemplate($key) : null;

                return $topic ? self::contact((int) $message->patient_id, $topic, CarbonImmutable::parse($message->sent_at), null) : null;
            })
            ->filter()
            ->values()
            ->toBase();
    }

    /** @return Contact */
    private static function contact(int $patientId, FollowUpTopic $topic, CarbonImmutable $at, ?FollowUpContact $result): array
    {
        return ['patient_id' => $patientId, 'topic' => $topic, 'at' => $at, 'result' => $result];
    }

    /**
     * "Aceptó el presupuesto el 12 nov.", "Vino el 12 nov." o "Tiene cita el 15 dic.": lo primero que hizo desde el
     * día del contacto. Null si todavía nada.
     *
     * @param  Collection<int, Appointment>  $visits
     * @param  Collection<int, TreatmentPlan>  $accepted
     */
    private static function cameBack(FollowUpTopic $topic, CarbonImmutable $since, Collection $visits, Collection $accepted): ?string
    {
        $acceptedOn = $topic === FollowUpTopic::Proposed
            ? $accepted->map(fn (TreatmentPlan $plan) => CarbonImmutable::parse($plan->accepted_at))->first(fn (CarbonImmutable $on) => $on->gte($since))
            : null;

        if ($acceptedOn) {
            return 'Aceptó el presupuesto el '.$acceptedOn->translatedFormat('j M');
        }

        // Una cita pedida desde el contacto y para ese día o después (no una vieja que se cargó tarde).
        $visit = $visits->first(fn (Appointment $appointment) => $appointment->created_at->gte($since) && CarbonImmutable::parse($appointment->starts_at)->gte($since));

        if ($visit === null) {
            return null;
        }

        $day = CarbonImmutable::parse($visit->starts_at)->translatedFormat('j M');

        return in_array(data_get($visit, 'status'), AppointmentStatus::changeable(), true) ? 'Tiene cita el '.$day : 'Vino el '.$day;
    }
}
