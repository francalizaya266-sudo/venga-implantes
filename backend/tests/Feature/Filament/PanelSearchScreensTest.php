<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Auth\ChoosePassword;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Support\PanelScreens;
use App\Filament\Support\PanelSearch;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Livewire\GlobalSearch;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ctrl + K también lleva a las pantallas del panel: por su nombre o por las palabras con que la gente las busca
 * ("deuda", "feriado", "yape"). Van debajo de los pacientes y cada persona encuentra solo las que puede abrir.
 */
class PanelSearchScreensTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_screen_is_found_by_its_name_or_by_the_words_people_use(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach ([
            'ajustes' => ['Ajustes'],
            'deuda' => ['Saldos pendientes'],
            'feriado' => ['Bloqueos de horario'],
            'precios' => ['Tratamientos'],
            'respaldo' => ['Copias de seguridad'],
            // Con tilde o sin ella, y en cualquier orden.
            'página web' => ['Página web'],
            'espera lista' => ['Lista de espera'],
            'no existe' => [],
        ] as $typed => $screens) {
            $this->assertSame($screens, $this->screens($typed), $typed);
        }

        // Debajo del nombre dice dónde está y para qué sirve, y lleva a la pantalla.
        $settings = $this->found('ajustes')[0];
        $this->assertSame(['Configuración' => 'Datos del consultorio, reservas, avisos, dinero y seguridad'], $settings->details);
        $this->assertSame(Settings::getUrl(), $settings->url);

        $cash = $this->found('caja')[0];
        $this->assertSame(['Menú' => 'Los pagos recibidos, con su constancia'], $cash->details);
        $this->assertSame(PaymentResource::getUrl('index'), $cash->url);

        $this->assertSame(['Arriba, en tu nombre' => 'Tu nombre, tu correo y tu contraseña'], $this->found('mi perfil')[0]->details);
    }

    public function test_the_name_counts_before_the_other_words_and_small_words_do_not_count(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        // "Caja" es primero la pantalla que se llama así; el cierre también se busca con esa palabra.
        $this->assertSame(['Caja', 'Cierre del día'], $this->screens('caja'));
        $this->assertSame(['Cuotas por cobrar', 'Caja', 'Saldos pendientes', 'Dinero en espera'], $this->screens('cobrar'));

        // "de" no busca nada: "cierre de caja" es "cierre" y "caja".
        $this->assertSame(['Cierre del día'], $this->screens('cierre de caja'));
        $this->assertSame([], $this->screens('de la'));

        // Con una sola letra no sale ninguna, y cuando coinciden muchas se quedan las seis primeras, en el orden del menú.
        $this->assertSame([], $this->screens('c'));
        $this->assertSame(['Cambios pedidos', 'Caja', 'Historial de cambios', 'Campañas'], array_slice($this->screens('ca'), 0, 4));
        $this->assertCount(6, $this->screens('ca'));
    }

    public function test_a_tab_of_ajustes_is_found_like_one_more_screen(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->assertSame(['Dinero'], $this->screens('yape'));
        $this->assertSame(['Seguridad', 'Copias de seguridad'], $this->screens('seguridad'));

        $money = $this->found('yape')[0];
        $this->assertSame(['Configuración › Ajustes' => 'Vigencia de los presupuestos, meta del mes y el QR de Yape y Plin'], $money->details);
        $this->assertSame(Settings::getUrl(['tab' => 'dinero::data::tab']), $money->url);
    }

    public function test_every_tab_the_search_offers_exists_in_ajustes(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $tabs = collect(PanelScreens::forCurrentUser())->where('in', 'Configuración › Ajustes');
        $settings = $this->get(Settings::getUrl())->assertOk();

        $this->assertSame(['Agenda y reservas', 'Avisos', 'Dinero', 'Inventario', 'Ayuda', 'Seguridad'], $tabs->pluck('label')->all());

        foreach ($tabs as $tab) {
            parse_str((string) parse_url($tab['url'], PHP_URL_QUERY), $query);

            // La pestaña existe con ese nombre: si se renombra en Ajustes, hay que renombrarla en la lista.
            $settings->assertSee("isTabSelected('".$query['tab']."')", false);
        }
    }

    public function test_each_person_only_finds_the_screens_they_can_open(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $this->assertSame(['Caja', 'Cierre del día'], $this->screens('caja'));

        foreach (['ajustes', 'usuarios', 'copias de seguridad', 'yape', 'configuración'] as $typed) {
            $this->assertSame([], $this->screens($typed), $typed);
        }

        // Un doctor encuentra su parte de Configuración, pero no la caja.
        $this->actingAs(Doctor::factory()->create()->user);

        $this->assertSame(['Tratamientos'], $this->screens('tratamientos'));
        $this->assertSame(['Configuración'], $this->screens('configuración'));
        $this->assertSame([], $this->screens('caja'));
        $this->assertSame([], $this->screens('ajustes'));
    }

    public function test_the_screens_go_below_the_patients(): void
    {
        Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Cajahuanca']);
        $this->actingAs(User::factory()->reception()->create());

        $this->assertSame(['pacientes', 'Pantallas'], app(PanelSearch::class)->getResults('caja')->getCategories()->keys()->all());
    }

    public function test_under_each_result_it_says_where_it_is(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        $results = Livewire::test(GlobalSearch::class)->set('search', 'cobrar')
            ->assertSee(['Acciones', 'Cobrar', 'Pantallas', 'Cuotas por cobrar', 'Saldos pendientes'])
            ->assertSeeHtml('href="'.e(PaymentResource::getUrl('index', ['action' => 'registerPayment'])).'"')
            ->html();

        // La acción dice qué abre y cada pantalla, en qué parte del menú está.
        preg_match_all('/fi-global-search-result-detail-label[^>]*>\s*([^<]+?)\s*</', $results, $labels);
        $this->assertSame(['Abre:', 'Caja:', 'Menú:', 'Caja:'], $labels[1]);
    }

    public function test_every_screen_of_the_panel_is_in_the_list_the_search_reads(): void
    {
        $panel = Filament::getPanel('admin');
        // Elegir la contraseña es un paso de la entrada, no una pantalla a la que se va.
        $screens = array_values(array_diff([...$panel->getPages(), ...$panel->getResources()], [ChoosePassword::class]));

        $this->assertSame([], array_values(array_diff($screens, PanelScreens::listed())), 'Falta en PanelScreens: se agrega con su línea y las palabras con que se la busca.');
        // "Mi perfil" se abre desde el nombre de la persona, arriba: no es una pantalla del menú.
        $this->assertSame([EditProfile::class], array_values(array_diff(PanelScreens::listed(), $screens)));

        // Cada una sale con su nombre, y no hay dos que lleven al mismo lugar.
        $this->actingAs(User::factory()->admin(isDentist: true)->create());
        $found = collect(PanelScreens::forCurrentUser());

        $this->assertSame([], $found->filter(fn (array $screen): bool => blank($screen['label']) || blank($screen['about']))->pluck('url')->all());
        $this->assertSame($found->count(), $found->pluck('url')->unique()->count());
    }

    /** @return list<GlobalSearchResult> */
    private function found(string $query): array
    {
        return collect(app(PanelSearch::class)->getResults($query)->getCategories()->get('Pantallas', []))->values()->all();
    }

    /** @return list<string> */
    private function screens(string $query): array
    {
        return array_map(fn (GlobalSearchResult $result): string => (string) $result->title, $this->found($query));
    }
}
