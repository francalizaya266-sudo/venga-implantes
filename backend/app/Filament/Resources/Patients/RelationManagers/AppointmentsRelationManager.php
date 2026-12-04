<?php

namespace App\Filament\Resources\Patients\RelationManagers;

use App\Enums\AppointmentStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlanItem;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Las citas del paciente en su historia, de todos los doctores: arriba las que vienen, de la más cercana a la más
 * lejana; debajo las pasadas, de la más reciente a la más antigua. Cada una dice qué se le hace (y en qué pieza, si
 * es de su plan) y lleva a la atención que se escribió ese día. La cita se abre solo en la agenda de quien la tiene.
 */
class AppointmentsRelationManager extends RelationManager
{
    protected static string $relationship = 'appointments';

    protected static ?string $title = 'Citas';

    protected static ?string $modelLabel = 'cita';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()->can('viewClinical', $ownerRecord);
    }

    /** "2 próximas": lo que viene, como "1 vigente" en sus planes. Sin citas por venir, sin número. */
    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        $upcoming = Appointment::query()->whereBelongsTo($ownerRecord, 'patient')->upcoming()->count();

        return $upcoming ? $upcoming.' próxima'.($upcoming > 1 ? 's' : '') : null;
    }

    public function table(Table $table): Table
    {
        /** @var Patient $patient */
        $patient = $this->getOwnerRecord();
        $now = now()->toDateTimeString();

        return $table
            ->stackedOnMobile()
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['treatment', 'doctor', 'planItem', 'consultation']))
            // Lo que viene primero, de lo más cercano a lo más lejano; debajo, lo pasado, de lo más reciente a lo más antiguo.
            ->defaultSort(fn (Builder $query) => $query
                ->orderByRaw('case when starts_at >= ? then 0 else 1 end', [$now])
                ->orderByRaw('case when starts_at >= ? then starts_at end', [$now])
                ->orderByDesc('starts_at')
                ->orderByDesc('id'))
            ->columns([
                TextColumn::make('starts_at')
                    ->label('Fecha y hora')
                    ->formatStateUsing(fn (Appointment $record) => self::when($record))
                    ->description(fn (Appointment $record) => self::fromToday($record)),
                TextColumn::make('what')
                    ->label('Qué se le hace')
                    ->state(fn (Appointment $record) => self::what($record))
                    ->wrap(),
                TextColumn::make('doctor.name')
                    ->label('Doctor')
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge(),
                TextColumn::make('history')
                    ->label('Historia')
                    ->state(fn (Appointment $record) => self::history($record)['label'])
                    ->url(fn (Appointment $record) => self::history($record)['url'])
                    ->color(fn (Appointment $record) => self::history($record)['url'] ? 'primary' : 'gray')
                    ->placeholder(new HtmlString('<span class="fi-sr-only">Sin atención</span>')),
            ])
            ->recordUrl(fn (Appointment $record) => auth()->user()->can('view', $record) ? AppointmentResource::getUrl('view', ['record' => $record]) : null)
            ->headerActions([
                Action::make('book')
                    ->label('Nueva cita')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->color('gray')
                    ->url(fn () => AppointmentResource::newUrl(['patient' => $patient->getKey()]))
                    ->visible(fn () => auth()->user()->can('create', Appointment::class)),
            ])
            ->emptyStateHeading('Todavía no tiene citas')
            ->emptyStateDescription('Usa "Nueva cita" para agendarle una.');
    }

    /** "sáb. 05/12 11:00"; con el año cuando no es de este, como en la agenda. */
    private static function when(Appointment $appointment): string
    {
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;

        return $startsAt->translatedFormat($startsAt->isCurrentYear() ? 'D d/m H:i' : 'D d/m/Y H:i');
    }

    /** "Hoy", "Mañana" o "En 8 días": cuánto falta, de un vistazo. Lo de días pasados no lleva nada. */
    private static function fromToday(Appointment $appointment): ?string
    {
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;
        $days = (int) today()->diffInDays($startsAt->copy()->startOfDay(), false);

        return match (true) {
            $days < 0 => null,
            $days === 0 => 'Hoy',
            $days === 1 => 'Mañana',
            default => 'En '.$days.' días',
        };
    }

    /** Si es de su plan, qué trabajo y en qué pieza ("Corona · pieza 36 (O)"), como en la ficha; si no, el tratamiento. */
    private static function what(Appointment $appointment): string
    {
        /** @var TreatmentPlanItem|null $item */
        $item = $appointment->planItem;
        /** @var Treatment $treatment */
        $treatment = $appointment->treatment;

        return $item?->label() ?? $treatment->name;
    }

    /**
     * "Ver atención", que la abre, si se escribió su atención; si se atendió y no se escribió, se dice.
     *
     * @return array{label: string|null, url: string|null}
     */
    private static function history(Appointment $appointment): array
    {
        /** @var Consultation|null $consultation */
        $consultation = $appointment->consultation;
        /** @var AppointmentStatus $status */
        $status = $appointment->status;

        return match (true) {
            $consultation !== null => ['label' => 'Ver atención', 'url' => ConsultationResource::urlFor($consultation)],
            $status === AppointmentStatus::Completed => ['label' => 'Sin atención escrita', 'url' => null],
            default => ['label' => null, 'url' => null],
        };
    }
}
