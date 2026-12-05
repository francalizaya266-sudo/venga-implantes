<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Settings;
use App\Filament\Support\HelpGuide;
use App\Livewire\PanelHelp;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelHelpTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_question_mark_above_opens_the_help_and_its_content_comes_only_when_opened(): void
    {
        $this->actingAs(User::factory()->reception()->create());

        // En cada pantalla viaja solo el botón y la ventana vacía: lo de adentro se arma al abrirla.
        $this->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee(['help-trigger', 'Para recepción'])
            ->assertDontSee('Preguntas rápidas');

        Livewire::test(PanelHelp::class)
            ->assertSee('aria-busy="true"', false)
            ->call('load')
            ->assertSeeHtmlInOrder(['Ayuda', 'Para recepción', 'Tu video todavía no está cargado.', 'Preguntas rápidas', '¿Cómo agendo una cita?', '¿Cómo muevo una cita?', '¿Cómo marco que llegó?', '¿Cómo cobro?', '¿Cómo le escribo por WhatsApp?', '¿Cómo cierro la caja?', 'Tu primera semana'])
            ->assertSeeHtml('<b class="help-btn">Cobrar</b>')
            ->assertDontSee(['¿Cómo marco el odontograma?', '¿Cómo agrego a alguien del equipo?', 'Cargar los videos']);
    }

    public function test_the_doctor_gets_the_questions_of_the_visit_and_not_those_of_the_cash_desk(): void
    {
        $this->actingAs(User::factory()->doctor()->create());

        Livewire::test(PanelHelp::class)
            ->call('load')
            ->assertSeeHtmlInOrder(['Para el doctor', '¿Cómo empiezo la atención?', '¿Cómo marco el odontograma?', '¿Cómo hago el presupuesto?', '¿Cómo le explico su tratamiento?', '¿Cómo hago la receta?', '¿Cómo termino la atención?'])
            ->assertDontSee(['¿Cómo cobro?', '¿Cómo cierro la caja?']);
    }

    public function test_the_administrator_sees_its_own_questions_first_and_those_of_each_job_it_also_does(): void
    {
        $dentist = HelpGuide::for(User::factory()->admin(isDentist: true)->create());
        $manager = HelpGuide::for(User::factory()->admin()->create());

        $this->assertSame(['Administración', 'Atención', 'Recepción'], array_column($dentist['groups'], 'title'));
        $this->assertSame(['Administración', 'Recepción'], array_column($manager['groups'], 'title'));
        $this->assertSame('Para administración', $manager['for']);
        $this->assertSame(Settings::getUrl(['tab' => Settings::HELP_TAB]), $manager['settingsUrl']);
        $this->assertSame('Completa la Puesta a punto del consultorio, en Configuración: lo que falta sale ahí con su enlace.', $manager['firstWeek'][1]);
    }

    public function test_without_its_video_the_help_says_so_and_points_the_first_week_to_the_quick_questions(): void
    {
        $help = HelpGuide::for(User::factory()->reception()->create());

        $this->assertNull($help['videos']['reception']['player']);
        $this->assertNull($help['settingsUrl']);
        $this->assertCount(5, $help['firstWeek']);
        $this->assertSame('Lee las preguntas rápidas de aquí arriba: es lo que más vas a hacer.', $help['firstWeek'][0]);
        $this->assertSame([null], array_unique(array_column($help['groups'][0]['answers'], 'cue')));
    }

    public function test_with_a_youtube_link_each_answer_jumps_to_its_part_of_the_video(): void
    {
        Setting::set('help.video_reception', 'https://www.youtube.com/watch?v=Ab1_Cd2-Ef3&t=4s');
        Setting::set('help.video_patient', 'https://drive.google.com/file/d/1AbCdEf/view?usp=sharing');

        $help = HelpGuide::for(User::factory()->reception()->create());
        $charge = collect($help['groups'][0]['answers'])->firstWhere('question', '¿Cómo cobro?');

        $this->assertSame(['kind' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/Ab1_Cd2-Ef3', 'seekable' => true], $help['videos']['reception']['player']);
        $this->assertSame(['video' => 'reception', 'at' => 433, 'cue' => 'Verlo en el video · 7:13'], array_intersect_key($charge, array_flip(['video', 'at', 'cue'])));
        $this->assertSame(['at' => 433, 'time' => '7:13', 'title' => 'Cobrar'], $help['videos']['reception']['chapters'][5]);
        $this->assertSame('19 min', $help['videos']['reception']['length']);
        $this->assertSame('Mira tu video completo (19 min). Después vuelve aquí a la parte que necesites.', $help['firstWeek'][0]);
        $this->assertSame(['reception', 'doctor', 'admin', 'patient'], array_keys($help['videos']));
        $this->assertSame('drive', $help['videos']['patient']['player']['kind'] ?? null);
    }

    public function test_a_video_that_cannot_jump_to_a_part_says_from_which_minute_to_watch(): void
    {
        Setting::set('help.video_doctor', 'https://drive.google.com/open?id=1AbCdEf');

        $help = HelpGuide::for(User::factory()->doctor()->create());
        $cues = array_column($help['groups'][0]['answers'], 'cue', 'question');

        $this->assertSame('Verlo en el video, desde el minuto 5:10', $cues['¿Cómo marco el odontograma?']);
        // "Mostrar al paciente" es nuevo: el video no lo tiene, así que esa respuesta no lleva a ningún minuto.
        $this->assertArrayHasKey('¿Cómo le explico su tratamiento?', $cues);
        $this->assertNull($cues['¿Cómo le explico su tratamiento?']);
    }

    /**
     * @param  array{kind: string, src: string, seekable: bool}|null  $player
     */
    #[DataProvider('pastedLinks')]
    public function test_each_pasted_link_becomes_the_right_player(?string $link, ?array $player): void
    {
        $this->assertSame($player, HelpGuide::player($link));
    }

    /** @return array<string, array{?string, array{kind: string, src: string, seekable: bool}|null}> */
    public static function pastedLinks(): array
    {
        $youtube = ['kind' => 'youtube', 'src' => 'https://www.youtube-nocookie.com/embed/Ab1_Cd2-Ef3', 'seekable' => true];
        $drive = ['kind' => 'drive', 'src' => 'https://drive.google.com/file/d/1AbCdEf/preview', 'seekable' => false];

        return [
            'YouTube para compartir' => ['https://youtu.be/Ab1_Cd2-Ef3?si=xYz', $youtube],
            'YouTube desde la barra' => ['https://www.youtube.com/watch?v=Ab1_Cd2-Ef3', $youtube],
            'YouTube con la lista antes' => ['https://youtube.com/watch?list=PL1&v=Ab1_Cd2-Ef3', $youtube],
            'YouTube del celular' => ['https://m.youtube.com/watch?v=Ab1_Cd2-Ef3', $youtube],
            'YouTube corto' => ['https://www.youtube.com/shorts/Ab1_Cd2-Ef3', $youtube],
            'Drive para compartir' => ['https://drive.google.com/file/d/1AbCdEf/view?usp=sharing', $drive],
            'Drive antiguo' => ['https://drive.google.com/open?id=1AbCdEf', $drive],
            'un archivo de video' => ['https://consultorio.test/videos/1-recepcion.mp4', ['kind' => 'file', 'src' => 'https://consultorio.test/videos/1-recepcion.mp4', 'seekable' => true]],
            'otra página' => ['https://vimeo.com/123456', ['kind' => 'link', 'src' => 'https://vimeo.com/123456', 'seekable' => false]],
            'código en vez de un enlace' => ['javascript:alert(1)', null],
            'sin la dirección' => ['https://', null],
            'otro tipo de dirección' => ['ftp://consultorio.test/video.mp4', null],
            'vacío' => ['', null],
            'nada' => [null, null],
        ];
    }

    public function test_the_administrator_pastes_the_links_in_settings_and_the_help_shows_them_right_away(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Settings::class)
            ->fillForm(['help' => ['video_admin' => 'no es un enlace']])
            ->call('save')
            ->assertHasFormErrors(['help.video_admin' => 'url']);

        $this->assertNull(Setting::get('help.video_admin'));

        $help = Livewire::test(PanelHelp::class)->call('load')->assertSee(['Tu video todavía no está cargado.', 'Cargar los videos']);

        Livewire::test(Settings::class)
            ->fillForm(['help' => ['video_admin' => 'https://youtu.be/Ab1_Cd2-Ef3']])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertDispatched(PanelHelp::CHANGED);

        $this->assertSame('https://youtu.be/Ab1_Cd2-Ef3', Setting::get('help.video_admin'));

        $help->dispatch(PanelHelp::CHANGED)
            ->assertDontSee('Tu video todavía no está cargado.')
            ->assertSee('Manual de administración')
            ->assertSee('12 min · 10 partes');
    }
}
