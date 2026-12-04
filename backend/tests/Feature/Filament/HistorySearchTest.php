<?php

namespace Tests\Feature\Filament;

use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Consultations\Pages\EditConsultation;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Filament\Resources\Patients\Pages\ViewPatient;
use App\Livewire\HistorySearchPanel;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Icd10Code;
use App\Models\OdontogramCondition;
use App\Models\Patient;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\HistorySearch;
use App\Services\Clinical\OdontogramService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * Buscar en su historia: lo de una pieza, un medicamento o un tratamiento en todo lo del paciente, sin abrir
 * atención por atención. Sin tildes, por el comienzo de cada palabra, un número entero y con todas las palabras.
 */
class HistorySearchTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        // Lunes 2 de noviembre de 2026, 8:00.
        $this->freezeMonday();
        $this->doctor = Doctor::factory()->withSchedule()->create(['name' => 'Dra. Ana Torres']);
        $this->patient = Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Quispe']);
        $this->actingAs($this->doctorUser());
    }

    public function test_a_tooth_brings_its_diagnosis_its_plan_and_what_was_done_newest_first(): void
    {
        // Los datos de la resina guardados en otro orden, como los devuelve MySQL: salen en el de la ficha.
        $filling = $this->visit('2026-09-10 10:00', ['procedures' => 'Resina en oclusal, sin complicaciones.', 'procedure_details' => ['shade' => 'A2', 'tooth' => '36', 'surfaces' => 'MO']]);
        $evaluation = $this->visit('2026-08-20 10:00', ['clinical_exam' => 'Caries profunda en 36 y 46.']);
        $evaluation->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K02.1')->value('id'), 'tooth' => '36']);
        $this->visit('2026-10-15 10:00', ['chief_complaint' => 'Control de la presión: 136/80.']);
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'title' => 'Curaciones', 'status' => TreatmentPlanStatus::Accepted, 'proposed_at' => '2026-08-20 11:00']);
        $plan->items()->create(['description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'MO', 'unit_price' => 120, 'sessions_planned' => 1]);

        $found = $this->search('36');

        // La de la presión 136/80 no es de la pieza 36.
        $this->assertSame(3, $found['total']);
        $this->assertSame(['Atención', 'Curaciones', 'Atención'], array_map(fn (array $result) => strip_tags($result['title']), $found['results']));
        $this->assertSame(['10 sep. 2026', '20 ago. 2026', '20 ago. 2026'], array_column($found['results'], 'date'));
        $this->assertSame([['label' => 'Evolución', 'html' => 'Pieza <mark>36</mark> · Caras MO · Color A2. Resina en oclusal, sin complicaciones.']], $found['results'][0]['matches']);
        $this->assertSame('Plan aceptado', $found['results'][1]['subtitle']);
        $this->assertSame([
            ['label' => 'Examen', 'html' => 'Caries profunda en <mark>36</mark> y 46.'],
            ['label' => 'Diagnóstico', 'html' => 'K02.1 Caries de la dentina (pieza <mark>36</mark>)'],
        ], $found['results'][2]['matches']);
        $this->assertNull($found['results'][2]['subtitle']);
        // Una atención ya cerrada se abre para leerla.
        $this->assertSame(ConsultationResource::getUrl('view', ['record' => $filling]), $found['results'][0]['url']);
    }

    public function test_without_accents_or_capitals_by_the_start_of_each_word_and_with_every_word(): void
    {
        $this->visit('2026-10-01 10:00', ['chief_complaint' => 'Urgencia: dolor fuerte.', 'procedures' => 'Extracción de la pieza 38.']);
        $this->visit('2026-10-20 10:00', ['procedures' => 'Endodoncia de la pieza 46: conductos MV, ML y D.']);

        $this->assertSame(['<mark>Extracción</mark> de la pieza 38.'], $this->snippets('extraccion'));
        $this->assertSame(['<mark>Endo</mark>doncia de la pieza 46: conductos MV, ML y D.'], $this->snippets('ENDO'));
        // "encia" no está dentro de "urgencia": se busca por el comienzo de cada palabra.
        $this->assertSame(0, $this->search('encia')['total']);
        // Con dos palabras, lo que tiene las dos.
        $this->assertSame(['<mark>Extracción</mark> de la pieza <mark>38</mark>.'], $this->snippets('extraccion 38'));
        $this->assertSame(0, $this->search('extraccion 46')['total']);
        // Una letra sola no busca nada.
        $this->assertSame(0, $this->search('d')['total']);
    }

    public function test_what_was_written_shows_as_text_and_only_this_patients_history_is_searched(): void
    {
        $this->visit('2026-10-01 10:00', ['chief_complaint' => 'Trae <b>su radiografía</b> & dolor.']);
        Consultation::factory()->for($this->doctor)->create(['chief_complaint' => 'Dolor en otra persona.', 'attended_at' => '2026-10-02 10:00']);

        $found = $this->search('dolor');

        $this->assertSame(1, $found['total']);
        $this->assertSame('Trae &lt;b&gt;su radiografía&lt;/b&gt; &amp; <mark>dolor</mark>.', $found['results'][0]['matches'][0]['html']);
    }

    public function test_allergies_and_the_odontogram_of_now_come_before_the_visits(): void
    {
        $this->patient->medicalBackground()->create(['allergies' => 'Penicilina', 'conditions' => ['hypertension']]);
        $this->visit('2026-10-20 10:00', ['indications' => 'No tomar penicilina: es alérgica.']);
        $consultation = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctorUser());
        foreach ([36, 17, 26, 46] as $tooth) {
            app(OdontogramService::class)->toggle($consultation->odontogram, OdontogramCondition::where('code', 'caries')->firstOrFail(), ToothState::Bad, $tooth, 'O', abbreviation: 'CD');
        }

        $this->assertSame(['Antecedentes médicos', 'Atención'], $this->titles('penicilina'));
        $this->assertSame(['Antecedentes médicos'], $this->titles('hipertension'));
        // Del odontograma, solo la pieza buscada; con una palabra que está en varias, las tres primeras y cuántas más.
        $this->assertSame([['label' => 'Piezas', 'html' => 'Pieza <mark>36</mark> (oclusal): Caries (CD · dentina), por tratar']], $this->search('36')['results'][0]['matches']);
        $this->assertSame(
            'Pieza 17 (oclusal): <mark>Caries</mark> (CD · dentina), por tratar; Pieza 26 (oclusal): <mark>Caries</mark> (CD · dentina), por tratar; Pieza 36 (oclusal): <mark>Caries</mark> (CD · dentina), por tratar y 1 más',
            $this->search('caries')['results'][0]['matches'][0]['html'],
        );
        $this->assertSame([17, 26, 36, 46], app(HistorySearch::class)->teeth($this->patient));
    }

    public function test_the_doctor_searches_from_the_record_the_patient_page_and_while_attending(): void
    {
        $this->visit('2026-10-01 10:00', ['procedures' => 'Endodoncia de la pieza 46.'])
            ->diagnoses()->create(['icd10_code_id' => Icd10Code::where('code', 'K04.0')->value('id'), 'tooth' => '46']);
        $attending = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctorUser());

        Livewire::test(ViewClinicalRecord::class, ['record' => $this->patient->getRouteKey()])
            ->assertActionVisible('historySearch')
            ->mountAction('historySearch')
            ->assertMountedActionModalSee('Buscar en su historia');
        Livewire::test(ViewPatient::class, ['record' => $this->patient->getRouteKey()])
            ->assertActionVisible('historySearch');
        Livewire::test(EditConsultation::class, ['record' => $attending->getRouteKey()])
            ->assertSee('Buscar en su historia')
            ->mountAction('historySearch')
            ->assertMountedActionModalSee('Buscar en su historia');

        // Antes de escribir, sus piezas con algo anotado; con un toque, lo de esa pieza.
        Livewire::test(HistorySearchPanel::class, ['patientId' => $this->patient->id])
            ->assertSee('Sus piezas con algo anotado')
            ->assertSeeHtml('wire:click="searchTooth(46)"')
            ->call('searchTooth', 46)
            ->assertSet('query', '46')
            ->assertSee('1 resultado')
            ->assertSeeHtml('<mark>46</mark>')
            ->set('query', 'zzz')
            ->assertSee('No hay nada con');
    }

    public function test_who_does_not_see_the_history_cannot_search_it(): void
    {
        $this->visit('2026-10-01 10:00');
        $otherDoctor = Doctor::factory()->create();

        $this->actingAs(User::factory()->reception()->create());
        Livewire::test(ViewPatient::class, ['record' => $this->patient->getRouteKey()])
            ->assertActionHidden('historySearch');
        Livewire::test(HistorySearchPanel::class, ['patientId' => $this->patient->id])
            ->assertForbidden();

        // Un doctor que no lo atiende tampoco.
        $this->actingAs($otherDoctor->user);
        Livewire::test(HistorySearchPanel::class, ['patientId' => $this->patient->id])
            ->assertForbidden();
    }

    /** @param  array<string, mixed>  $written */
    private function visit(string $at, array $written = []): Consultation
    {
        return Consultation::factory()->for($this->doctor)->for($this->patient)->create([
            'attended_at' => $at,
            'chief_complaint' => null,
            'current_illness' => null,
            'clinical_exam' => null,
            'diagnosis_notes' => null,
            'procedures' => null,
            'indications' => null,
            'next_steps' => null,
            ...$written,
            'closed_at' => $at,
        ]);
    }

    /** @return array{results: list<array<string, mixed>>, total: int} */
    private function search(string $query): array
    {
        return app(HistorySearch::class)->search($this->patient, $query);
    }

    /** @return list<string> */
    private function snippets(string $query): array
    {
        return array_map(fn (array $result) => $result['matches'][0]['html'], $this->search($query)['results']);
    }

    /** @return list<string> */
    private function titles(string $query): array
    {
        return array_map(fn (array $result) => strip_tags($result['title']), $this->search($query)['results']);
    }

    private function doctorUser(): User
    {
        /** @var User */
        return $this->doctor->user;
    }
}
