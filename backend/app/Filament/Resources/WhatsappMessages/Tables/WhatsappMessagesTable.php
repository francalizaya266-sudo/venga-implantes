<?php

namespace App\Filament\Resources\WhatsappMessages\Tables;

use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Filament\Actions\SendWhatsAppAction;
use App\Filament\Resources\Appointments\Tables\AppointmentsTable;
use App\Filament\Support\WhatsAppQueue;
use App\Models\Appointment;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\ActionGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class WhatsappMessagesTable
{
    /** Pestañas de lo que falta enviar: van por la cita más próxima, no por el último preparado. */
    private const TO_SEND = ['due', 'scheduled', 'promotions'];

    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            // Un aviso por mensaje: los recordatorios de una familia que salen juntos se ven como uno, con sus citas.
            ->modifyQueryUsing(fn (Builder $query) => self::onePerMessage($query))
            // La búsqueda del paciente separa las palabras ella misma: así "987 654 321" encuentra el celular.
            ->splitSearchTerms(false)
            ->columns([
                // Cuándo se preparó va debajo del nombre del aviso: así el botón de enviar entra sin correr la tabla.
                TextColumn::make('template_key')
                    ->label('Aviso')
                    ->badge()
                    ->color('gray')
                    // "Recordatorio de la familia" cuando lleva las citas de varios.
                    ->formatStateUsing(fn (WhatsappMessage $record) => app(WhatsAppOutbox::class)->label($record))
                    // Abierto en WhatsApp sin que nadie dijera si se envió: se pregunta aquí, para no mandarlo dos veces.
                    ->description(function (WhatsappMessage $record): string {
                        if (! WhatsAppOutbox::isOpenedUnconfirmed($record)) {
                            return 'Preparado '.$record->created_at->diffForHumans();
                        }

                        /** @var CarbonInterface $openedAt */
                        $openedAt = $record->opened_at;

                        // La pregunta primero: si la línea no entra, lo que se corta es el "hace cuánto".
                        return '¿Se envió? Se abrió en WhatsApp '.$openedAt->diffForHumans();
                    })
                    ->extraCellAttributes(['class' => 'wraps-description wa-kind']),
                // El mensaje a la vista, para saber qué se manda sin abrirlo.
                TextColumn::make('preview')
                    ->label('Mensaje')
                    ->state(fn (WhatsappMessage $record) => Str::limit(Str::squish(str_replace('{enlace}', '(su enlace)', app(WhatsAppOutbox::class)->draft($record))), 140))
                    ->color('gray')
                    ->size('sm')
                    ->wrap()
                    // Dos líneas, como el resto de la fila: entero se lee al abrir "Enviar por WhatsApp".
                    ->lineClamp(2)
                    // Sin un ancho mínimo, la tabla la aprieta hasta dejar una palabra por línea.
                    ->extraAttributes(['style' => 'min-width: 10rem'])
                    ->extraCellAttributes(['class' => 'wa-preview']),
                self::recipientColumn(),
                self::appointmentColumn(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    // En "Por enviar" y "Promociones" todos dicen lo mismo, y la columna sacaba el botón de la pantalla.
                    ->hidden(fn ($livewire) => in_array($livewire->activeTab ?? 'due', ['due', 'promotions'], true))
                    ->description(fn (WhatsappMessage $record) => match (true) {
                        $record->status === MessageStatus::Sent => trim(self::sender($record).' · '.$record->sent_at?->format('d/m H:i')),
                        $record->status === MessageStatus::Pending && $record->due_at?->isFuture() => 'Sale el '.$record->due_at->translatedFormat('d/m \a \l\a\s H:i'),
                        $record->status === MessageStatus::Failed => $record->error,
                        default => null,
                    }),
            ])
            // Por enviar: primero lo de la cita más próxima (lo que no es de una cita, por cuándo se preparó).
            // En Enviados y Todos, el último arriba.
            ->defaultSort(fn (Builder $query, $livewire) => in_array($livewire->activeTab ?? null, self::TO_SEND, true)
                ? WhatsAppQueue::soonestFirst($query)
                : $query->orderByDesc('created_at')->orderByDesc('id'))
            ->filters([
                SelectFilter::make('template_key')
                    ->label('Aviso')
                    ->options(MessageTemplateKey::class),
            ])
            ->recordActions([
                // El paso de la fila, con la forma y el color que tiene en las demás listas (celeste suave): el único
                // botón relleno de la pantalla es "Enviar en fila", arriba.
                SendWhatsAppAction::make()
                    ->label(fn (WhatsappMessage $record) => $record->status === MessageStatus::Sent ? 'Reenviar' : 'Enviar por WhatsApp')
                    ->extraAttributes(['class' => 'appt-main-step'], merge: true)
                    ->visible(fn (WhatsappMessage $record) => $record->status !== MessageStatus::Cancelled)
                    ->authorize('update'),
                SendWhatsAppAction::confirmSent()
                    ->authorize('update'),
                // Lo que se usa poco va en el menú de la fila: con los cuatro botones a la vista, la lista no entraba
                // en una laptop.
                ActionGroup::make([
                    SendWhatsAppAction::notSent()
                        ->authorize('update'),
                    SendWhatsAppAction::discard()
                        ->authorize('update'),
                ]),
            ])
            ->poll('30s')
            ->emptyStateHeading(fn ($livewire) => match ($livewire->activeTab ?? null) {
                'sent' => 'Todavía no se envió ningún aviso',
                'scheduled' => 'No hay avisos programados',
                'all' => 'Todavía no hay avisos',
                default => 'No hay avisos por enviar',
            })
            ->emptyStateDescription('Cuando se reserve, mueva o cancele una cita, el aviso aparecerá aquí.')
            ->emptyStateIcon('heroicon-o-chat-bubble-left-right');
    }

    /** Para quién es, con su celular debajo. Se busca por el paciente o por el celular. */
    private static function recipientColumn(): TextColumn
    {
        return TextColumn::make('phone')
            ->label('Para')
            // La familia, por sus nombres: comparten el celular, que va debajo.
            ->formatStateUsing(fn (WhatsappMessage $record) => app(WhatsAppOutbox::class)->recipient($record, firstNames: true))
            ->description(fn (WhatsappMessage $record) => $record->patient ? Phone::display($record->phone) : null)
            // Con dos doctores y nombres largos, el botón de enviar quedaba cortado en una laptop: el nombre
            // del paciente y el del doctor bajan de línea; el teléfono y la fecha no se parten.
            ->extraCellAttributes(['class' => 'wraps-name'])
            // Por el celular solo con 4 números o más: sin números, "%%" traía todos los avisos.
            ->searchable(query: fn (Builder $query, string $search) => $query->where(fn (Builder $w) => $w
                ->whereHas('patient', fn (Builder $p) => $p->search($search))
                ->when(strlen($digits = (string) preg_replace('/\D/', '', $search)) >= 4, fn (Builder $phone) => $phone->orWhere('phone', 'like', '%'.$digits.'%'))));
    }

    /** La cita de la que habla, con su doctor; el de una familia, con cuántas citas lleva y a qué horas. */
    private static function appointmentColumn(): TextColumn
    {
        return TextColumn::make('appointment.starts_at')
            ->label('Cita')
            ->dateTime('D d/m H:i')
            ->description(fn (WhatsappMessage $record) => self::appointmentsOf($record)
                ?? (AppointmentsTable::showsDoctor(auth()->user()) ? $record->appointment?->doctor->name : null))
            ->extraCellAttributes(['class' => 'wraps-description'])
            ->placeholder('—');
    }

    /**
     * Bajo la primera cita del recordatorio de una familia, cuántas lleva y a qué horas: "3 citas: 09:30, 11:00 y
     * 16:00". Null si es de una sola cita.
     */
    private static function appointmentsOf(WhatsappMessage $record): ?string
    {
        $together = app(WhatsAppOutbox::class)->sentTogether($record);

        if ($together->count() < 2) {
            return null;
        }

        return $together->count().' citas: '.$together->map(function (WhatsappMessage $member): string {
            /** @var Appointment $appointment */
            $appointment = $member->appointment;

            return CarbonImmutable::parse($appointment->starts_at)->format('H:i');
        })->join(', ', ' y ');
    }

    /**
     * Los recordatorios de una familia que salen juntos se ven como uno, con los datos de todas sus citas a mano.
     *
     * @param  Builder<WhatsappMessage>  $query
     * @return Builder<WhatsappMessage>
     */
    private static function onePerMessage(Builder $query): Builder
    {
        return $query->onePerMessage()->with(['family.appointment.patient', 'family.appointment.doctor', 'family.appointment.treatment']);
    }

    /** Quién lo envió: una persona, el envío automático o, si el paciente los pidió solo ahí, su celular. */
    private static function sender(WhatsappMessage $record): string
    {
        if ($record->wasShownOnPhone()) {
            return 'En su celular';
        }

        return $record->sentBy?->name ?? 'Automático';
    }
}
