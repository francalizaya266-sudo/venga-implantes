<?php

namespace Tests\Feature\Filament;

use App\Enums\Dentition;
use App\Enums\ToothState;
use App\Enums\TreatmentPlanStatus;
use App\Filament\Resources\Consultations\ConsultationResource;
use App\Filament\Resources\Patients\Pages\ViewClinicalRecord;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Doctor;
use App\Models\OdontogramCondition;
use App\Models\Patient;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\Clinical\ConsultationService;
use App\Services\Clinical\Mouth3d;
use App\Services\Clinical\OdontogramService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

class Mouth3dTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    private Doctor $doctor;

    private Patient $patient;

    private Consultation $consultation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CatalogSeeder::class);
        $this->freezeMonday();
        $this->doctor = $this->doctorOffering(Treatment::factory()->create(['name' => 'Implante']));
        $this->patient = Patient::factory()->create(['first_name' => 'Víctor', 'last_name' => 'Condori']);
        $this->consultation = app(ConsultationService::class)->startWithoutAppointment($this->patient, $this->doctor->user);
    }

    public function test_the_doctor_opens_the_mouth_in_3d_from_the_clinical_record_and_from_what_the_patient_sees(): void
    {
        $this->mark('caries', ToothState::Bad, 36, 'O');
        $url = Mouth3d::url($this->patient);
        $this->actingAs($this->doctor->user);

        // Desde la historia clínica, en otra pestaña.
        Livewire::test(ViewClinicalRecord::class, ['record' => $this->patient->getRouteKey()])
            ->assertActionVisible('mouth3d')
            ->assertActionHasUrl('mouth3d', $url)
            ->assertActionShouldOpenUrlInNewTab('mouth3d');

        // Y desde "Mostrar al paciente", junto a su odontograma.
        $this->get(ConsultationResource::presentUrl($this->consultation))
            ->assertOk()
            ->assertSeeInOrder(['Su boca hoy', 'href="'.e($url).'"', 'Verla en 3D'], false);

        // La página: el modelo en 3D con la boca del paciente y, si el equipo no puede mostrarlo, la lista al costado.
        $this->get($url)
            ->assertOk()
            ->assertSeeInOrder([$this->patient->short_name, 'Su boca en 3D', 'id="scene"', '36', 'Muela de abajo, lado izquierdo'], false)
            ->assertSee(['js/mouth-3d.js', 'js/vendor/three-r187.module.min.js'], false)
            ->assertViewHas('openImplant', false);

        // Lo ve quien ve lo clínico: recepción no.
        $this->actingAs(User::factory()->reception()->create())->get($url)->assertForbidden();
    }

    public function test_without_an_odontogram_there_is_no_mouth_to_show(): void
    {
        $patient = Patient::factory()->create();
        $this->actingAs(User::factory()->admin(isDentist: true)->create());

        Livewire::test(ViewClinicalRecord::class, ['record' => $patient->getRouteKey()])
            ->assertActionHidden('mouth3d');
    }

    public function test_each_tooth_says_what_it_has_in_the_patients_words(): void
    {
        $this->mark('caries', ToothState::Bad, 36, 'O');
        $this->mark('corona', ToothState::Good, 26);
        $this->mark('ausente', ToothState::Good, 46);
        $this->mark('protesis_fija', ToothState::Good, 13, toTooth: 15);

        $mouth = app(Mouth3d::class)->for($this->patient);
        $teeth = collect($mouth['teeth'])->keyBy('n');

        $this->assertSame(['permanent', true, 32], [$mouth['dentition'], $mouth['hasOdontogram'], $teeth->count()]);
        // Por tratar: qué es, qué pasa si se deja y qué haremos, con la cara marcada para pintarla.
        $this->assertSame(['O' => 'bad'], $teeth[36]['surfaces']);
        $this->assertSame('Muela de abajo, lado izquierdo', $teeth[36]['place']);
        $this->assertSame('Una caries en este diente.', $teeth[36]['findings'][0]['what']);
        $this->assertStringStartsWith('Avanza hacia adentro', $teeth[36]['findings'][0]['risk']);
        // Lo tratado, en pocas palabras; la que falta, marcada para dibujar su lugar vacío.
        $this->assertSame(['Una corona (funda) en buen estado.'], $teeth[26]['treated']);
        $this->assertSame([true, []], [$teeth[46]['missing'], $teeth[46]['findings']]);
        $this->assertSame([false, [], []], [$teeth[11]['missing'], $teeth[11]['findings'], $teeth[11]['treated']]);
        // Un puente se dibuja sobre las piezas que cubre y cuenta en cada una.
        $this->assertCount(1, $mouth['spans']);
        $this->assertSame(['protesis_fija', 'good'], [$mouth['spans'][0]['code'], $mouth['spans'][0]['state']]);
        $this->assertEqualsCanonicalizing([13, 14, 15], $mouth['spans'][0]['teeth']);
        $this->assertSame(['Un puente en buen estado.'], $teeth[14]['treated']);
        // Sin plan de implante, la pieza que falta es donde se explica cómo se repone; la muela del juicio no.
        $this->assertSame([46, null, false], [$mouth['implant']['tooth'], $mouth['implant']['current'], $mouth['implant']['done']]);
    }

    public function test_each_tooth_says_when_its_next_appointment_is_and_what_it_is_for(): void
    {
        $this->mark('caries', ToothState::Bad, 36, 'O');
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'title' => 'Plan', 'status' => TreatmentPlanStatus::Accepted]);
        $endodontics = $plan->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Endodoncia', 'tooth' => '36', 'unit_price' => 600]);
        $filling = $plan->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Curación con resina', 'tooth' => '36', 'surfaces' => 'O', 'unit_price' => 150]);
        $plan->items()->create(['treatment_id' => Treatment::factory()->create()->id, 'description' => 'Corona', 'tooth' => '26', 'unit_price' => 900]);
        $visit = Appointment::factory()->for($this->doctor)->for($this->patient)->confirmed();
        $visit->at('2026-11-10 09:00')->create(['treatment_plan_item_id' => $filling->id]);
        $visit->at('2026-11-03 11:00')->create(['treatment_plan_item_id' => $endodontics->id]);

        $teeth = collect(app(Mouth3d::class)->for($this->patient)['teeth'])->keyBy('n');

        // De las dos citas de la 36, la más cercana, dicha como en sus mensajes y con lo que se le hace.
        $this->assertSame(['when' => "Mañana, martes 3 de noviembre, 11:00\u{00A0}a.\u{00A0}m.", 'what' => 'Endodoncia'], $teeth[36]['appointment']);
        $this->assertNull($teeth[26]['appointment']);
    }

    public function test_each_marked_surface_and_crown_is_drawn_as_what_it_is(): void
    {
        $this->mark('caries', ToothState::Bad, 36, 'O', abbreviation: 'CD');
        $this->mark('restauracion', ToothState::Good, 36, 'M', abbreviation: 'AM');
        $this->mark('restauracion', ToothState::Good, 46, 'O', abbreviation: 'R');
        $this->mark('restauracion', ToothState::Bad, 46, 'D', abbreviation: 'IM');
        $this->mark('sellante', ToothState::Good, 47, 'O', abbreviation: 'S');
        $this->mark('restauracion_temporal', ToothState::Bad, 45, 'O');
        $this->mark('defecto_esmalte', ToothState::Bad, 11, 'V', abbreviation: 'HP');
        $this->mark('corona', ToothState::Good, 26, abbreviation: 'CM');
        $this->mark('corona', ToothState::Good, 16, abbreviation: 'CMC');
        $this->mark('corona', ToothState::Good, 17);
        $this->mark('corona_temporal', ToothState::Bad, 27, abbreviation: 'CT');

        $teeth = collect(app(Mouth3d::class)->for($this->patient)['teeth'])->keyBy('n');

        // La caries se pinta como caries; la amalgama y la incrustación metálica, grises; la resina, del color del diente.
        $this->assertSame(['O' => 'caries', 'M' => 'amalgam'], $teeth[36]['looks']);
        $this->assertSame(['O' => 'resin', 'D' => 'amalgam'], $teeth[46]['looks']);
        $this->assertSame([['O' => 'sealant'], ['O' => 'temporary'], ['V' => 'defect']], [$teeth[47]['looks'], $teeth[45]['looks'], $teeth[11]['looks']]);
        // La corona de metal se ve de metal; la de porcelana (o sin sigla), de porcelana; la temporal, como temporal.
        $this->assertSame(['metal', 'ceramic', 'ceramic', 'temporary'], [$teeth[26]['crown'], $teeth[16]['crown'], $teeth[17]['crown'], $teeth[27]['crown']]);
        // Sin nada marcado, nada que pintar.
        $this->assertSame([[], null], [$teeth[21]['looks'], $teeth[21]['crown']]);
    }

    public function test_in_mixed_dentition_each_place_shows_the_tooth_that_has_something_written(): void
    {
        $this->consultation->odontogram->update(['dentition' => Dentition::Mixed]);
        $this->mark('caries', ToothState::Bad, 51, 'V');
        $this->mark('caries', ToothState::Bad, 14, 'O');
        $this->mark('caries', ToothState::Bad, 17, 'O');

        $shown = array_column(app(Mouth3d::class)->for($this->patient)['teeth'], 'n');

        // Incisivos y primer molar de adulto; canino y muelas de leche, salvo que solo la otra tenga algo anotado.
        $this->assertContains(21, $shown);
        $this->assertContains(53, $shown);
        $this->assertContains(16, $shown);
        $this->assertContains(51, $shown);
        $this->assertNotContains(11, $shown);
        $this->assertContains(14, $shown);
        $this->assertNotContains(54, $shown);
        // Los segundos y terceros molares, solo si tienen algo anotado.
        $this->assertContains(17, $shown);
        $this->assertNotContains(27, $shown);
        $this->assertNotContains(18, $shown);
        $this->assertCount(count(array_unique($shown)), $shown);
    }

    public function test_the_implant_in_treatment_opens_at_its_tooth_and_in_the_step_it_is_in(): void
    {
        $item = $this->implantPlanItem(sessionsDone: 1);
        $url = Mouth3d::url($this->patient, 36);
        $this->actingAs($this->doctor->user);

        // Colocado el implante, el hueso lo está abrazando: ahí está el paciente.
        $this->assertSame(
            [36, false, 3, false, 'Usted está aquí'],
            array_values(array_intersect_key(app(Mouth3d::class)->for($this->patient)['implant'], array_flip(['tooth', 'upper', 'current', 'done', 'badge']))),
        );

        // Desde su paso a paso en "Mostrar al paciente", se abre en su implante.
        $this->get(ConsultationResource::presentUrl($this->consultation))
            ->assertOk()
            ->assertSeeInOrder(['Su tratamiento, paso a paso', 'Implante', 'Paso 3 de 6', 'href="'.e($url).'"', 'Ver su implante en 3D'], false);

        $this->get($url)->assertOk()->assertViewHas('openImplant', true);

        // Terminado, se ve con todos sus pasos hechos.
        $item->update(['sessions_done' => 3, 'status' => 'done']);

        $this->assertSame([6, true], array_values(array_intersect_key(app(Mouth3d::class)->for($this->patient)['implant'], array_flip(['current', 'done']))));
    }

    public function test_an_odd_tooth_number_in_the_link_is_ignored(): void
    {
        $this->implantPlanItem(sessionsDone: 0);
        $this->actingAs($this->doctor->user);

        $this->get(Mouth3d::url($this->patient).'?implante=99')
            ->assertOk()
            ->assertViewHas('openImplant', false)
            ->assertViewHas('mouth', fn (array $mouth) => $mouth['implant']['tooth'] === 36 && $mouth['implant']['badge'] === 'Lo que sigue');
    }

    private function mark(string $code, ToothState $state, int $tooth, ?string $surface = null, ?int $toTooth = null, ?string $abbreviation = null): void
    {
        app(OdontogramService::class)->toggle($this->consultation->odontogram, OdontogramCondition::where('code', $code)->firstOrFail(), $state, $tooth, $surface, $toTooth, $abbreviation);
    }

    private function implantPlanItem(int $sessionsDone): TreatmentPlanItem
    {
        $implant = Treatment::where('name', 'Implante')->firstOrFail();
        $plan = TreatmentPlan::create(['patient_id' => $this->patient->id, 'doctor_id' => $this->doctor->id, 'title' => 'Implante en 36', 'status' => TreatmentPlanStatus::Accepted, 'accepted_at' => '2026-08-03 09:00']);

        return $plan->items()->create(['treatment_id' => $implant->id, 'description' => 'Implante', 'tooth' => '36', 'unit_price' => 3600, 'sessions_planned' => 3, 'sessions_done' => $sessionsDone, 'accepted_at' => '2026-08-03 09:00']);
    }
}
