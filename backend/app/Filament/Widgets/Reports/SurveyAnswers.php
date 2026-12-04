<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Widgets\Concerns\ReadsReportFilters;
use App\Models\SatisfactionSurvey;
use App\Models\User;
use App\Services\Patients\SatisfactionSurveys;
use App\Services\Reports\ReportAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cada respuesta del período, con su comentario. Las notas de 6 o menos que nadie llamó van primero, aunque sean de
 * otro período: quien administra anota «Ya llamé» con lo que se habló y la fila baja a su lugar.
 */
class SurveyAnswers extends TableWidget
{
    use ReadsReportFilters;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $period = $this->reportPeriod();
        $doctorId = $this->reportDoctorId();

        return $table
            ->heading('Respuestas')
            ->query(SatisfactionSurvey::query()
                ->with(['patient', 'doctor', 'calledBy'])
                ->when($doctorId, fn (Builder $surveys) => $surveys->where('doctor_id', $doctorId))
                ->where(fn (Builder $surveys) => $surveys
                    ->where(fn (Builder $answered) => $answered->answered()->whereBetween('visited_on', [$period->from->toDateString(), $period->to->toDateString()]))
                    ->orWhere(fn (Builder $toCall) => $toCall->toCall()))
                ->orderByRaw('case when score <= ? and called_at is null then 0 else 1 end', [SatisfactionSurvey::LOW_UP_TO])
                ->latest('answered_at'))
            ->columns([
                TextColumn::make('visited_on')
                    ->label('Atención')
                    ->date('d/m/Y')
                    ->description(fn (SatisfactionSurvey $record) => ReportAccess::severalDoctors() ? $record->doctor?->name : null),
                TextColumn::make('patient_id')
                    ->label('Paciente')
                    ->formatStateUsing(fn (SatisfactionSurvey $record) => $record->patient->full_name),
                TextColumn::make('score')
                    ->label('Nota')
                    ->badge()
                    ->formatStateUsing(fn (int $state) => $state.' de 10')
                    ->color(fn (int $state) => match (true) {
                        $state <= SatisfactionSurvey::LOW_UP_TO => 'danger',
                        $state < SatisfactionSurvey::RECOMMENDS_FROM => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('comment')
                    ->label('Comentario')
                    ->placeholder('Sin comentario')
                    ->wrap(),
                TextColumn::make('call')
                    ->label('Llamada')
                    ->state(fn (SatisfactionSurvey $record) => self::callState($record))
                    ->description(fn (SatisfactionSurvey $record) => $record->call_note)
                    ->color(fn (SatisfactionSurvey $record) => $record->called_at === null ? 'danger' : null)
                    ->wrap(),
            ])
            ->recordActions([$this->calledAction()])
            ->emptyStateHeading('Sin respuestas en este período')
            ->emptyStateDescription('Cada respuesta aparece aquí apenas el paciente toca su nota.')
            ->paginated([10, 25, 50]);
    }

    /** «Por llamar», «Llamó Ana el 04/12» o nada si la nota no fue baja. */
    private static function callState(SatisfactionSurvey $record): ?string
    {
        if (! $record->isLow()) {
            return null;
        }

        return $record->called_at === null
            ? 'Por llamar'
            : 'Llamó '.($record->calledBy->name ?? 'alguien').' el '.$record->called_at->format('d/m');
    }

    private function calledAction(): Action
    {
        return Action::make('called')
            ->label('Ya llamé')
            ->icon(Heroicon::OutlinedPhone)
            ->button()
            ->size('sm')
            ->visible(fn (SatisfactionSurvey $record) => $record->isLow() && $record->called_at === null && (bool) auth()->user()?->isAdmin())
            ->modalHeading(fn (SatisfactionSurvey $record) => 'Llamada a '.$record->patient->full_name)
            ->modalDescription(fn (SatisfactionSurvey $record) => 'Puso '.$record->score.' de 10'.(filled($record->comment) ? ': «'.$record->comment.'»' : '.'))
            ->modalSubmitActionLabel('Guardar')
            ->schema([
                Textarea::make('note')
                    ->label('Qué se habló')
                    ->placeholder('Ej.: le dolía al masticar; le dimos cita para el jueves.')
                    ->rows(3)
                    ->maxLength(300),
            ])
            ->action(function (SatisfactionSurvey $record, array $data) {
                /** @var User $user */
                $user = auth()->user();
                app(SatisfactionSurveys::class)->markCalled($record, $user, $data['note'] ?? null);
            })
            ->successNotificationTitle('Llamada anotada');
    }
}
