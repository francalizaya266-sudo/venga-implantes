<?php

namespace App\Services\Clinical;

use App\Enums\TreatmentKind;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Treatment;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;

/**
 * La cirugía del implante: la lista de lo que se revisa antes de anestesiar y su informe en una hoja.
 *
 * La lista tiene cuatro puntos. Dos los sabe el sistema: el consentimiento firmado y el implante a usar (la marca y la
 * medida que se anotan en la evolución, las mismas que después salen en su carné). Los otros dos los marca el doctor
 * de un toque: la tomografía revisada y la medicación previa (la tomó, o no lleva). Cada toque se guarda en el momento
 * y queda en la auditoría con quién y cuándo. Si el consultorio no usa ningún texto de consentimiento para la cita, el
 * consentimiento también se marca a mano: se firmó en papel.
 *
 * @phpstan-type Check array{key: string, label: string, done: bool, detail: string|null, manual: bool, value: string|null}
 */
final class ImplantSurgery
{
    /** @var array<string, list<string>> Lo que se marca a mano y sus respuestas: tocar la marcada la quita. */
    public const MARKS = [
        'consent' => ['signed'],
        'tomography' => ['reviewed'],
        'premedication' => ['taken', 'none'],
    ];

    /** @var array<string, string> Lo que quedó sin marcar, como se dice al terminar. */
    private const UNMARKED = [
        'consent' => 'el consentimiento firmado',
        'tomography' => 'la tomografía revisada',
        'premedication' => 'la medicación previa',
    ];

    public static function reportUrl(Consultation|int $consultation): string
    {
        return Filament::getPanel('admin')->route('print.surgery', ['consultation' => $consultation]);
    }

    /**
     * Si en esta atención, todavía abierta, se coloca un implante: es de implante y no es solo la sesión del pilar o de
     * la corona (las de un implante del plan que ya tuvo su cirugía). Terminada, lo dice su carné (ImplantCard).
     */
    public static function isPlanned(Consultation $consultation): bool
    {
        if ($consultation->closed_at !== null || $consultation->procedureKind() !== TreatmentKind::Implant) {
            return false;
        }

        /** @var Collection<int, TreatmentPlanItem> $worked */
        $worked = $consultation->planItems()->with('treatment')->get();
        // Las sesiones hechas cuentan solo las atenciones terminadas: en la de la cirugía, el implante todavía va en 0.
        $sessionsDone = $worked
            ->filter(fn (TreatmentPlanItem $item) => self::isImplant($item))
            ->map(fn (TreatmentPlanItem $item) => (int) $item->sessions_done);

        return $sessionsDone->isEmpty() || $sessionsDone->contains(0);
    }

    private static function isImplant(TreatmentPlanItem $item): bool
    {
        /** @var Treatment|null $treatment */
        $treatment = $item->treatment;

        return TreatmentKind::for($treatment) === TreatmentKind::Implant;
    }

    /**
     * Los cuatro puntos, en el orden en que se revisan, con lo que dice cada uno.
     *
     * @param  array<string, mixed>|null  $details  Los datos de la evolución como están en pantalla; sin ellos, los guardados.
     * @return list<Check>
     */
    public static function checklist(Consultation $consultation, ?array $details = null): array
    {
        $marks = self::validMarks($consultation->surgery_checklist ?? []);
        $details ??= $consultation->procedure_details ?? [];
        $implant = ImplantCard::toUse($details);
        $tooth = trim((string) ($details['tooth'] ?? ''));
        $chosen = collect([$tooth !== '' ? 'Pieza '.$tooth : null, $implant['line']])->filter()->implode(' · ');

        return [
            self::consentCheck($consultation, $marks['consent'] ?? null),
            [
                'key' => 'tomography',
                'label' => 'Tomografía revisada',
                'done' => isset($marks['tomography']),
                'detail' => null,
                'manual' => true,
                'value' => $marks['tomography'] ?? null,
            ],
            [
                'key' => 'premedication',
                'label' => 'Medicación previa',
                'done' => isset($marks['premedication']),
                'detail' => match ($marks['premedication'] ?? null) {
                    'taken' => 'La tomó.',
                    'none' => 'No lleva.',
                    default => null,
                },
                'manual' => true,
                'value' => $marks['premedication'] ?? null,
            ],
            [
                'key' => 'implant',
                'label' => 'Implante a usar',
                'done' => $implant['missing'] === [],
                'detail' => collect([
                    $chosen !== '' ? $chosen.'.' : null,
                    $implant['missing'] !== [] ? 'Falta anotar '.ImplantCard::missingText($implant['missing']).'.' : null,
                ])->filter()->implode(' '),
                'manual' => false,
                'value' => null,
            ],
        ];
    }

