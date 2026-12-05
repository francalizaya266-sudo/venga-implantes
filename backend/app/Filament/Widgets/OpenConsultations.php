<?php

namespace App\Filament\Widgets;

use App\Enums\ConsultationGap;
use App\Filament\Concerns\RefreshesWithToday;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Models\Consultation;
use App\Models\User;
use App\Services\Clinical\ConsultationGaps;
use App\Services\Dashboard\DoctorDay;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;

/**
 * Las atenciones que quien atiende dejó abiertas, al costado de su próximo paciente. Las de otro día dicen
 * "sin cobrar": mientras sigan abiertas no se cobra lo atendido ni avanza el plan. Debajo, las que terminó con
 * algo de la historia en blanco y todavía puede reabrir (las primeras 24 horas): después ya no se completan.
 * Solo aparece si hay alguna al abrir "Hoy"; si se resuelven todas mientras tanto, lo dice.
 */
class OpenConsultations extends Widget
{
    use RefreshesWithToday;

    /** Las que se ven en Hoy; el resto queda a un clic en Atenciones. */
    private const SHOWN = 3;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.open-consultations';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        // Las suyas, aunque hoy no tenga citas: lo que quedó abierto sigue sin cobrarse.
        return $user?->doctorId() !== null && $user->canSeeClinical()
            && ((new DoctorDay($user->doctorId()))->openConsultations()->isNotEmpty() || self::toComplete($user->doctorId()) !== []);
    }

    /**
     * Las suyas terminadas a las que les falta algo que se completa reabriéndolas, mientras todavía se pueda.
     *
     * @return array<int, array{doctor_id: int, gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}>
     */
    private static function toComplete(int $doctorId): array
    {
        return array_filter(
            app(ConsultationGaps::class)->recent($doctorId, reopenable: true),
            fn (array $entry) => collect($entry['gaps'])->contains(fn (ConsultationGap $gap) => $gap->needsReopening()),
        );
    }

    /**
     * "Le falta el diagnóstico · puedes reabrirla hasta hoy a las 17:40".
     *
     * @param  array{gaps: list<ConsultationGap>, reopens_until: CarbonImmutable|null}  $entry
     */
    private static function whatIsMissing(array $entry): string
    {
        $until = $entry['reopens_until'];

        return ConsultationGap::sentence(array_values(array_filter($entry['gaps'], fn (ConsultationGap $gap) => $gap->needsReopening())))
            .($until ? ' · puedes reabrirla hasta '.($until->isToday() ? 'hoy' : 'mañana').' a las '.$until->format('H:i') : '');
    }

    /** @return array{count: int, url: string, consultations: list<array{name: string, detail: string, late: bool, url: string}>, incomplete: list<array{name: mixed, detail: string, url: string}>} */
    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $open = (new DoctorDay($user->doctorId()))->openConsultations();
        $toComplete = self::toComplete($user->doctorId());

        return [
            'incomplete' => Consultation::query()
                ->whereKey(array_keys($toComplete))
                ->with('patient')
                ->latest('attended_at')
                ->get()
                ->map(fn (Consultation $consultation) => [
                    'name' => data_get($consultation, 'patient.full_name'),
                    'detail' => self::whatIsMissing($toComplete[$consultation->getKey()]),
                    'url' => ConsultationResource::urlFor($consultation),
                ])
                ->values()
                ->all(),
            'count' => $open->count(),
            'url' => ConsultationResource::getUrl('index', ['tab' => 'open']),
            'consultations' => $open->take(self::SHOWN)->map(function (Consultation $consultation) {
                $since = $consultation->attended_at ?? $consultation->created_at;
                $late = ! $since->isToday();

                return [
                    'name' => $consultation->patient->full_name,
                    'detail' => collect([
                        $consultation->appointment?->treatment?->name,
                        'abierta '.($late ? $since->diffForHumans() : 'hoy a las '.$since->format('H:i')),
                        $late ? 'sin cobrar' : null,
                    ])->filter()->implode(' · '),
                    'late' => $late,
                    'url' => ConsultationResource::urlFor($consultation),
                ];
            })->values()->all(),
        ];
    }
}
