<?php

namespace Tests\Feature\Filament;

use App\Enums\ClinicalFileType;
use App\Enums\Dentition;
use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Livewire\OdontogramChart;
use App\Models\Appointment;
use App\Models\ClinicalFile;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\Odontogram;
use App\Models\OdontogramCondition;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Services\Clinical\ClinicalFileService;
use App\Services\Clinical\OdontogramService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class OdontogramChartTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
    }

    public function test_the_tooth_card_names_the_tooth_and_groups_the_faces_of_a_finding(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $state = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('mark', 36, 'M', 'caries', 'bad', 'CD')
            ->call('mark', 14, null, 'protesis_fija', 'good', null, 16)
            ->viewData('state');

        $this->assertSame('Primer molar inferior izquierdo', $state['teeth'][36]['name']);
        $this->assertTrue($state['teeth'][36]['posterior']);
        $this->assertFalse($state['teeth'][11]['posterior']);
        $this->assertSame([], $state['teeth'][11]['entries']);

        [$caries] = $state['teeth'][36]['entries'];
        $this->assertCount(2, $caries['ids']);
        $this->assertSame(['Caries (CD · dentina)', 'mesial y oclusal', 'bad', true], [$caries['name'], $caries['where'], $caries['state'], $caries['treatable']]);

        // El puente aparece en cada pieza que cubre.
        foreach ([14, 15, 16] as $tooth) {
            $this->assertSame('de la 14 a la 16', $state['teeth'][$tooth]['entries'][0]['where']);
        }
    }

    public function test_a_finding_on_several_faces_is_treated_or_removed_at_once(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $chart = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('mark', 36, 'M', 'caries', 'bad', 'CD');

        // Una sigla por recuadro aunque esté en dos caras.
        $this->assertSame(['CD'], array_column($chart->viewData('teeth')[36]['labels'], 'text'));

        $ids = $consultation->odontogram->entries()->pluck('id')->all();
        $chart->call('markTreated', $ids, 'R');

        $this->assertSame(
            [['restauracion', 'M', ToothState::Good, 'R'], ['restauracion', 'O', ToothState::Good, 'R']],
            $consultation->odontogram->entries()->with('condition')->orderBy('surface')->get()->map(fn ($e) => [$e->condition->code, $e->surface, $e->state, $e->abbreviation])->all(),
        );

        $chart->call('remove', $consultation->odontogram->entries()->pluck('id')->all())
            ->assertSee('Sin hallazgos marcados.');

        $this->assertSame(0, $consultation->odontogram->entries()->count());
    }

    public function test_each_change_is_undone_one_step_at_a_time(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $marks = fn (): array => $consultation->odontogram->entries()->with('condition')->orderBy('surface')->get()
            ->map(fn ($entry) => [$entry->condition->code, $entry->surface, $entry->abbreviation])->all();

        $chart = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertDontSeeHtml('wire:click="undoLast"')
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('mark', 36, 'M', 'caries', 'bad', 'CD')
            ->assertSeeHtml('wire:click="undoLast"');
        $chart->call('markTreated', $consultation->odontogram->entries()->pluck('id')->all(), 'R')
            ->call('remove', $consultation->odontogram->entries()->pluck('id')->all());
        $this->assertSame([], $marks());

        $chart->call('undoLast')->assertNotified('Se deshizo: quitar la marca de la 36');
        $this->assertSame([['restauracion', 'M', 'R'], ['restauracion', 'O', 'R']], $marks());

        $chart->call('undoLast')->assertNotified('Se deshizo: "Tratado" en la 36');
        $this->assertSame([['caries', 'M', 'CD'], ['caries', 'O', 'CD']], $marks());

        $chart->call('undoLast')->call('undoLast');
        $this->assertSame([], $marks());

        // Ya no queda nada por deshacer: el botón se va y tocar de nuevo no hace nada.
        $chart->assertDontSeeHtml('wire:click="undoLast"')->call('undoLast');
        $this->assertSame([], $marks());
    }

    public function test_a_dentition_change_is_undone_too_and_only_by_who_edits(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $consultation->odontogram->update(['dentition' => Dentition::Permanent]);

        Livewire::test(OdontogramChart::class, ['record' => $consultation->fresh(), 'editable' => true])
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('setDentition', Dentition::Mixed->value)
            ->call('undoLast')
            ->assertNotified('Se deshizo: pasar a mixta')
            ->assertSet('dentitionRevision', 2);
        $this->assertSame(Dentition::Permanent, $consultation->odontogram->fresh()->dentition);
        $this->assertSame([36], $consultation->odontogram->entries()->pluck('tooth')->all());

        Livewire::test(OdontogramChart::class, ['record' => $consultation])
            ->assertDontSeeHtml('wire:click="undoLast"')
            ->assertDontSee('Deshacer')
            ->call('setDentition', Dentition::Primary->value);
        $this->assertSame(Dentition::Permanent, $consultation->odontogram->fresh()->dentition);
    }

    public function test_marks_on_a_milk_tooth_go_to_the_adult_tooth_when_changing_to_adult(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $consultation->odontogram->update(['dentition' => Dentition::Mixed]);
        $marks = fn (): array => $consultation->odontogram->entries()->orderBy('tooth')->orderBy('surface')->get()->map(fn ($entry) => $entry->tooth.$entry->surface)->all();

        $chart = Livewire::test(OdontogramChart::class, ['record' => $consultation->fresh(), 'editable' => true])
            ->call('mark', 63, 'M', 'caries', 'bad', 'CD')
            ->call('mark', 63, 'D', 'caries', 'bad', 'CD')
            ->call('setDentition', Dentition::Permanent->value)
            ->assertSee(['2 marcas en la pieza 63, que no existe en adulto. ¿Qué hago con ellas?', 'Pasarlas a la 23', 'Quitarlas y pasar a adulto'])
            ->call('confirmDentition', 'move')
            ->assertDontSee('Pasarlas a la 23');
        $this->assertSame(Dentition::Permanent, $consultation->odontogram->fresh()->dentition);
        $this->assertSame(['23D', '23M'], $marks());

        // Deshacer lo devuelve todo: mixta y la caries en la 63.
        $chart->call('undoLast');
        $this->assertSame(Dentition::Mixed, $consultation->odontogram->fresh()->dentition);
        $this->assertSame(['63D', '63M'], $marks());
    }

    public function test_the_filters_count_teeth_and_today_shows_only_what_changed_since_the_last_visit(): void
    {
        [$doctor, $first] = $this->consultation();
        $this->actingAs($doctor->user);
        $odontograms = app(OdontogramService::class);

        $odontograms->toggle($first->odontogram, $this->condition('caries'), ToothState::Bad, 36, 'O', abbreviation: 'CD');
        $odontograms->toggle($first->odontogram, $this->condition('ausente'), ToothState::Good, 18);

        // En el primer odontograma todo es nuevo: no se resalta nada.
        $summary = Livewire::test(OdontogramChart::class, ['record' => $first, 'editable' => true])->viewData('summary');
        $this->assertSame(['bad' => 1, 'good' => 0, 'missing' => 1, 'today' => 0], $summary);

        // La atención siguiente parte de ese odontograma; hoy se marca la 46.
        $second = Consultation::factory()->for($first->patient)->for($doctor)->create();
        $odontograms->forConsultation($second);
        $odontograms->toggle($second->odontogram, $this->condition('restauracion'), ToothState::Good, 46, 'O', abbreviation: 'R');

        $chart = Livewire::test(OdontogramChart::class, ['record' => $second->fresh(), 'editable' => true]);

        $this->assertSame(['bad' => 1, 'good' => 1, 'missing' => 1, 'today' => 1], $chart->viewData('summary'));
        $this->assertSame([46 => true, 36 => false, 18 => false], collect($chart->viewData('groups'))->mapWithKeys(fn ($g) => [$g['tooth'] => $g['new']])->sortKeysDesc()->all());
        $this->assertTrue($chart->viewData('teeth')[46]['flags']['today']);
        $chart->assertSeeHtml('data-today');
    }

    public function test_what_is_written_is_previewed_on_the_drawing(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $preview = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->set('dictation', '36 MO caries, puente 14 a 16')
            ->viewData('preview');

        $this->assertEqualsCanonicalizing([14, 15, 16, 36], $preview);
    }

    public function test_the_drawing_that_slides_sideways_on_a_phone_is_reached_with_the_keyboard_and_has_a_name(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSeeHtml('<div class="odv-scroll" tabindex="0" role="region" aria-label="Dibujo de los dientes, se desliza de lado">');
    }

    public function test_the_findings_fit_one_row_and_a_child_gets_the_sealant_before_the_implant(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $odontogram = Odontogram::where('consultation_id', $consultation->id)->sole();
        $inView = fn () => Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSeeHtml(['x-data="odontogramChips"', 'x-text="more ? \'Menos\' : \'Más\'"'])
            ->viewData('frequent')->take(7)->pluck('code')->all();

        app(OdontogramService::class)->changeDentition($odontogram, Dentition::Permanent);
        $this->assertSame(['caries', 'restauracion', 'extraccion_indicada', 'ausente', 'implante', 'corona', 'tratamiento_pulpar'], $inView());

        app(OdontogramService::class)->changeDentition($odontogram->fresh(), Dentition::Mixed);
        $this->assertSame(['caries', 'restauracion', 'extraccion_indicada', 'ausente', 'sellante', 'corona', 'tratamiento_pulpar'], $inView());
    }

    public function test_on_a_phone_the_drawing_opens_enlarged_by_the_teeth_of_its_longest_row(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        $odontogram = Odontogram::where('consultation_id', $consultation->id)->sole();

        // En el celular cada pieza mide lo mismo (panel.css): el dibujo sabe cuántas van en su fila más larga.
        app(OdontogramService::class)->changeDentition($odontogram, Dentition::Permanent);
        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSeeHtml('--odv-teeth: 16"');

        app(OdontogramService::class)->changeDentition($odontogram->fresh(), Dentition::Primary);
        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSeeHtml('--odv-teeth: 10"');
    }

    public function test_on_a_tablet_the_drawing_enlarges_itself_the_first_time_it_is_used(): void
    {
        $script = (string) file_get_contents(public_path('js/odontogram.js'));

        // Tablet: se toca con el dedo y hay sitio a lo ancho y a lo alto (un celular echado no cuenta).
        $this->assertStringContainsString("coarse() && window.matchMedia('(min-width: 40rem) and (min-height: 40rem)').matches", $script);

        // Se amplía solo una vez, al tocar una pieza o al elegir un hallazgo; quien vuelve al tamaño normal, se queda ahí.
        $this->assertMatchesRegularExpression('#enlargeOnTablet\(\) \{\s*if \(! onTablet\(\) \|\| this\.expanded \|\| this\.enlargedItself\) \{\s*return false;#', $script);
        $this->assertSame(2, substr_count($script, 'this.enlargeOnTablet()'));

        // Ampliado en una tablet, la ficha de la pieza va debajo del dibujo y no al costado, donde le quitaba un tercio
        // del ancho: al costado solo con mouse o en pantallas de 1440 px o más.
        $this->assertMatchesRegularExpression(
            '#@media \(min-width: 64rem\) and \(pointer: fine\), \(min-width: 90rem\) \{\s*\.odv\.is-expanded \.odv-stage\.has-card \{ display: grid;#',
            (string) file_get_contents(public_path('css/panel.css')),
        );
    }

    public function test_the_abbreviation_box_is_seen_only_on_the_teeth_that_have_one(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);
        app(OdontogramService::class)->changeDentition(Odontogram::where('consultation_id', $consultation->id)->sole(), Dentition::Permanent);

        // La caries lleva sigla (CD); la pieza ausente se dibuja con una X y no lleva ninguna.
        $html = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('mark', 18, null, 'ausente', 'good', null)
            ->html();

        // De las 32 piezas, el recuadro de la 36 es el único con algo adentro: los demás van marcados como vacíos.
        $this->assertSame(1, substr_count($html, 'class="odv-box"'));
        $this->assertSame(31, substr_count($html, 'class="odv-box is-empty"'));
        $this->assertMatchesRegularExpression('#class="odv-box"[^>]*>\s*<text[^>]*>(?:\s|<!--.*?-->)*<tspan[^>]*>CD</tspan>#', $html);

        // Vacíos se esconden en la pantalla y nada más: en papel salen todos, como en el formato de la norma.
        $this->assertMatchesRegularExpression(
            '#@media screen\s*\{\s*\.odv-svg \.odv-box\.is-empty\s*\{\s*display:\s*none;\s*\}\s*\}#',
            (string) file_get_contents(public_path('css/panel.css')),
        );
    }

    public function test_the_tooth_card_opens_the_findings_that_are_not_among_its_frequent_ones_and_only_for_who_edits(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        // "Otro…" abre los demás en la misma ficha (el buscador de arriba puede haber quedado fuera de la vista).
        $catalog = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSeeHtml([
                'x-on:click="toggleRest()" x-bind:aria-expanded="restOpen" x-text="restOpen ? \'Menos\' : \'Otro…\'"',
                'x-show="restOpen" x-cloak role="group" aria-label="Los demás hallazgos"',
                'x-for="code in restList"',
                'x-on:click="pickRest(code)"',
            ])
            ->viewData('config')['catalog'];

        // Lo que la ficha ofrece primero tiene que estar en el catálogo: el navegador saca de ahí el botón, y el resto.
        foreach (OdontogramChart::QUICK as $toothType => $codes) {
            $this->assertSame([], array_values(array_diff($codes, array_keys($catalog))), $toothType);
        }

        // En los botones, los dos de ortodoncia se llaman igual y quedan juntos en la lista.
        $this->assertSame(['Ortodoncia fija', 'Ortodoncia removible'], [$catalog['ortodoncia_fija']['short'], $catalog['ortodoncia_removible']['short']]);

        // Sin poder cambiar, la ficha no ofrece marcar nada.
        Livewire::test(OdontogramChart::class, ['record' => $consultation])
            ->assertDontSeeHtml(['toggleRest()', 'pickRest(code)', 'Los demás hallazgos']);
    }

    public function test_the_search_shortcut_is_listed_only_where_there_is_a_box_to_write_in(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->assertSee(['Buscar o escribir', 'Abrir la pieza 36']);

        Livewire::test(OdontogramChart::class, ['record' => $consultation->patient])
            ->assertDontSee('Buscar o escribir')
            ->assertSee('Abrir la pieza 36');
    }

    public function test_the_3d_mouth_beside_the_drawing_shows_each_mark_as_it_is_made(): void
    {
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        $mouth = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->call('mark', 36, 'O', 'caries', 'bad', 'CD')
            ->call('mark', 15, null, 'ortodoncia_fija', 'good', null, 25)
            ->viewData('mouth');
        $teeth = collect($mouth['teeth'])->keyBy('n');

        $this->assertSame(['O' => 'caries'], $teeth[36]['looks']);
        $this->assertSame([['ortodoncia_fija', 'good', [15, 14, 13, 12, 11, 21, 22, 23, 24, 25]]], array_map(fn (array $span) => [$span['code'], $span['state'], $span['teeth']], $mouth['spans']));
    }

    public function test_the_tooth_card_shows_the_work_of_its_plan_with_its_appointment_or_where_to_book_it(): void
    {
        $this->travelTo('2026-11-02 08:00');
        [$doctor, $consultation] = $this->consultation();
        $plan = TreatmentPlan::create(['patient_id' => $consultation->patient_id, 'doctor_id' => $doctor->id, 'title' => 'Plan', 'status' => TreatmentPlanStatus::Accepted]);
        $endodontics = $plan->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Endodoncia', 'tooth' => '36', 'unit_price' => 600, 'sessions_planned' => 2]);
        $filling = $plan->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150]);
        $visit = Appointment::factory()->for($doctor)->for($consultation->patient)->at('2026-11-05 11:00')->confirmed()->create(['treatment_plan_item_id' => $endodontics->id]);
        $this->actingAs($doctor->user);

        $work = Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])->viewData('state')['teeth'][36]['work'];

        $this->assertSame(
            [
                ['text' => 'Endodoncia', 'detail' => 'Por hacer · sesión 1 de 2', 'when' => 'Jue. 5 nov. · 11:00 · '.$doctor->name, 'url' => AppointmentResource::getUrl('view', ['record' => $visit]), 'link' => 'Ver cita'],
                ['text' => 'Curación con resina (O)', 'detail' => 'Por hacer · sin cita', 'when' => null, 'url' => AppointmentResource::newUrl(['patient' => $consultation->patient_id, 'plan_item' => $filling->id]), 'link' => 'Agendar'],
            ],
            $work,
        );
    }

    public function test_the_photo_taken_beside_the_3d_mouth_is_kept_with_this_visit(): void
    {
        Storage::fake(ClinicalFileService::DISK);
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->set('photo', UploadedFile::fake()->image('boca.jpg', 1200, 900))
            ->assertHasNoErrors()
            ->assertDispatched('odontogram-photo-saved')
            ->assertNotified('Foto guardada')
            ->assertViewHas('photos', fn (array $photos) => array_column($photos, 'title') === ['Foto de la boca']);

        $photo = ClinicalFile::query()->sole();
        $this->assertSame(
            [ClinicalFileType::Photo, $consultation->id, $consultation->patient_id, 'Foto de la boca', today()->toDateString()],
            [$photo->type, $photo->consultation_id, $photo->patient_id, $photo->title, $photo->taken_at->toDateString()],
        );
        Storage::disk(ClinicalFileService::DISK)->assertExists($photo->path);
    }

    public function test_only_a_jpg_png_or_webp_photo_is_kept(): void
    {
        Storage::fake(ClinicalFileService::DISK);
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(OdontogramChart::class, ['record' => $consultation, 'editable' => true])
            ->set('photo', UploadedFile::fake()->create('informe.pdf', 200, 'application/pdf'))
            ->assertHasErrors(['photo' => 'mimetypes'])
            ->assertSee('La foto tiene que ser JPG, PNG o WEBP.')
            ->assertNotDispatched('odontogram-photo-saved');

        $this->assertSame(0, ClinicalFile::query()->count());
    }

    public function test_who_only_reads_the_history_cannot_add_a_photo(): void
    {
        Storage::fake(ClinicalFileService::DISK);
        [$doctor, $consultation] = $this->consultation();
        $this->actingAs($doctor->user);

        Livewire::test(OdontogramChart::class, ['record' => $consultation->patient])
            ->assertDontSeeHtml('wire:model="photo"')
            ->set('photo', UploadedFile::fake()->image('boca.jpg'))
            ->assertNotDispatched('odontogram-photo-saved');

        $this->assertSame(0, ClinicalFile::query()->count());
    }

    /** @return array{0: Doctor, 1: Consultation} */
    private function consultation(): array
    {
        $doctor = Doctor::factory()->create();
        $consultation = Consultation::factory()->for($doctor)->create();
        app(OdontogramService::class)->forConsultation($consultation);

        return [$doctor, $consultation->fresh()];
    }

    private function condition(string $code): OdontogramCondition
    {
        return OdontogramCondition::where('code', $code)->firstOrFail();
    }
}
