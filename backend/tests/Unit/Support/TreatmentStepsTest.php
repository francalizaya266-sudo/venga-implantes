<?php

namespace Tests\Unit\Support;

use App\Enums\PlanItemStatus;
use App\Models\TreatmentPlanItem;
use App\Support\TreatmentScenes;
use App\Support\TreatmentSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TreatmentStepsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string|null}> */
    public static function kinds(): array
    {
        return [
            'implante' => ['Implante', 'implant'],
            'endodoncia' => ['Endodoncia', 'root_canal'],
            'resina' => ['Curación con resina', 'filling'],
            'corona sobre implante: es una corona' => ['Corona sobre implante', 'crown'],
            'puente' => ['Puente de tres piezas', 'crown'],
            'profilaxis' => ['Profilaxis', 'cleaning'],
            'evaluación: no tiene paso a paso' => ['Evaluación', null],
        ];
    }

    #[DataProvider('kinds')]
    public function test_each_procedure_gets_the_step_by_step_of_its_treatment(string $description, ?string $kind): void
    {
        $this->assertSame($kind, TreatmentSteps::kindOf(new TreatmentPlanItem(['description' => $description])));
    }

    public function test_the_implant_moves_one_step_with_each_session_and_waits_for_the_bone_in_between(): void
    {
        $implant = fn (int $done, PlanItemStatus $status = PlanItemStatus::InProgress) => new TreatmentPlanItem(['description' => 'Implante', 'sessions_planned' => 3, 'sessions_done' => $done, 'status' => $status]);

        // Con el plan hecho ya hubo evaluación: lo que viene es colocarlo.
        $this->assertSame(2, TreatmentSteps::currentStep('implant', $implant(0, PlanItemStatus::Pending)));
        // Colocado, se espera a que el hueso lo abrace; si viene a su sesión, hoy es el pilar.
        $this->assertSame(3, TreatmentSteps::currentStep('implant', $implant(1)));
        $this->assertSame(4, TreatmentSteps::currentStep('implant', $implant(1), duringVisit: true));
        $this->assertSame(5, TreatmentSteps::currentStep('implant', $implant(2)));
        $this->assertSame(6, TreatmentSteps::currentStep('implant', $implant(3, PlanItemStatus::Done)));
    }

    public function test_other_treatments_spread_their_sessions_over_their_steps(): void
    {
        $rootCanal = fn (int $done) => new TreatmentPlanItem(['description' => 'Endodoncia', 'sessions_planned' => 2, 'sessions_done' => $done, 'status' => PlanItemStatus::InProgress]);

        $this->assertSame(1, TreatmentSteps::currentStep('root_canal', $rootCanal(0)));
        $this->assertSame(3, TreatmentSteps::currentStep('root_canal', $rootCanal(1)));
        $this->assertSame(4, TreatmentSteps::currentStep('root_canal', new TreatmentPlanItem(['sessions_planned' => 2, 'sessions_done' => 2, 'status' => PlanItemStatus::Done])));
    }

    public function test_every_step_has_words_and_the_drawn_treatments_have_a_drawing_for_each(): void
    {
        foreach (['implant', 'root_canal', 'extraction', 'filling', 'crown', 'cleaning', 'whitening', 'orthodontics'] as $kind) {
            $steps = TreatmentSteps::for($kind);
            $this->assertNotEmpty($steps, $kind);

            foreach ($steps as $number => $step) {
                $this->assertNotSame('', $step['title'], "{$kind} {$number}");
                $this->assertStringEndsWith('.', $step['text'], "{$kind} {$number}");

                if (TreatmentScenes::has($kind)) {
                    $this->assertStringStartsWith('<svg viewBox=', (string) TreatmentScenes::svg($kind, $number + 1), "{$kind} {$number}");
                }
            }
        }

        $this->assertNull(TreatmentScenes::svg('whitening', 1));
    }

    public function test_to_compare_options_each_one_shows_how_its_procedure_ends_up(): void
    {
        $finished = fn (string $description) => TreatmentScenes::finished(new TreatmentPlanItem(['description' => $description]))?->toHtml();

        $this->assertSame(TreatmentScenes::svg('implant', 6)?->toHtml(), $finished('Implante dental'));
        $this->assertSame(TreatmentScenes::svg('crown', 4)?->toHtml(), $finished('Corona dental'));

        // El puente y la prótesis no tienen paso a paso, pero sí su dibujo: el puente no sale como una corona suelta.
        $drawings = array_map($finished, ['Puente fijo de 3 piezas', 'Prótesis removible', 'Prótesis total']);
        $this->assertNotContains(null, $drawings);
        $this->assertNotContains($finished('Corona dental'), $drawings);
        $this->assertCount(3, array_unique($drawings));

        $this->assertNull($finished('Evaluación'));
    }
}
