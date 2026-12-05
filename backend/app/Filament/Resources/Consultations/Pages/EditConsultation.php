<?php

namespace App\Filament\Resources\Consultations\Pages;

use App\Enums\DiagnosisType;
use App\Exceptions\ClinicalException;
use App\Filament\Actions\EditMedicalBackgroundAction;
use App\Filament\Actions\HistorySearchAction;
use App\Filament\Actions\PatientDocumentAction;
use App\Filament\Actions\SendToLabAction;
use App\Filament\Actions\SignConsentAction;
use App\Filament\Actions\TomographyLinkAction;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Schemas\ConsultationForm;
use App\Filament\Resources\Consultations\Schemas\SuppliesUsedField;
use App\Filament\Support\Notify;
use App\Filament\Support\VisitCloseOut;
use App\Models\Appointment;
use App\Models\ClinicalTemplate;
use App\Models\Consultation;
use App\Models\Patient;
use App\Models\Supply;
use App\Models\TreatmentPlanItem;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\ImplantSurgery;
use App\Services\Clinical\PrescriptionService;
use App\Services\Clinical\TreatmentPlanService;
use App\Services\Inventory\InventoryService;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/** Pantalla donde el doctor escribe mientras atiende. */
class EditConsultation extends EditRecord
{
    protected static string $resource = ConsultationResource::class;

    /** Si la atención ya se cerró o es de otro doctor, se abre en modo lectura. */
    public function mount(int|string $record): void
    {
        $consultation = $this->resolveRecord($record);

        if (! auth()->user()->can('update', $consultation) && auth()->user()->can('view', $consultation)) {
            throw new HttpResponseException(redirect(ConsultationResource::getUrl('view', ['record' => $consultation])));
        }

        parent::mount($record);

        $this->savedFingerprint = $this->fingerprint();
    }

    /** La atención ya no se podía editar cuando llegó este pedido (se terminó aquí o en otra pestaña): la pantalla quedó atrás. */
    private bool $isStale = false;

    /**
     * Si la atención deja de poder editarse con la pantalla abierta, lo que esta pantalla todavía pida (un segundo toque
     * mientras carga, el guardado automático, otra pestaña) no se hace ni rebota con un cuadro de error: la pantalla pasa
     * a la atención terminada, en modo lectura, como al abrirla. El paso lo da Livewire y no una redirección del
     * servidor, porque el navegador la seguiría como un pedido de Livewire y el panel la rechazaría.
     */
    public function hydrate(): void
    {
        $consultation = $this->getConsultation();

        if (! auth()->user()->can('update', $consultation) && auth()->user()->can('view', $consultation)) {
            $this->isStale = true;
            $this->redirect(ConsultationResource::getUrl('view', ['record' => $consultation]));
            $this->skipRender();

            return;
        }

        parent::hydrate();
    }

    /** En la pantalla que quedó atrás, sus acciones (terminar, plantilla, descartar) ya no se abren ni se hacen. */
    public function getDefaultActionAuthorizationResponse(Action $action): ?Response
    {
        return $this->isStale ? Response::deny() : parent::getDefaultActionAuthorizationResponse($action);
    }

