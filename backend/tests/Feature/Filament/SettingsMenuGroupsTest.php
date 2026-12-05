<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Settings;
use App\Filament\Pages\SettingsHub;
use App\Filament\Resources\ConsentTemplates\ConsentTemplateResource;
use App\Filament\Resources\ConsentTemplates\Pages\ManageConsentTemplates;
use App\Filament\Resources\Doctors\DoctorResource;
use App\Filament\Resources\MessageTemplates\MessageTemplateResource;
use App\Filament\Resources\TextSnippets\TextSnippetResource;
use App\Filament\Resources\Treatments\TreatmentResource;
use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\ConsentTemplate;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * "Configuración" abre una pantalla con sus opciones en tarjetas, en cuatro grupos con nombre, y el menú se queda con
 * sus nueve entradas. Los textos repartidos en varias pantallas se enlazan entre sí.
 */
class SettingsMenuGroupsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_configuracion_opens_as_cards_in_four_named_groups(): void
    {
        // Cualquier administrador ve las copias de seguridad, aunque no atienda pacientes (descargarlas es otra cosa).
        $this->actingAs(User::factory()->admin(isDentist: false)->create());

        // La puesta a punto del consultorio va primera, como la de la web en "Página web".
        $this->assertSame([
            'Consultorio: Puesta a punto del consultorio',
            'Consultorio: Ajustes',
            'Consultorio: Copias de seguridad',
            'Consultorio: Historial de cambios',
            'Catálogo: Tratamientos',
            'Catálogo: Paquetes',
            'Equipo: Doctores',
            'Equipo: Usuarios',
            'Textos: Opciones rápidas',
            'Textos: Textos de consentimiento',
        ], $this->settingsCards($page = $this->get(SettingsHub::getUrl())->assertOk()));

        // Cada tarjeta lleva a su pantalla y dice para qué sirve.
        $page->assertSee([
            'href="'.e(Settings::getUrl()).'" class="hub-card"',
            'href="'.e(TreatmentResource::getUrl('index')).'" class="hub-card"',
            'href="'.e(UserResource::getUrl('index')).'" class="hub-card"',
        ], false)->assertSee(['Quién entra al panel y qué puede hacer', 'Quién cambió qué y cuándo']);
    }

    public function test_a_doctor_sees_their_part_of_configuracion_under_the_same_groups(): void
    {
        $this->actingAs(Doctor::factory()->create()->user);

        $this->assertSame([
            'Catálogo: Tratamientos',
            'Catálogo: Paquetes',
            'Textos: Opciones rápidas',
            'Textos: Textos de consentimiento',
        ], $this->settingsCards($this->get(SettingsHub::getUrl())->assertOk()));
    }

    public function test_reception_does_not_open_configuracion(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $this->get(SettingsHub::getUrl())->assertForbidden();
    }

    public function test_inside_configuracion_the_menu_keeps_its_nine_entries_and_marks_configuracion(): void
    {
        $doctor = Doctor::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        // Las opciones de Configuración ya no se despliegan en el menú: con las diez abiertas, Hoy y Agenda quedaban fuera de vista.
        foreach ([SettingsHub::getUrl(), Settings::getUrl(), TreatmentResource::getUrl('index'), DoctorResource::getUrl('edit', ['record' => $doctor])] as $screen) {
            $page = $this->get($screen)->assertOk();

            $this->assertSame(['Hoy', 'Agenda', 'Pacientes', 'Caja', 'Inventario', 'Avisos', 'Reportes', 'Configuración', 'Página web'], $this->menu($page), $screen);
            $this->assertSame(['Configuración'], $this->markedInTheMenu($page), $screen);
        }
    }

    public function test_each_screen_of_configuracion_says_where_it_comes_from_and_keeps_its_address(): void
    {
        $doctor = Doctor::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        // Arriba del título, el enlace para volver a las tarjetas: las demás opciones ya no están en el menú.
        $this->assertSame(['Configuración', 'Ajustes'], $this->trail($this->get(Settings::getUrl())->assertOk()->assertSee('href="'.e(SettingsHub::getUrl()).'"', false)));
        $this->assertSame(['Configuración', 'Tratamientos'], $this->trail($this->get(TreatmentResource::getUrl('index'))->assertOk()));
        $this->assertSame(['Configuración', 'Doctores'], $this->trail($this->get(DoctorResource::getUrl('index'))->assertOk()));
        $this->assertSame(['Configuración', 'Doctores', $doctor->name, 'Editar'], $this->trail($this->get(DoctorResource::getUrl('edit', ['record' => $doctor]))->assertOk()));

        // Las direcciones de siempre: quien tenía una guardada o un enlace en un aviso sigue llegando.
        $this->assertSame('/panel/ajustes', parse_url(Settings::getUrl(), PHP_URL_PATH));
        $this->assertSame('/panel/tratamientos', parse_url(TreatmentResource::getUrl('index'), PHP_URL_PATH));
        $this->assertSame('/panel/doctores/'.$doctor->getKey().'/editar', parse_url(DoctorResource::getUrl('edit', ['record' => $doctor]), PHP_URL_PATH));
    }

    public function test_each_page_of_texts_says_where_the_other_texts_are(): void
    {
        $messages = MessageTemplateResource::getUrl('index');
        $snippets = TextSnippetResource::getUrl('index');
        $consents = ConsentTemplateResource::getUrl('index');
        $treatments = TreatmentResource::getUrl('index');
        $link = fn (string $url, string $text): string => '<a href="'.e($url).'">'.e($text).'</a>';
        $this->actingAs(User::factory()->admin()->create());

        // Cada pantalla enlaza a las otras tres, no a sí misma.
        $this->get($messages)->assertOk()
            ->assertSee('Otros textos: '.$link($snippets, 'Opciones rápidas de la historia').' · '.$link($consents, 'Textos de consentimiento').' · '.$link($treatments, 'Indicaciones antes y después de cada tratamiento').'.', escape: false);
        $this->get($snippets)->assertOk()
            ->assertSee('Otros textos: '.$link($messages, 'Textos de los avisos').' · '.$link($consents, 'Textos de consentimiento').' · '.$link($treatments, 'Indicaciones antes y después de cada tratamiento').'.', escape: false);
        $this->get($consents)->assertOk()
            ->assertSee('Otros textos: '.$link($messages, 'Textos de los avisos').' · '.$link($snippets, 'Opciones rápidas de la historia').' · '.$link($treatments, 'Indicaciones antes y después de cada tratamiento').'.', escape: false);

        // A quien no puede abrir una de esas pantallas no se le ofrece el enlace.
        $this->actingAs(Doctor::factory()->create()->user);

        $this->get($snippets)->assertOk()
            ->assertSee('Otros textos: '.$link($consents, 'Textos de consentimiento').' · '.$link($treatments, 'Indicaciones antes y después de cada tratamiento').'.', escape: false)
            ->assertDontSee('Textos de los avisos');
    }

    public function test_the_lists_of_configuracion_show_twenty_five_rows_before_turning_the_page(): void
    {
        $people = User::factory()->count(12)->create();
        $texts = collect(range(1, 26))->map(fn (int $number) => ConsentTemplate::create(['name' => sprintf('Texto %02d', $number), 'body' => '...']));
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(ManageUsers::class)->assertCanSeeTableRecords($people);

        // Los textos de consentimiento no tenían páginas: ahora, como las demás listas, 25 por página.
        Livewire::test(ManageConsentTemplates::class)
            ->assertCanSeeTableRecords($texts->take(25))
            ->assertCanNotSeeTableRecords($texts->skip(25));
    }

    /**
     * Las tarjetas de Configuración tal como salen en su pantalla, con su grupo: "Catálogo: Tratamientos".
     *
     * @return list<string>
     */
    private function settingsCards(TestResponse $page): array
    {
        preg_match_all('/hub-group-title">\s*(.*?)\s*<\/h2>|hub-card-text">\s*<strong>(.*?)<\/strong>/s', $page->getContent(), $found, PREG_SET_ORDER);
        $cards = [];
        $group = '';

        foreach ($found as $piece) {
            if (($piece[2] ?? '') === '') {
                $group = html_entity_decode($piece[1]);

                continue;
            }

            $cards[] = $group.': '.html_entity_decode($piece[2]);
        }

        return $cards;
    }

    /**
     * Las entradas del menú, en orden.
     *
     * @return list<string>
     */
    private function menu(TestResponse $page): array
    {
        preg_match_all('/fi-sidebar-item-label[^>]*>\s*(.*?)\s*<\/span>/s', $page->getContent(), $labels);

        return array_map(fn (string $label): string => html_entity_decode(trim(strip_tags($label))), $labels[1]);
    }

    /**
     * Las entradas del menú que salen marcadas como "aquí estás".
     *
     * @return list<string>
     */
    private function markedInTheMenu(TestResponse $page): array
    {
        preg_match_all('/<li[^>]*class="[^"]*fi-active[^"]*fi-sidebar-item[^"]*"[^>]*>.*?fi-sidebar-item-label[^>]*>\s*(.*?)\s*<\/span>/s', $page->getContent(), $labels);

        return array_map(fn (string $label): string => html_entity_decode(trim(strip_tags($label))), $labels[1]);
    }

    /**
     * La ruta que va arriba del título: "Configuración › Ajustes".
     *
     * @return list<string>
     */
    private function trail(TestResponse $page): array
    {
        preg_match_all('/fi-breadcrumbs-item-label[^>]*>\s*(.*?)\s*<\/(?:a|span)>/s', $page->getContent(), $labels);

        return array_map(fn (string $label): string => html_entity_decode(trim(strip_tags($label))), $labels[1]);
    }
}
