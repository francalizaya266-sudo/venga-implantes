<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\ClinicSetup;
use App\Filament\Pages\WebSetup;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Doctors\DoctorResource;
use App\Filament\Resources\Doctors\Pages\CreateDoctor;
use App\Filament\Resources\Doctors\Pages\EditDoctor;
use App\Filament\Resources\Doctors\Schemas\DoctorForm;
use App\Filament\Resources\Patients\Pages\CreatePatient;
use App\Filament\Resources\Patients\Pages\EditPatient;
use App\Filament\Resources\TreatmentPackages\Pages\ManageTreatmentPackages;
use App\Filament\Resources\Treatments\Pages\ManageTreatments;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\Constraints\SeeInOrder;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los formularios largos se llenan por partes (auditoría de diciembre de 2026). Seis tenían 14 campos o más en una
 * sola tira: Tratamiento 17, Editar paciente 15, Puesta a punto de la web 15, Nueva campaña 15, Nuevo paquete 14 y
 * Nuevo doctor 14. Ahora lo básico va primero y lo demás en pestañas o en un bloque plegado. Lo obligatorio que
 * quede en otra pestaña no se pierde: al guardar, el panel abre la pestaña del primer error.
 */
class LongFormsInPartsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_treatment_is_filled_in_three_tabs_with_agenda_and_price_first(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $window = Livewire::test(ManageTreatments::class)->mountAction('create');

        $this->assertSame(['Agenda y precio', 'Seguimiento y avisos', 'Página web'], $this->tabs($window->getMountedActionModalHtml()));
        $this->assertThat(
            array_map(e(...), ['Duración de la cita', '¿Quién lo atiende?', 'Precio normal', 'Vuelve a control cada', 'Dónde aparece']),
            new SeeInOrder($window->getMountedActionModalHtml()),
        );
    }

    public function test_editing_a_patient_shows_the_basics_and_keeps_the_extra_data_folded(): void
    {
        $this->actingAs(User::factory()->reception()->create());
        $patient = Patient::factory()->create();

        $page = Livewire::test(EditPatient::class, ['record' => $patient->getKey()])
            ->assertSeeInOrder(['Datos del paciente', 'Datos adicionales', 'Correo, dirección, ocupación, contacto de emergencia, cómo nos encontró y notas.']);

        $this->assertTrue($this->isFolded($page->html(), 'Datos adicionales'));
        // Al registrar ya venía plegado: quien edita ve lo mismo que quien registra.
        $this->assertTrue($this->isFolded(Livewire::test(CreatePatient::class)->html(), 'Datos adicionales'));
    }

    public function test_the_web_setup_keeps_its_checklist_on_top_and_the_rest_in_three_tabs(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $page = Livewire::test(WebSetup::class)
            ->assertSeeInOrder(['Lo que falta para que la web dé confianza', 'Inicio', 'Opiniones en Google', 'Reservar desde Google', 'Cómo llegar y redes']);

        $this->assertSame(['Inicio', 'Google', 'Cómo llegar y redes'], $this->tabs($page->html()));
    }

    public function test_a_campaign_is_filled_in_three_tabs_with_what_is_offered_and_when_first(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $page = Livewire::test(CreateCampaign::class)
            ->assertSeeInOrder(['Nombre', 'Paquete que ofrece', 'Empieza', 'Termina', 'Descuento', 'Código', 'Cupos', 'Imagen', 'Mostrar en la página de inicio']);

        $this->assertSame(['Campaña', 'Descuento y cupos', 'En la web'], $this->tabs($page->html()));
    }

    public function test_a_package_says_how_it_is_paid_in_one_line_and_opens_only_to_change_it(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $window = Livewire::test(ManageTreatmentPackages::class)
            ->mountAction('create')
            ->fillForm(['price' => 1200])
            ->assertMountedActionModalSee(['Cómo se puede pagar', 'Pago único de S/ 1,200.00.']);

        $this->assertTrue($this->isFolded($window->getMountedActionModalHtml(), 'Cómo se puede pagar'));
    }

    public function test_a_doctor_is_filled_in_three_tabs_with_who_they_are_and_how_they_enter_first(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $page = Livewire::test(CreateDoctor::class)
            ->assertSeeInOrder(['Nombre como lo verá el paciente', 'Color en la agenda', 'Crear su acceso', 'Correo para entrar', 'Horario de atención', 'Dónde aparece']);

        $this->assertSame(['Perfil y acceso', 'Horario', 'Página web'], $this->tabs($page->html()));
        $this->assertSame(
            ['Perfil y acceso', 'Horario', 'Página web'],
            $this->tabs(Livewire::test(EditDoctor::class, ['record' => Doctor::factory()->create()->getKey()])->html()),
        );
    }

    public function test_the_checklists_open_the_doctor_on_the_tab_of_what_is_missing(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $doctor = Doctor::factory()->create(['photo_path' => null]);

        $this->get(ClinicSetup::getUrl())
            ->assertOk()
            ->assertSee(DoctorResource::getUrl('edit', ['record' => $doctor, 'tab' => DoctorForm::SCHEDULE_TAB]), false);

        $this->get(WebSetup::getUrl())
            ->assertOk()
            ->assertSee(DoctorResource::getUrl('edit', ['record' => $doctor, 'tab' => DoctorForm::WEB_TAB]), false);
    }

    public function test_a_link_to_a_part_inside_a_tab_goes_down_to_it_once_the_tab_is_open(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(WebSetup::getUrl(['tab' => WebSetup::GOOGLE_TAB]))
            ->assertOk()
            ->assertSee('js/anchors.js');

        $script = (string) file_get_contents(public_path('js/anchors.js'));

        // Se espera a que la parte se vea (su pestaña ya abierta) y recién ahí se baja hasta ella.
        $this->assertStringContainsString('target.offsetParent !== null', $script);
        $this->assertStringContainsString('scrollIntoView', $script);
    }

    /**
     * Los nombres de las pestañas de un formulario, en el orden en que salen.
     *
     * @return list<string>
     */
    private function tabs(string $html): array
    {
        preg_match_all('/<span class="fi-tabs-item-label">\s*(.*?)\s*<\/span>/s', $html, $found);

        return array_map(fn (string $label): string => html_entity_decode($label), $found[1]);
    }

    /** Si el bloque con ese título sale plegado: lo dice su botón de abrir y cerrar. */
    private function isFolded(string $html, string $heading): bool
    {
        $found = preg_match('/class="fi-section-header-heading"[^>]*>\s*'.preg_quote(e($heading), '/').'\s*<(?:(?!fi-section-header-heading).)*?aria-expanded="(true|false)"/s', $html, $state);

        $this->assertSame(1, $found, "No se encontró el bloque «{$heading}» con su botón de plegar.");

        return $state[1] === 'false';
    }
}