    /**
     * Marca o desmarca un punto de un toque: tocar la respuesta ya marcada la quita. Solo en una cirugía abierta, solo
     * quien atiende y solo lo que se marca a mano, con una de sus respuestas: lo demás no se guarda.
     */
    public static function mark(Consultation $consultation, string $check, string $value, User $by): void
    {
        $item = collect(self::checklist($consultation))->firstWhere('key', $check);

        if ($item === null || ! $item['manual'] || ! in_array($value, self::MARKS[$check], true) || ! self::isPlanned($consultation)) {
            return;
        }

        app(ConsultationService::class)->assertWritable($consultation, $by);

        $marks = self::validMarks($consultation->surgery_checklist ?? []);
        $marks[$check] = ($marks[$check] ?? null) === $value ? null : $value;

        $consultation->update(['surgery_checklist' => array_filter($marks) ?: null]);
    }

    /**
     * Lo que quedó sin marcar en la lista y el implante sin anotar, para avisarlo antes de terminar. El consentimiento
     * que se firma en la pantalla ya se avisa aparte.
     *
     * @param  array<string, mixed>  $details  Los datos de la evolución en pantalla.
     * @return list<string>
     */
    public static function closingChecks(Consultation $consultation, array $details): array
    {
        if (! self::isPlanned($consultation)) {
            return [];
        }

        $unmarked = collect(self::checklist($consultation, $details))
            ->filter(fn (array $check) => $check['manual'] && ! $check['done'])
            ->map(fn (array $check) => self::UNMARKED[$check['key']])
            ->values()
            ->all();
        $implant = ImplantCard::toUse($details)['missing'];

        return array_values(array_filter([
            $unmarked !== [] ? 'En la lista de la cirugía falta marcar '.ImplantCard::missingText($unmarked).'.' : null,
            $implant !== [] ? 'Falta anotar el implante que se colocó: '.ImplantCard::missingText($implant).'. Van en su carné y en el informe de la cirugía.' : null,
        ]));
    }

    /**
     * El consentimiento lo sabe el sistema cuando la cita pide uno (el del implante o el general): firmado, con cuándo,
     * o por firmar. Si no pide ninguno, o la atención no tiene cita, se firma en papel y se marca aquí.
     *
     * @return Check
     */
    private static function consentCheck(Consultation $consultation, ?string $mark): array
    {
        /** @var Appointment|null $appointment */
        $appointment = $consultation->appointment;
        $consents = app(ConsentService::class);
        $signed = $appointment ? $consents->signedForVisit($appointment) : null;

        if ($signed === null) {
            return ['key' => 'consent', 'label' => 'Consentimiento firmado', 'done' => $mark !== null, 'detail' => $mark !== null ? 'En papel.' : null, 'manual' => true, 'value' => $mark];
        }

        /** @var CarbonInterface|null $signedAt */
        $signedAt = $signed ? $consents->signedConsentForVisit($appointment)?->signed_at : null;

        return [
            'key' => 'consent',
            'label' => 'Consentimiento firmado',
            'done' => $signed,
            'detail' => match (true) {
                $signedAt !== null => 'El '.$signedAt->format('d/m/Y').' a las '.$signedAt->format('H:i').'.',
                $signed => null,
                default => 'Falta que lo firme.',
            },
            'manual' => false,
            'value' => null,
        ];
    }

    /**
     * Lo marcado que es una de las respuestas de su punto: lo demás no cuenta.
     *
     * @param  array<array-key, mixed>  $marks
     * @return array<string, string>
     */
    private static function validMarks(array $marks): array
    {
        return collect(self::MARKS)
            ->filter(fn (array $values, string $check) => in_array($marks[$check] ?? null, $values, true))
            ->map(fn (array $values, string $check) => (string) $marks[$check])
            ->all();
    }
}
