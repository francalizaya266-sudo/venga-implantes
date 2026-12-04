<?php

namespace Tests\Feature\Http\Controllers\Api\V1\Account;

use App\Filament\Pages\SurveyReport;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SatisfactionSurvey;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAgenda;
use Tests\TestCase;

/**
 * El enlace de la encuesta de una pregunta que llega por WhatsApp. Abrirlo no responde nada (la vista previa de
 * WhatsApp también lo abre): la nota se guarda al tocarla, y una de 6 o menos le avisa a quien administra.
 */
class SurveyControllerTest extends TestCase
{
    use CreatesAgenda, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeMonday();
    }

    /** Rosa se atendió el sábado con la Dra. Torres; la encuesta le llegó el lunes. */
    private function survey(): SatisfactionSurvey
    {
        return SatisfactionSurvey::factory()
            ->for(Patient::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Quispe Mamani']))
            ->for(Doctor::factory()->create(['name' => 'Dra. Ana Torres']))
            ->create(['visited_on' => '2026-10-31']);
    }

    public function test_opening_the_link_asks_the_question_without_answering_anything(): void
    {
        $survey = $this->survey();

        $response = $this->getJson(route('api.v1.surveys.show', $survey->token));

        $response->assertOk()
            ->assertJsonPath('data', [
                'kind' => 'survey',
                'visit' => 'Sobre la atención de Rosa del sábado 31 de octubre con Dra. Ana Torres.',
                'score' => null,
                'comment' => null,
            ])
            ->assertJsonPath('meta.noindex', true);
        $this->assertNull($survey->fresh()->score);
        $this->assertNull($survey->fresh()->answered_at);
    }

    public function test_touching_a_score_saves_it_and_another_one_replaces_it_without_losing_the_comment(): void
    {
        $owner = User::factory()->admin()->create();
        $survey = $this->survey();
        $url = route('api.v1.surveys.answer', $survey->token);

        $this->postJson($url, ['score' => 9])->assertOk()->assertExactJson(['message' => '¡Gracias por tu respuesta!']);
        $this->postJson($url, ['score' => 8, 'comment' => '  Más horarios en la tarde  '])
            ->assertOk()
            ->assertExactJson(['message' => 'Gracias, recibimos tu comentario.']);
        $this->travel(2)->hours();
        // Al tocar otro número, el comentario no viaja: el que dejó se queda.
        $this->postJson($url, ['score' => 10])->assertOk();

        $survey->refresh();
        $this->assertSame(10, $survey->score);
        $this->assertSame('Más horarios en la tarde', $survey->comment);
        // Cuenta cuándo respondió la primera vez.
        $this->assertSame('2026-11-02 08:00', $survey->answered_at->format('Y-m-d H:i'));
        // Una buena nota no llega a la campana.
        $this->assertSame(0, $owner->notifications()->count());
    }

    public function test_a_low_score_reaches_the_bell_of_whoever_runs_the_clinic_once(): void
    {
        $owner = User::factory()->admin()->create();
        $former = User::factory()->admin()->create(['is_active' => false]);
        $reception = User::factory()->reception()->create();
        $url = route('api.v1.surveys.answer', $this->survey()->token);

        $this->postJson($url, ['score' => 3, 'comment' => 'Me dolió y nadie me explicó qué me hicieron.'])
            ->assertOk()
            ->assertExactJson(['message' => 'Gracias por contarnos. Te vamos a llamar para saber qué pasó.']);
        // Si cambia a otra nota baja, no se avisa de nuevo.
        $this->postJson($url, ['score' => 2])->assertOk();

        $alert = $owner->notifications()->sole()->data;
        $this->assertSame('Nota baja: Rosa Quispe Mamani puso 3 de 10', $alert['title']);
        $this->assertSame('Por su atención del sábado 31 de octubre con Dra. Ana Torres. Llama para saber qué pasó. Escribió: «Me dolió y nadie me explicó qué me hicieron.»', $alert['body']);
        $this->assertSame(['Ver la encuesta', SurveyReport::getUrl()], [$alert['actions'][0]['label'], $alert['actions'][0]['url']]);
        $this->assertSame(0, $former->notifications()->count());
        $this->assertSame(0, $reception->notifications()->count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function notAScore(): array
    {
        return [
            'sin nota' => [[]],
            'más de 10' => [['score' => 11]],
            'menos de 0' => [['score' => -1]],
            'en letras' => [['score' => 'diez']],
        ];
    }

    /** @param  array<string, mixed>  $sent */
    #[DataProvider('notAScore')]
    public function test_only_a_number_from_0_to_10_is_a_score_and_anything_else_answers_422(array $sent): void
    {
        $survey = $this->survey();

        $response = $this->postJson(route('api.v1.surveys.answer', $survey->token), $sent);

        $response->assertUnprocessable()->assertJsonPath('errors.score.0', 'Toca un número del 0 al 10.');
        $this->assertNull($survey->fresh()->score);
    }

    public function test_a_comment_longer_than_500_letters_answers_422(): void
    {
        $survey = $this->survey();

        $response = $this->postJson(route('api.v1.surveys.answer', $survey->token), ['score' => 7, 'comment' => str_repeat('a', 501)]);

        $response->assertUnprocessable()->assertJsonPath('errors.comment.0', 'El comentario puede tener hasta 500 letras.');
        $this->assertNull($survey->fresh()->score);
    }

    public function test_after_two_weeks_without_the_patient_or_with_an_unknown_token_the_link_says_it_closed_and_answers_422(): void
    {
        $late = $this->survey();
        $this->travel(SatisfactionSurvey::ANSWER_DAYS - 1)->days();
        $this->getJson(route('api.v1.surveys.show', $late->token))->assertOk()->assertJsonPath('data.kind', 'survey');
        $this->travel(1)->day();
        $this->travel(1)->minute();
        // Recién enviada, pero el paciente se borró.
        $deleted = SatisfactionSurvey::factory()->create();
        $deleted->patient->delete();
        $unknown = str_repeat('x', 32);

        foreach ([$late->token, $deleted->token, $unknown] as $token) {
            $this->getJson(route('api.v1.surveys.show', $token))->assertOk()->assertJsonPath('data', ['kind' => 'closed']);
            $this->postJson(route('api.v1.surveys.answer', $token), ['score' => 9])
                ->assertUnprocessable()
                ->assertExactJson(['message' => 'Esta encuesta ya cerró. ¡Gracias de todos modos!']);
        }

        $this->assertNull($late->fresh()->score);
        $this->assertNull($deleted->fresh()->score);
    }

    public function test_a_token_without_the_form_of_a_link_answers_404(): void
    {
        $this->getJson('/api/v1/surveys/abc')->assertNotFound();
    }
}
