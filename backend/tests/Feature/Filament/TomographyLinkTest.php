<?php

namespace Tests\Feature\Filament;

use App\Enums\ClinicalFileType;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\RelationManagers\ClinicalFilesRelationManager;
use App\Models\ClinicalFile;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Treatment;
use App\Services\Clinical\ClinicalFileService;
use App\Services\Clinical\ConsultationService;
use Database\Seeders\CatalogSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * La tomografía la guarda el centro de imágenes y da un enlace para verla: en la historia queda solo el enlace, a un
 * toque y sin ocupar espacio.
 */
class TomographyLinkTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private const LINK = 'https://visor.imagenes.example/estudio/7Q2KX';

    private Doctor $doctor;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();
        Storage::fake(ClinicalFileService::DISK);
        $this->doctor = $this->doctorOffering(Treatment::factory()->create());
        $this->patient = Patient::factory()->create();
        app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctor->user);
        $this->actingAs($this->doctor->user);
    }

    public function test_the_doctor_saves_the_link_in_the_history_and_it_opens_the_imaging_center_page(): void
    {
        Livewire::test(ClinicalFilesRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->callAction(TestAction::make('tomographyLink')->table(), data: ['link' => self::LINK, 'title' => 'Centro de imágenes del Sur', 'taken_at' => '2026-10-30'])
            ->assertHasNoActionErrors()
            ->assertNotified('Enlace de la tomografía guardado')
            ->assertSee('Centro de imágenes del Sur')
            ->assertSeeHtml('href="'.self::LINK.'"');

        $tomography = ClinicalFile::query()->sole();
        $this->assertSame(
            [ClinicalFileType::Tomography, self::LINK, null, 0, '2026-10-30', null],
            [$tomography->type, $tomography->url(), $tomography->path, $tomography->size_bytes, $tomography->taken_at->toDateString(), $tomography->consultation_id],
        );
        // No se subió nada: no ocupa espacio en el disco, y el panel no tiene un archivo que entregar.
        $this->assertSame([], Storage::disk(ClinicalFileService::DISK)->allFiles());
        $this->get(Filament::getPanel('admin')->route('clinical-files.show', ['file' => $tomography]))->assertNotFound();
    }

    public function test_the_one_that_opens_is_the_latest_linked_or_uploaded(): void
    {
        $files = app(ClinicalFileService::class);
        $files->storeLink($this->patient, self::LINK, $this->doctor->user, takenAt: now()->subYear());
        $report = $files->store($this->patient, UploadedFile::fake()->create('informe.pdf', 120, 'application/pdf'), ClinicalFileType::Tomography, $this->doctor->user, takenAt: now()->subWeek());
        $files->store($this->patient, UploadedFile::fake()->image('sonrisa.jpg'), ClinicalFileType::Photo, $this->doctor->user);

        $this->assertTrue($report->is($files->latestTomography($this->patient->id)));
        $this->assertStringContainsString('/panel/', $report->url());
    }

    /** @return array<string, array{0: string}> */
    public static function linksThatAreNotAWebPage(): array
    {
        return [
            'un texto' => ['tomografía del lunes'],
            'código en vez de una página' => ['javascript:alert(1)'],
            'otro protocolo' => ['ftp://imagenes.example/estudio.zip'],
        ];
    }

    #[DataProvider('linksThatAreNotAWebPage')]
    public function test_only_a_web_page_link_is_saved(string $link): void
    {
        Livewire::test(ClinicalFilesRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->callAction(TestAction::make('tomographyLink')->table(), data: ['link' => $link, 'taken_at' => '2026-10-30'])
            ->assertHasActionErrors(['link']);

        $this->assertSame(0, ClinicalFile::query()->count());
    }

    public function test_from_the_visit_it_stays_with_the_visit_and_its_link_can_be_corrected(): void
    {
        $consultation = $this->patient->consultations()->sole();

        Livewire::test(EditConsultation::class, ['record' => $consultation->getRouteKey()])
            ->callAction(TestAction::make('addTomographyLink')->schemaComponent('files'), data: ['link' => self::LINK, 'taken_at' => '2026-11-02'])
            ->assertHasNoActionErrors()
            ->assertSeeHtml('href="'.self::LINK.'"');

        $tomography = ClinicalFile::query()->sole();
        $this->assertSame([$consultation->id, 'Tomografía'], [$tomography->consultation_id, $tomography->title]);

        Livewire::test(ClinicalFilesRelationManager::class, ['ownerRecord' => $this->patient, 'pageClass' => ViewClinicalRecord::class])
            ->mountAction(TestAction::make('edit')->table($tomography))
            ->assertSchemaStateSet(['link' => self::LINK])
            ->fillForm(['link' => 'https://visor.imagenes.example/estudio/8R3LY'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('https://visor.imagenes.example/estudio/8R3LY', $tomography->fresh()->link);
    }
}
