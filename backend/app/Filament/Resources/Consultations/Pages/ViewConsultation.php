<?php

namespace App\Filament\Resources\Consultations\Pages;

use App\Exceptions\ClinicalException;
use App\Filament\Actions\PatientDocumentAction;
use App\Filament\Actions\RegisterPaymentAction;
use App\Filament\Actions\SendToLabAction;
use App\Filament\Actions\SendWhatsAppAction;
use App\Filament\Actions\SignPlanAction;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Support\VisitCloseOut;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\TreatmentPlan;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\ImplantCard;
use App\Services\Clinical\ImplantSurgery;
use App\Services\Clinical\PrescriptionService;
use App\Services\Clinical\TreatmentPlanService;
use App\Support\Money;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;

class ViewConsultation extends ViewRecord
{
    protected static string $resource = ConsultationResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Atención de '.$this->getConsultation()->patient->full_name;
    }

    public function getBreadcrumb(): string
    {
        return $this->getConsultation()->attended_at->format('d/m/Y');
    }

    /**
     * El día en que se terminó, cobrar y agendar la próxima cita están en las franjas de arriba ("Cobrar ahora",
     * "Agendar"), junto a su explicación: no se repiten entre los botones. Después, sin franjas, quedan aquí.
     */
    protected function getHeaderActions(): array
    {
        /** @var CarbonInterface|null $closedAt */
        $closedAt = $this->getConsultation()->closed_at;
        $showsCloseOut = $closedAt?->isToday() ?? false;

        return array_values(array_filter([
            Action::make('continue')
                ->label('Continuar')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->visible(fn () => auth()->user()->can('update', $this->getConsultation()))
                ->url(fn () => ConsultationResource::getUrl('edit', ['record' => $this->getConsultation()])),
            Action::make('reopen')
                ->label('Reabrir para corregir')
                ->icon(Heroicon::OutlinedLockOpen)
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('¿Reabrir la atención para corregirla?')
                ->modalDescription('Podrás corregir la atención. Cada cambio queda registrado con fecha y usuario.')
                ->modalSubmitActionLabel('Reabrir')
                ->authorize('reopen')
                ->action(function () {
                    try {
                        app(ConsultationService::class)->reopen($this->getConsultation(), auth()->user());
                    } catch (ClinicalException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }

                    $this->redirect(ConsultationResource::getUrl('edit', ['record' => $this->getConsultation()]));
                }),
            $showsCloseOut ? null : $this->collectAction(),
            Action::make('printPrescription')
                ->label('Imprimir receta')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->visible(fn () => $this->getConsultation()->prescription !== null)
                ->url(fn () => ConsultationResource::prescriptionPrintUrl($this->getConsultation()->prescription))
                ->openUrlInNewTab(),
            SendWhatsAppAction::compose('sendPrescription', fn () => app(PrescriptionService::class)->whatsappDraft($this->getConsultation()->prescription))
                ->label('Enviar receta por WhatsApp')
                ->visible(fn () => $this->getConsultation()->prescription !== null && $this->getConsultation()->patient->account_id !== null),
            ...$this->implantSurgeryActions(),
            $showsCloseOut ? null : Action::make('book')
                ->label('Programar cita')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->visible(fn () => auth()->user()->can('create', Appointment::class))
                ->url(fn () => AppointmentResource::nextVisitUrl($this->getConsultation()->patient, $this->getConsultation()->doctor_id)),
            // Constancia, orden de imágenes, derivación o descanso: también se piden al salir.
            PatientDocumentAction::make(fn () => $this->getConsultation()),
            SendToLabAction::make(fn () => $this->getConsultation()->patient, fn () => $this->getConsultation()->doctor_id),
            Action::make('clinicalRecord')
                ->label('Historia clínica')
                ->icon(Heroicon::OutlinedFolderOpen)
                ->color('gray')
                ->url(fn () => PatientResource::getUrl('clinical', ['record' => $this->getConsultation()->patient])),
        ]));
    }

    /**
     * En la cirugía del implante: su informe en una hoja y el carné con sus datos (marca, medida, lote y serie).
     *
     * @return list<Action>
     */
    private function implantSurgeryActions(): array
    {
        return [
            Action::make('surgeryReport')
                ->label('Informe de la cirugía')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->visible(fn () => $this->isImplantSurgery())
                ->url(fn () => ImplantSurgery::reportUrl($this->getConsultation()))
                ->openUrlInNewTab(),
            Action::make('implantCard')
                ->label('Carné de implantes')
                ->icon(Heroicon::OutlinedIdentification)
                ->color('gray')
                ->visible(fn () => $this->isImplantSurgery())
                ->url(fn () => ImplantCard::printUrl($this->getConsultation()->patient_id))
                ->openUrlInNewTab(),
        ];
    }

    /** Cobrar: "Cobrar ahora" en la franja del cobro o, en una atención de otro día, arriba. Una atención sin cita también se cobra desde aquí. */
    public function collectAction(): Action
    {
        return RegisterPaymentAction::make(fn () => $this->getConsultation()->patient)
            ->name('collect')
            ->label('Cobrar')
            ->hidden(fn () => $this->getConsultation()->closed_at === null);
    }

    /** Le pasa el cobro a recepción: el doctor, que no maneja la caja, o la administradora que prefiere no cobrar ella. */
    public function notifyReceptionAction(): Action
    {
        return Action::make('notifyReception')
            ->label('Pasar a recepción')
            ->visible(fn () => $this->getConsultation()->closed_at !== null)
            ->action(function () {
                VisitCloseOut::handToReception($this->getConsultation(), auth()->user());

                Notification::make()->success()->title('Listo: recepción ya sabe que tiene que cobrarle')->send();
            });
    }

    /**
     * El paciente acepta y firma el presupuesto (o lo agregado a su plan) ahí mismo, desde la tarjeta de cierre.
     * Si tenía opciones, firma la que eligió («Elige y firma»).
     */
    public function acceptPlanAction(): Action
    {
        return SignPlanAction::make()
            ->name('acceptPlan')
            ->record(fn (array $arguments) => $this->chosenOption($arguments['plan'] ?? null) ?? VisitCloseOut::planToAccept($this->getConsultation()))
            ->hidden(fn () => VisitCloseOut::planToAccept($this->getConsultation()) === null);
    }

    /** Entre las opciones del presupuesto, primero cuál eligió el paciente; después se firma esa. */
    public function chooseOptionAction(): Action
    {
        return Action::make('chooseOption')
            ->modalHeading('¿Qué opción eligió el paciente?')
            ->modalDescription('Luego revisas con el paciente lo que incluye y cómo lo pagará, y la firma. Las otras opciones quedan guardadas.')
            ->modalSubmitActionLabel('Seguir a la firma')
            ->hidden(fn () => $this->pendingOptions()->isEmpty())
            ->schema(fn () => [
                Radio::make('plan')
                    ->label('Opción')
                    ->hiddenLabel()
                    ->options($this->pendingOptions()->mapWithKeys(fn (TreatmentPlan $option) => [
                        $option->getKey() => $option->optionName().' · '.Money::format($option->total()).($option->duration ? ' · '.$option->duration : ''),
                    ])->all())
                    ->required()
                    ->validationMessages(['required' => 'Elige la opción que el paciente va a firmar.']),
            ])
            ->action(fn (array $data) => $this->replaceMountedAction('acceptPlan', ['plan' => (int) $data['plan']]));
    }

    /** @return Collection<int, TreatmentPlan> Las opciones del presupuesto por aceptar, si el paciente tiene que elegir una. */
    private function pendingOptions(): Collection
    {
        return VisitCloseOut::planToAccept($this->getConsultation())?->optionsToChooseFrom() ?? collect();
    }

    /** La opción que eligió, si es una de las que tiene por elegir. */
    private function chosenOption(mixed $planId): ?TreatmentPlan
    {
        return filled($planId) ? $this->pendingOptions()->first(fn (TreatmentPlan $option) => $option->getKey() === (int) $planId) : null;
    }

    /** Se lleva el presupuesto por WhatsApp: con eso queda como presentado. */
    public function sendPlanAction(): Action
    {
        return SendWhatsAppAction::compose('sendPlan', fn () => app(TreatmentPlanService::class)->whatsappDraft(VisitCloseOut::planToAccept($this->getConsultation())))
            ->hidden(fn () => ! ($plan = VisitCloseOut::planToAccept($this->getConsultation())) || $plan->patient->account === null || ! auth()->user()->can('update', $plan))
            ->after(fn () => ($plan = VisitCloseOut::planToAccept($this->getConsultation())) ? app(TreatmentPlanService::class)->markProposed($plan) : null);
    }

    private function getConsultation(): Consultation
    {
        /** @var Consultation */
        return $this->getRecord();
    }

    /** Si en esta atención se colocó un implante y quien la ve ve lo clínico: lleva su informe y su carné. Una vez por pedido. */
    public function isImplantSurgery(): bool
    {
        return $this->implantSurgery ??= auth()->user()->can('viewClinical', $this->getConsultation()->patient)
            && app(ImplantCard::class)->isSurgery($this->getConsultation());
    }

    /** Lo de isImplantSurgery(), mientras dura el pedido (no viaja con la página). */
    private ?bool $implantSurgery = null;
}
