<?php

namespace App\Services\Patients;

use App\Enums\AppointmentStatus;
use App\Enums\MessageTemplateKey;
use App\Filament\Pages\SurveyReport;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\SatisfactionSurvey;
use App\Models\Setting;
use App\Models\User;
use App\Services\StaffAlerts;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Dates;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La encuesta de una pregunta: al día siguiente de la atención, "del 0 al 10, ¿nos recomendarías?" por WhatsApp. Se
 * responde con un toque en su enlace; una nota de 6 o menos le avisa a quien administra para que llame. No decide a
 * quién se le pide la opinión en Google: eso sigue igual para todos (Google prohíbe pedírsela solo a los contentos).
 */
final class SatisfactionSurveys
{
    /** Días hacia atrás que se miran: lo atendido el sábado se pregunta el lunes si el domingo nadie prendió la laptop. */
    private const LOOK_BACK_DAYS = 3;

    public function __construct(
        private readonly WhatsAppOutbox $outbox,
        private readonly StaffAlerts $alerts,
    ) {}

    /** Si está encendida en Ajustes › Avisos (viene encendida cuando los avisos salen solos). */
    public static function isOn(): bool
    {
        return (bool) Setting::get('surveys.enabled');
    }

    /**
     * Deja en la bandeja de WhatsApp la encuesta de lo atendido hasta ayer: una por celular (la de su primera
     * atención, si vino con su familia), y no a un celular al que se le preguntó en los últimos 90 días.
     *
     * @return int Cuántas preparó.
     */
    public function prepare(): int
    {
        if (! self::isOn()) {
            return 0;
        }

        $visits = Appointment::query()
            ->where('status', AppointmentStatus::Completed)
            ->where('starts_at', '>=', today()->subDays(self::LOOK_BACK_DAYS))
            ->where('starts_at', '<', today())
            ->whereHas('patient.account')
            ->with('patient.account')
            ->orderBy('starts_at')
            ->get()
            ->unique('patient.account_id');

        $prepared = 0;

        foreach ($visits as $visit) {
            /** @var Patient $patient */
            $patient = $visit->patient;

            if (! $this->askedRecently($patient)) {
                $this->ask($visit, $patient);
                $prepared++;
            }
        }

        return $prepared;
    }

    /**
     * Su nota y su comentario. Si la nota es de 6 o menos y antes no lo era, quien administra se entera en la
     * campana para llamarlo.
     */
    public function answer(SatisfactionSurvey $survey, int $score, ?string $comment): void
    {
        $wasLow = $survey->isLow();

        $survey->update([
            'score' => $score,
            'comment' => filled($comment) ? Str::limit(trim($comment), 500, '') : null,
            'answered_at' => $survey->answered_at ?? now(),
        ]);

        if ($survey->isLow() && ! $wasLow) {
            $this->alertLowScore($survey);
        }
    }

    /** Quien administra ya lo llamó: queda anotado con lo que se habló y sale de "Por llamar". */
    public function markCalled(SatisfactionSurvey $survey, User $by, ?string $note): void
    {
        $survey->update([
            'called_at' => now(),
            'called_by_user_id' => $by->getKey(),
            'call_note' => filled($note) ? Str::limit(trim($note), 300, '') : null,
        ]);
    }

    private function askedRecently(Patient $patient): bool
    {
        return SatisfactionSurvey::query()
            ->whereHas('patient', fn ($patients) => $patients->where('account_id', $patient->account_id))
            ->where('created_at', '>=', now()->subDays(SatisfactionSurvey::ASK_AGAIN_AFTER_DAYS))
            ->exists();
    }

    private function ask(Appointment $visit, Patient $patient): void
    {
        /** @var Account $account */
        $account = $patient->account;
        /** @var CarbonInterface $visitedAt */
        $visitedAt = $visit->starts_at;

        DB::transaction(function () use ($visit, $patient, $account, $visitedAt) {
            $survey = SatisfactionSurvey::create([
                'patient_id' => $patient->getKey(),
                'appointment_id' => $visit->getKey(),
                'doctor_id' => $visit->doctor_id,
                'token' => Str::random(32),
                'visited_on' => $visitedAt->toDateString(),
            ]);

            $message = $this->outbox->queueForAccount($account, MessageTemplateKey::SatisfactionSurvey, [
                'nombre' => $patient->first_name,
                'encuesta' => $survey->url(),
            ], $patient->getKey());

            $survey->update(['whatsapp_message_id' => $message->getKey()]);
        });
    }

    private function alertLowScore(SatisfactionSurvey $survey): void
    {
        $survey->loadMissing(['patient', 'doctor']);
        $doctor = $survey->doctor?->name;

        $this->alerts->toAdmins(
            'Nota baja: '.$survey->patient->full_name.' puso '.$survey->score.' de 10',
            'Por su atención del '.Str::lcfirst(Dates::day($survey->visited_on)).($doctor ? ' con '.$doctor : '').'. Llama para saber qué pasó.'
                .(filled($survey->comment) ? ' Escribió: «'.Str::limit((string) $survey->comment, 140).'»' : ''),
            link: ['label' => 'Ver la encuesta', 'url' => SurveyReport::getUrl()],
        );
    }
}