    /** En la pantalla que quedó atrás, "Guardar ahora" tampoco guarda ni rebota: la pantalla ya pasa a la atención terminada. */
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        if ($this->isStale) {
            return;
        }

        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }

    /** Hora del último guardado automático, para mostrarla en la barra fija. */
    #[Locked]
    public ?string $autosavedAt = null;

    /** Huella de lo último guardado: el guardado automático solo guarda si algo cambió. */
    #[Locked]
    public ?string $savedFingerprint = null;

    /** Mientras se guarda solo, lo incompleto no se marca en pantalla ni mueve la página. */
    private bool $isAutosaving = false;

    private bool $autosaveFailed = false;

    /** Por qué no se pudo guardar lo último (un diagnóstico sin código, por ejemplo): la barra lo avisa. */
    #[Locked]
    public ?string $unsavedReason = null;

    /** Qué falta, dicho como en el consultorio, según el primer campo que no pasó. */
    private const UNSAVED_REASONS = [
        'data.diagnoses' => 'falta el código CIE-10 de un diagnóstico',
        'data.vital_signs.weight' => 'revisa el peso',
        'data.vital_signs' => 'revisa los signos vitales',
        'data.prices' => 'revisa un precio',
        'data.prescription_items' => 'revisa la receta',
        'data.procedure_details' => 'revisa los datos del tratamiento',
    ];

    /** Medicamentos del formulario: se guardan aparte, en la receta de la atención. */
    private array $prescriptionItems = [];

    /** Notas del diagnóstico: se abren con "Agregar una nota" (o solas, si ya tienen algo). */
    public bool $showDiagnosisNotes = false;

    public function getTitle(): string|Htmlable
    {
        return 'Atención de '.$this->getConsultation()->patient->full_name;
    }

    /** Sin encabezado grande: la barra fija hace de encabezado, con el nombre, la cita y Terminar. */
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumb(): string
    {
        return 'Atender';
    }

    /** Sin "Atenciones › Atender" arriba: mientras se atiende, ese espacio es para la atención. */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    /** Las acciones viven en la barra fija (siempre a la vista), no arriba ni al final de la página. */
    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    public function signConsentAction(): Action
    {
        return SignConsentAction::make(fn () => $this->getConsultation()->patient, fn () => $this->getConsultation()->appointment?->treatment)
            ->label('Consentimiento');
    }

    /** El enlace de la tomografía, desde su renglón en la lista de la cirugía: queda en la historia y unido a la atención. */
    public function tomographyLinkAction(): Action
    {
        return TomographyLinkAction::make(fn () => $this->getConsultation()->patient, fn () => $this->getConsultation());
    }

    /** Constancia, orden de radiografía o tomografía, derivación o descanso médico, llenos con sus datos. */
    public function patientDocumentAction(): Action
    {
        return PatientDocumentAction::make(fn () => $this->getConsultation());
    }

    /** Lo de una pieza, un medicamento o un tratamiento en toda su historia, sin salir de la atención. */
    public function historySearchAction(): Action
    {
        return HistorySearchAction::make(fn () => Patient::query()->findOrFail($this->getConsultation()->patient_id));
    }

    /** Lo que sale al laboratorio en esta atención (la corona, la prótesis): se anota sin salir de ella. */
    public function sendToLabAction(): Action
    {
        return SendToLabAction::make(fn () => $this->getConsultation()->patient, fn () => $this->getConsultation()->doctor_id);
    }

    public function editBackgroundAction(): Action
    {
        return EditMedicalBackgroundAction::make(fn () => $this->getConsultation()->patient);
    }

    /** Desde la barra, de un toque: se le preguntó y no tiene alergias ni enfermedades, ni toma medicamentos. */
    public function nothingRelevantAction(): Action
    {
        return EditMedicalBackgroundAction::nothingRelevant(fn () => $this->getConsultation()->patient);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'prescription_items' => app(PrescriptionService::class)->itemsOf($this->getConsultation())];
    }

    /** Cada línea de lo hecho llega con su precio: el que puso el dentista o, si no lo cambió, el sugerido. */
    protected function afterFill(): void
    {
        $this->data['prices'] = ConsultationForm::pricesFor($this->getConsultation(), $this->data['treatments'] ?? [], $this->data['planItems'] ?? [], $this->getConsultation()->prices ?? []);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->prescriptionItems = Arr::pull($data, 'prescription_items') ?? [];
        $data['prices'] = ConsultationForm::changedPrices($this->getConsultation(), $this->data['treatments'] ?? [], $this->data['planItems'] ?? [], $this->data['prices'] ?? []);

        return $data;
    }

    protected function afterSave(): void
    {
        app(PrescriptionService::class)->syncForConsultation($this->getConsultation(), $this->prescriptionItems);
        $this->makeRoomForProcedureDetails();
        $this->savedFingerprint = $this->fingerprint();
        $this->autosavedAt = now()->format('H:i');
        $this->unsavedReason = null;
    }

    /**
     * En una atención sin cita, los datos propios del tratamiento (pieza, anestesia, sutura) aparecen recién al
     * guardarse qué se trabajó. Llegan con su lugar en el formulario: sin él, lo que se escribe en ellos no se guarda.
     */
    private function makeRoomForProcedureDetails(): void
    {
        $fields = $this->getConsultation()->procedureKind()->detailFields();

        if ($fields === []) {
            return;
        }

        $details = $this->data['procedure_details'] ?? [];

        foreach ($fields as $key => $field) {
            $details[$key] ??= $field['type'] === 'toggle' ? false : null;
        }

        $this->data['procedure_details'] = $details;
    }

    /**
     * Guardado automático del borrador (lo llama la barra fija cada pocos segundos), como el odontograma.
     * Si falta completar algo (por ejemplo, un diagnóstico sin código), no lo marca en rojo mientras se escribe:
     * la barra dice "Sin guardar" y qué falta, y se guarda solo apenas se complete.
     */
    public function autosave(): void
    {
        if (! auth()->user()->can('update', $this->getConsultation()) || $this->fingerprint() === $this->savedFingerprint) {
            $this->skipRender();

            return;
        }

        $unsavedBefore = $this->unsavedReason;
        $this->isAutosaving = true;
        $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        $this->isAutosaving = false;

        if ($this->autosaveFailed) {
            $this->resetErrorBag();

            // Mientras falte lo mismo, la barra ya lo dice: no hay nada que repintar.
            if ($this->unsavedReason === $unsavedBefore) {
                $this->skipRender();
            }

            return;
        }

        $this->autosavedAt = now()->format('H:i');
    }

    protected function onValidationError(ValidationException $exception): void
    {
        $field = (string) array_key_first($exception->errors());
        $this->unsavedReason = Arr::first(self::UNSAVED_REASONS, fn (string $reason, string $path) => str_starts_with($field, $path)) ?? 'falta completar algo';

        if ($this->isAutosaving) {
            $this->autosaveFailed = true;

            throw new Halt;
        }

        parent::onValidationError($exception);
    }

    private function fingerprint(): string
    {
        return md5((string) json_encode($this->data));
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Guardado';
    }

    /**
     * Lo elegido en las sugerencias del odontograma: los procedimientos ya quedaron en el plan, y los
     * diagnósticos se guardan y se suman a la lista sin tocar lo que el doctor está escribiendo.
     *
     * @param  list<array{icd10_code_id: int, tooth: string}>  $diagnoses
     */
    #[On('odontogram-suggestions-applied')]
    public function addFromOdontogram(array $diagnoses = [], int $planned = 0, string $plannedTotal = ''): void
    {
        $consultation = $this->getConsultation();

        if (! auth()->user()->can('update', $consultation)) {
            return;
        }

        $state = collect($this->data['diagnoses'] ?? []);
        $added = 0;

        foreach ($diagnoses as $row) {
            $exists = $state->contains(fn (array $item) => (int) ($item['icd10_code_id'] ?? 0) === (int) $row['icd10_code_id'] && (string) ($item['tooth'] ?? '') === (string) $row['tooth']);

            if ($exists) {
                continue;
            }

            $diagnosis = $consultation->diagnoses()->create(['icd10_code_id' => $row['icd10_code_id'], 'tooth' => $row['tooth'], 'type' => DiagnosisType::Definitive]);
            $state->put('record-'.$diagnosis->getKey(), ['icd10_code_id' => $diagnosis->icd10_code_id, 'tooth' => $diagnosis->tooth, 'type' => DiagnosisType::Definitive->value]);
            $added++;
        }

        $this->data['diagnoses'] = $state->all();

        $parts = array_filter([
            $planned ? ($planned === 1 ? '1 procedimiento' : "{$planned} procedimientos").' al plan'.($plannedTotal ? " ({$plannedTotal})" : '') : null,
            $added ? ($added === 1 ? '1 diagnóstico' : "{$added} diagnósticos") : null,
        ]);

        Notification::make()
            ->title($parts ? 'Se agregaron '.implode(' y ', $parts).'.' : 'Eso ya estaba agregado.')
            ->status($parts ? 'success' : 'info')
            ->send();
    }

    /**
     * "Tratado" en el odontograma: el procedimiento del plan queda marcado como trabajado hoy, a la
     * vista para desmarcarlo. Se cobra recién al terminar la atención, como lo marcado a mano.
     *
     * @param  list<int>  $items
     */
    #[On('odontogram-plan-items-worked')]
    public function markPlanItemsWorked(array $items = []): void
    {
        $consultation = $this->getConsultation();

        if (! auth()->user()->can('update', $consultation)) {
            return;
        }

        $worked = app(TreatmentPlanService::class)->workableItems($consultation->patient, $consultation)->whereIn('id', $items);
        $current = array_map('strval', $this->data['planItems'] ?? []);
        $added = [];

        foreach ($worked as $item) {
            if (! in_array((string) $item->getKey(), $current, true)) {
                $current[] = $added[] = (string) $item->getKey();
            }
        }

        $this->data['planItems'] = $current;

        if ($worked->isNotEmpty()) {
            Notification::make()
                ->success()
                ->title('Marcado como trabajado hoy: '.$worked->map->label()->implode(', ').'.')
                ->body('Se cobra al terminar la atención. Si no se hizo hoy, desmárcalo en "Lo que se hizo".')
                ->send();
        }

        $this->data['treatments'] = ConsultationForm::withoutWhatThePlanCovers($this->data['treatments'] ?? [], $added);
        $this->data['prices'] = ConsultationForm::pricesFor($consultation, $this->data['treatments'], $current, $this->data['prices'] ?? []);
    }

    /**
     * Un punto de la lista de la cirugía del implante ("tomography", "premedication"…), de un toque: se guarda en el
     * momento, como el odontograma. Tocar la respuesta ya marcada la quita.
     */
    public function markSurgeryCheck(string $check, string $value): void
    {
        $consultation = $this->getConsultation();

        if (! auth()->user()->can('update', $consultation)) {
            return;
        }

        ImplantSurgery::mark($consultation, $check, $value, auth()->user());
    }

    /** Guarda, cierra la atención, marca la cita como atendida y ofrece programar la siguiente. */
    public function closeAction(): Action
    {
        return Action::make('close')
            ->label('Terminar atención')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            // Sin inventario es solo una confirmación; con inventario, además, lo que sale de él.
            ->requiresConfirmation(fn () => ! self::tracksInventory())
            ->modalHeading('¿Terminar la atención?')
            ->modalDescription(fn () => $this->closeDescription())
            ->modalWidth(fn () => self::tracksInventory() ? Width::ThreeExtraLarge : null)
            ->modalSubmitActionLabel('Sí, terminar')
            // Con varios materiales la ventana es más alta que una laptop: el botón se queda a la vista.
            ->stickyModalFooter()
            ->fillForm(fn () => self::tracksInventory()
                ? ['supplies_used' => app(InventoryService::class)->plannedUsage($this->getConsultation(), $this->data['planItems'] ?? null, $this->data['treatments'] ?? null)]
                : [])
            ->schema(fn () => self::tracksInventory() ? [SuppliesUsedField::make()] : [])
            ->action(function (array $data, Action $action) {
                // Sin cita o de urgencia, la historia tiene que decir por qué vino.
                if (ConsultationService::needsReason($this->getConsultation(), $this->data)) {
                    Notification::make()->danger()->title('Falta el motivo')->body('En una atención sin cita o de urgencia, anota qué le pasa antes de terminar.')->send();
                    $action->halt();
                }

                $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
                $consultation = $this->getConsultation();

                try {
                    $settled = app(ConsultationService::class)->close($consultation, auth()->user(), array_key_exists('supplies_used', $data) ? ($data['supplies_used'] ?? []) : null);
                } catch (ClinicalException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                // Si quien atendió no cobra, recepción se entera sola de que tiene que cobrarle.
                $handedToReception = VisitCloseOut::handToReceptionAfterClosing($consultation, auth()->user());

                // Arriba de la atención terminada queda lo que sigue: cobrar y agendar la próxima sesión. Aquí, lo que
                // se acomodó solo: el odontograma y las citas que quedaban para lo que se terminó hoy.
                $closed = Notification::make()->success()->title('Atención terminada')
                    ->body(collect([$handedToReception ? 'Recepción ya sabe que tiene que cobrarle.' : null, ...self::settledNotes($settled)])->filter()->map(fn (string $note) => e($note))->implode('<br>') ?: null);

                // Una cita que cambió de procedimiento se lee con calma: el aviso se queda hasta cerrarlo.
                if ($settled['moved'] !== []) {
                    $closed->persistent();
                }

                $closed->send();

                $this->redirect(ConsultationResource::getUrl('view', ['record' => $consultation]));

                // Con materiales, la ventana queda abierta, tal cual, hasta que se abre la atención terminada: cerrarla
                // vaciaría sus listas, que volverían a pedir sus nombres a una atención que ya no se puede editar.
                if (array_key_exists('supplies_used', $data)) {
                    $this->skipRender();
                    $action->halt();
                }
            });
    }

    /**
     * "El odontograma ya muestra tratada la 16 (O)." y, por cada cita que quedaba para lo terminado, a qué viene ahora.
     *
     * @param  array{treated: list<string>, moved: list<array{appointment: Appointment, to: TreatmentPlanItem|null}>}  $settled
     * @return list<string>
     */
    private static function settledNotes(array $settled): array
    {
        $notes = $settled['treated'] === [] ? [] : [
            'El odontograma ya muestra '.(count($settled['treated']) === 1 ? 'tratada la ' : 'tratadas la ').Str::of(implode(', ', $settled['treated']))->replaceLast(', ', ' y la ').'.',
        ];

        foreach ($settled['moved'] as ['appointment' => $visit, 'to' => $to]) {
            /** @var CarbonInterface $startsAt */
            $startsAt = $visit->starts_at;
            $when = 'Su cita del '.$startsAt->translatedFormat('l j').' a las '.$startsAt->format('H:i');
            $notes[] = $to !== null
                ? $when.' era para lo que se terminó hoy: ahora queda para '.Str::lcfirst($to->label()).'.'
                : $when.' era para lo que se terminó hoy y ya no tiene otro procedimiento del plan: revisa si la sigue necesitando.';
        }

        return $notes;
    }

    /** Se abrió por error (otro paciente, una prueba): sale de la lista sin cobrar nada. */
    public function discardAction(): Action
    {
        return Action::make('discard')
            ->label('Descartar atención')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('¿Descartar esta atención?')
            ->modalDescription(fn () => app(ConsultationService::class)->canDiscard($this->getConsultation())
                ? 'Es para una atención abierta por error. No se cobra nada, lo escrito y lo marcado en el odontograma se pierden, y la cita vuelve a quedar por atender.'
                : 'Esta atención ya tiene diagnóstico, archivos o cargos, así que no se puede descartar: termínala.')
            ->modalSubmitActionLabel('Sí, descartar')
            ->modalSubmitAction(fn ($action) => app(ConsultationService::class)->canDiscard($this->getConsultation()) ? $action : false)
            ->action(function () {
                try {
                    app(ConsultationService::class)->discard($this->getConsultation(), auth()->user());
                } catch (ClinicalException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Atención descartada')->send();
                $this->redirect(ConsultationResource::getUrl('index'));
            });
    }

    /** Lo que se cargará, lo que pasa al terminar y, si algo falta, la lista para revisarlo antes. */
    private function closeDescription(): HtmlString
    {
        $consultation = $this->getConsultation();
        $preview = ConsultationForm::chargePreview($consultation, $this->data['treatments'] ?? [], $this->data['planItems'] ?? [], $this->data['prices'] ?? []).' '.(self::tracksInventory()
            ? 'Se guarda lo escrito, la cita queda como atendida y estos materiales salen del inventario. Borra lo que no usaste y agrega lo que usaste de más. Si algo quedó mal, puedes reabrirla durante 24 horas.'
            : 'Se guarda lo escrito y la cita queda como atendida. Si algo quedó mal, puedes reabrirla durante 24 horas.');
        $checks = app(ConsultationService::class)->closingChecks($consultation, $this->data);

        return new HtmlString('<p>'.e($preview).'</p>'.($checks === [] ? '' : '<div class="close-checks"><strong>Revisa antes de terminar</strong><ul>'
            .collect($checks)->map(fn (string $check) => '<li>'.e($check).'</li>')->implode('')
            .'</ul></div>'));
    }

    /** Suma al formulario el texto de una plantilla (sin borrar lo escrito). */
    public function templateAction(): Action
    {
        return Action::make('template')
            ->label('Usar plantilla')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->modalHeading('Usar plantilla')
            ->modalDescription('Llena los campos vacíos y agrega el texto al final de los que ya tienen algo.')
            ->modalSubmitActionLabel('Usar')
            ->schema([
                Select::make('template')
                    ->label('Plantilla')
                    ->options(fn () => ClinicalTemplate::query()
                        ->where('is_active', true)
                        ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', auth()->id()))
                        ->orderBy('name')
                        ->pluck('name', 'id'))
                    ->default(fn () => app(ConsultationService::class)->templateFor($this->getConsultation()->appointment?->treatment, auth()->user())?->getKey())
                    ->required(),
            ])
            ->action(function (array $data) {
                $template = ClinicalTemplate::find($data['template']);

                if ($template) {
                    ['items' => $medications, 'held' => $held] = app(PrescriptionService::class)->fromTemplateFor($template, $this->getConsultation()->patient);

                    $this->data = [
                        ...$this->data,
                        ...ConsultationService::mergeTemplate($this->data, $template),
                        'prescription_items' => PrescriptionService::merge($this->data['prescription_items'] ?? [], $medications),
                    ];
                    Notification::make()->success()->title('Plantilla aplicada. Revisa y guarda.')->send();
                    Notify::heldMedications($held);
                }
            });
    }

    /**
     * Si al terminar se revisa lo que sale del inventario: la clínica lleva inventario y no apagó el
     * descuento en Ajustes.
     */
    private static function tracksInventory(): bool
    {
        return once(fn () => InventoryService::deductsOnClose() && Supply::query()->active()->exists());
    }

    private function getConsultation(): Consultation
    {
        /** @var Consultation */
        return $this->getRecord();
    }
}
