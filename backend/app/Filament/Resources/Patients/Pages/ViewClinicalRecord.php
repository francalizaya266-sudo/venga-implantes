<?php

namespace App\Filament\Resources\Patients\Pages;

use App\Enums\Sex;
use App\Filament\Actions\HistorySearchAction;
use App\Filament\Resources\Consultations\Pages\ListConsultations;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Resources\Patients\RelationManagers\AppointmentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ClinicalFilesRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ConsentsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\ConsultationsRelationManager;
use App\Filament\Resources\Patients\RelationManagers\TreatmentPlansRelationManager;
use App\Filament\Resources\Patients\Schemas\ClinicalRecordInfolist;
use App\Models\Odontogram;
use App\Models\Patient;
use App\Services\Clinical\ImplantCard;
use App\Services\Clinical\Mouth3d;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** Historia clínica del paciente: alertas, antecedentes, odontograma, atenciones, planes, radiografías y consentimientos. */
class ViewClinicalRecord extends ViewRecord
{
    protected static string $resource = PatientResource::class;

    /** Si tiene implantes colocados (y entonces su carné): se averigua una vez por pedido. */
    private ?bool $hasImplants = null;

    /** Si ya tiene odontograma (y entonces su boca en 3D): se averigua una vez por pedido. */
    private ?bool $hasOdontogram = null;

    /**
     * Baja hasta las pestañas y se queda ahí mientras termina de cargar lo de arriba (el odontograma llega
     * después y empuja la página); en cuanto la persona toca algo, deja de moverla.
     */
    private const SCROLL_TO_TABS = <<<'JS'
        (() => {
            const tabs = document.getElementById('content.relationManagerTabs');

            if (! tabs) {
                return;
            }

            const until = Date.now() + 3000;
            const anchor = () => tabs.scrollIntoView({ block: 'start' });
            const observer = new ResizeObserver(() => Date.now() < until ? anchor() : observer.disconnect());

            ['wheel', 'touchstart', 'keydown', 'pointerdown'].forEach((name) => window.addEventListener(name, () => observer.disconnect(), { once: true, passive: true }));
            observer.observe(document.body);
            anchor();
        })()
        JS;

    /**
     * Quien llega desde un presupuesto o una atención ("Ver en su historia") viene por una pestaña de abajo:
     * la página baja sola hasta ahí en vez de dejarlo arriba, en los antecedentes.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (request()->query('relation') !== null) {
            $this->js(self::SCROLL_TO_TABS);
        }
    }

    /** El nombre del paciente como título: se sabe de quién es la historia sin leer la línea de abajo. */
    public function getTitle(): string|Htmlable
    {
        /** @var Patient $patient */
        $patient = $this->getRecord();

        return $patient->full_name;
    }

    /** "Historia clínica · 50 años · DNI 93032844 · Femenino". */
    public function getSubheading(): string|Htmlable|null
    {
        /** @var Patient $patient */
        $patient = $this->getRecord();
        /** @var Sex|null $sex */
        $sex = $patient->sex;

        return collect([
            'Historia clínica',
            $patient->age !== null ? $patient->age.($patient->age === 1 ? ' año' : ' años') : null,
            $patient->document_number ? $patient->document_type?->getLabel().' '.$patient->document_number : null,
            $sex?->getLabel(),
        ])->filter()->implode(' · ');
    }

    public function getBreadcrumb(): string
    {
        return 'Historia clínica';
    }

    protected function authorizeAccess(): void
    {
        abort_unless(auth()->user()->can('viewClinical', $this->getRecord()), 403);
    }

    public function infolist(Schema $schema): Schema
    {
        return ClinicalRecordInfolist::configure($schema);
    }

    protected function getAllRelationManagers(): array
    {
        // Citas después de los planes: los enlaces "Ver en su historia" abren la pestaña de planes por su número (1).
        return [ConsultationsRelationManager::class, TreatmentPlansRelationManager::class, AppointmentsRelationManager::class, ClinicalFilesRelationManager::class, ConsentsRelationManager::class];
    }

    /** "Nueva atención" arriba, en azul: antes había que bajar hasta la pestaña Atenciones para encontrarla. */
    protected function getHeaderActions(): array
    {
        /** @var Patient $patient */
        $patient = $this->getRecord();

        return [
            ListConsultations::withoutAppointmentAction($patient),
            HistorySearchAction::make(fn () => $patient),
            Action::make('print')
                ->label('Imprimir (PDF)')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->url(fn () => Filament::getPanel('admin')->route('print.history', ['patient' => $this->getRecord()]))
                ->openUrlInNewTab(),
            // Su boca en 3D para girarla y mostrársela: cada pieza con lo que tiene y, si le toca, su implante paso a paso.
            Action::make('mouth3d')
                ->label('Ver en 3D')
                ->icon(Heroicon::OutlinedCube)
                ->color('gray')
                ->visible(fn () => $this->hasOdontogram ??= Odontogram::query()->where('patient_id', $patient->getKey())->exists())
                ->url(fn () => Mouth3d::url($patient))
                ->openUrlInNewTab(),
            // Con implantes colocados: su carné, para imprimir con el carné para la billetera o enviarlo por WhatsApp.
            Action::make('implantCard')
                ->label('Carné de implantes')
                ->icon(Heroicon::OutlinedIdentification)
                ->color('gray')
                ->visible(fn () => $this->hasImplants ??= app(ImplantCard::class)->implants($patient) !== [])
                ->url(fn () => ImplantCard::printUrl($patient))
                ->openUrlInNewTab(),
            Action::make('patient')
                ->label('Ficha del paciente')
                ->icon(Heroicon::OutlinedUser)
                ->color('gray')
                ->url(fn () => PatientResource::getUrl('view', ['record' => $this->getRecord()])),
        ];
    }
}
