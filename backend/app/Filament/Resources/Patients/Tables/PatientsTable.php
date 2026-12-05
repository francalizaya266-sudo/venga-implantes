<?php

namespace App\Filament\Resources\Patients\Tables;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Enums\MessageTemplateKey;
use App\Enums\PatientRelationship;
use App\Enums\Sex;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Charge;
use App\Models\Patient;
use App\Support\Initials;
use App\Support\Money;
use App\Support\Phone;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Todos los pacientes como una hoja de cálculo: por apellido, con su celular, edad, distrito, próxima cita, última
 * visita y saldo, y el resto de sus datos en "Columnas" (correo, dirección, ocupación, cómo nos conoció, contacto de
 * emergencia, apoderado...), para mostrar u ocultar como en Excel. En "Les toca control" y "Faltaron o cancelaron",
 * en vez de la próxima cita (no tienen) va qué le toca o qué pasó, y si ya se le escribió.
 */
class PatientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->striped()
            // Más filas a la vista, con líneas entre columnas y el nombre fijo al correr la tabla a los costados.
            ->extraAttributes(['class' => 'patients-sheet'])
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            // En el celular, solo su ícono: el buscador necesita el ancho.
            ->columnManagerTriggerAction(fn (Action $action) => $action->button()->label('Columnas')->labeledFrom('sm'))
            ->columnManagerColumns(2)
            ->reorderableColumns()
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withMin(
                    ['appointments as next_appointment_at' => fn (Builder $a) => $a->where('starts_at', '>=', now())->whereIn('status', AppointmentStatus::changeable())],
                    'starts_at',
                )
                ->when(self::seesBalances(), fn (Builder $q) => $q->withBalance()))
            ->columns(self::columns())
            ->defaultSort('last_name')
            // En el celular "Ordenar por" lo dice, en vez de un guion.
            ->defaultSortOptionLabel('Apellido (A a Z)')
            ->searchPlaceholder('Buscar paciente, DNI o celular')
            // La búsqueda del paciente separa las palabras ella misma; si la tabla las separa antes, "987 654 321"
            // (como se ve en la columna) llega en pedazos de 3 números y no encuentra el celular.
            ->splitSearchTerms(false)
            ->filters([
                Filter::make('new')
                    ->label('Aún no vienen')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereNull('first_visit_at')),
                SelectFilter::make('district')
                    ->label('Distrito')
                    ->options(fn () => Patient::query()->whereNotNull('district')->where('district', '!=', '')->distinct()->orderBy('district')->pluck('district', 'district')->all())
                    ->searchable(),
                SelectFilter::make('origin')
                    ->label('Cómo nos conoció')
                    ->options(AppointmentOrigin::class),
                SelectFilter::make('sex')
                    ->label('Sexo')
                    ->options(Sex::class),
                TrashedFilter::make()
                    ->label('Pacientes borrados')
                    ->placeholder('No mostrar')
                    ->trueLabel('Mostrar también')
                    ->falseLabel('Solo los borrados')
                    ->visible(fn () => auth()->user()->isAdmin()),
            ])
            // En el celular, "Filtros" y "Columnas" van solo con su ícono: el buscador queda con espacio para leerse.
            ->filtersTriggerAction(fn (Action $action) => $action->button()->label('Filtros')->labeledFrom('sm'))
            ->recordActions(PatientRowActions::all())
            ->recordActionsColumnLabel('Acciones')
            ->emptyStateHeading(fn ($livewire) => self::emptyState($livewire)[0])
            ->emptyStateDescription(fn ($livewire) => self::emptyState($livewire)[1])
            ->emptyStateActions([
                Action::make('createFromSearch')
                    ->label('Nuevo paciente')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(PatientResource::getUrl('create'))
                    ->visible(fn ($livewire) => self::isSearching($livewire) && PatientResource::canCreate()),
            ]);
    }

    /**
     * En "Les toca control" y "Faltaron o cancelaron", en vez de la próxima cita (no tienen) va qué le toca o qué
     * pasó, y si ya se le escribió. Ahí la edad y la última visita ceden su lugar: con ellas esa columna quedaba
     * de una palabra por línea en una laptop, y cuándo vino ya lo dice "Le toca".
     *
     * @return list<TextColumn>
     */
    private static function columns(): array
    {
        return [
            TextColumn::make('last_name')
                ->label('Paciente')
                ->formatStateUsing(fn (Patient $record) => $record->full_name)
                // La inicial en un círculo, para encontrar a cada uno de un vistazo.
                ->prefix(fn (Patient $record) => Initials::avatar($record->full_name))
                ->searchable(query: fn (Builder $query, string $search) => $query->search($search))
                ->sortable(['last_name', 'first_name']),
            // En su propia columna, como en Excel: cada paciente en una sola línea. El DNI va solo con su número (es
            // el de casi todos); el carné de extranjería (CE) o el pasaporte dicen qué son.
            TextColumn::make('document_number')
                ->label('Documento')
                ->formatStateUsing(function (Patient $record): string {
                    /** @var DocumentType|null $type */
                    $type = $record->document_type;

                    return trim(match ($type) {
                        DocumentType::Dni, null => '',
                        DocumentType::ForeignerCard => 'CE',
                        default => $type->getLabel(),
                    }.' '.$record->document_number);
                })
                ->placeholder('—')
                ->toggleable(),
            TextColumn::make('account.phone')
                ->label('Celular')
                ->formatStateUsing(fn (string $state) => Phone::display($state))
                ->description(fn (Patient $record) => self::phoneOwner($record))
                ->placeholder('Sin celular'),
            TextColumn::make('birth_date')
                ->label('Edad')
                ->formatStateUsing(fn (Patient $record) => $record->age !== null ? $record->age.' años' : null)
                ->tooltip(fn (?CarbonInterface $state): ?string => $state?->format('d/m/Y'))
                ->placeholder('—')
                ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('birth_date', $direction === 'asc' ? 'desc' : 'asc'))
                ->hidden(fn ($livewire) => PatientRowActions::followUpTemplate($livewire) !== null),
            TextColumn::make('sex')
                ->label('Sexo')
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('district')
                ->label('Distrito')
                ->placeholder('—')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('next_appointment_at')
                ->label('Próxima cita')
                ->dateTime('D d/m H:i')
                ->placeholder('—')
                ->sortable()
                ->hidden(fn ($livewire) => PatientRowActions::followUpTemplate($livewire) !== null),
            TextColumn::make('follow_up')
                ->label(fn ($livewire) => PatientRowActions::followUpTemplate($livewire) === MessageTemplateKey::MissedVisit ? 'Qué pasó' : 'Le toca')
                ->state(fn (Patient $record, $livewire) => ($template = PatientRowActions::followUpTemplate($livewire)) ? PatientRowActions::followUpDetail($record, $template) : null)
                ->description(fn (Patient $record, $livewire) => ($template = PatientRowActions::followUpTemplate($livewire)) ? PatientRowActions::contactedLabel($record, $template) : null)
                ->wrap()
                ->visible(fn ($livewire) => PatientRowActions::followUpTemplate($livewire) !== null),
            TextColumn::make('last_visit_at')
                ->label('Última visita')
                ->date('d/m/Y')
                ->placeholder('Aún no viene')
                ->sortable()
                ->hidden(fn ($livewire) => PatientRowActions::followUpTemplate($livewire) !== null),
            TextColumn::make('first_visit_at')
                ->label('Paciente desde')
                ->date('d/m/Y')
                ->placeholder('Aún no viene')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('origin')
                ->label('Cómo nos conoció')
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('email')
                ->label('Correo')
                ->placeholder('—')
                ->copyable()
                ->copyMessage('Correo copiado')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('address')
                ->label('Dirección')
                ->placeholder('—')
                ->limit(40)
                ->tooltip(fn (Patient $record) => mb_strlen((string) $record->address) > 40 ? $record->address : null)
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('occupation')
                ->label('Ocupación')
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('emergency_contact_name')
                ->label('Contacto de emergencia')
                ->description(fn (Patient $record) => collect([$record->emergency_contact_relationship, $record->emergency_contact_phone ? Phone::display($record->emergency_contact_phone) : null])->filter()->implode(' · ') ?: null)
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('guardian_name')
                ->label('Apoderado')
                ->description(fn (Patient $record) => $record->guardian_document)
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')
                ->label('Registrado')
                ->date('d/m/Y')
                ->sortable()
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('balance_due')
                ->label('Saldo')
                ->formatStateUsing(fn ($state) => (float) $state == 0 ? '—' : Money::balance($state))
                ->color(fn ($state) => (float) $state > 0 ? 'danger' : null)
                ->weight(fn ($state) => (float) $state > 0 ? 'bold' : null)
                ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('balance_due', $direction))
                // Tocar "Debe S/ …" abre Cobrar, como en la ficha.
                ->action(PatientRowActions::collect('collectBalance'))
                ->disabledClick(fn (Patient $record) => ! PatientRowActions::canCollect($record))
                ->tooltip(fn (Patient $record) => PatientRowActions::canCollect($record) ? 'Cobrar' : null)
                ->alignEnd()
                ->visible(fn () => self::seesBalances()),
        ];
    }

    /** De quién es el celular, solo cuando no es suyo (el de su mamá, su esposo): casi todos son el titular. */
    private static function phoneOwner(Patient $patient): ?string
    {
        /** @var PatientRelationship|null $relationship */
        $relationship = $patient->relationship;

        return $relationship === PatientRelationship::Self ? null : $relationship?->getLabel();
    }

    /**
     * Sin resultados no siempre es "no hay pacientes": puede ser que la búsqueda no encontró a nadie o que nadie
     * está en esa pestaña.
     *
     * @return array{0: string, 1: string}
     */
    private static function emptyState(mixed $livewire): array
    {
        return match (true) {
            self::isSearching($livewire) => ['No encontramos a nadie con eso', 'Revisa cómo se escribió o prueba con el DNI o el celular. Si es nuevo, regístralo.'],
            PatientRowActions::followUpTemplate($livewire) === MessageTemplateKey::CheckupRecall => ['A nadie le toca control', 'Aquí aparece quien cumple el tiempo de su control y no tiene cita.'],
            PatientRowActions::followUpTemplate($livewire) === MessageTemplateKey::MissedVisit => ['Nadie por recuperar', 'Aquí aparece quien faltó o canceló en los últimos '.Patient::MISSED_VISIT_DAYS.' días y no volvió a agendar.'],
            default => ['Aún no hay pacientes', 'Se crean solos al reservar en la web, o desde "Nuevo paciente".'],
        };
    }

    /** Hay algo escrito en el buscador o un filtro puesto. */
    private static function isSearching(mixed $livewire): bool
    {
        if (! $livewire instanceof HasTable) {
            return false;
        }

        return filled(data_get($livewire, 'tableSearch')) || collect(data_get($livewire, 'tableFilters') ?? [])->flatten()->filter()->isNotEmpty();
    }

    private static function seesBalances(): bool
    {
        return auth()->user()->can('viewAny', Charge::class);
    }
}
