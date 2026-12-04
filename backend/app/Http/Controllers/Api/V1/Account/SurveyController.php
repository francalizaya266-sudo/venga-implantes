<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Models\SatisfactionSurvey;
use App\Services\Patients\SatisfactionSurveys;
use App\Services\Web\PageMeta;
use App\Support\Dates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * La encuesta de una pregunta que llega por WhatsApp al día siguiente de la atención. Abrir el enlace no responde
 * nada (la vista previa de WhatsApp también lo abre): solo tocar una nota. Mientras el enlace sirve, se puede cambiar
 * la nota o dejar un comentario.
 */
class SurveyController extends Controller
{
    public function __construct(private readonly PageMeta $meta) {}

    /**
     * "closed" si el enlace ya no sirve (o no existe); si no, la pregunta con la nota y el comentario que ya dejó.
     *
     * @return array{data: array<string, mixed>, meta: array<string, mixed>}
     */
    public function show(string $token): array
    {
        $survey = $this->find($token);

        if (! $this->canAnswer($survey)) {
            return ['data' => ['kind' => 'closed'], 'meta' => $this->meta->for(title: 'Encuesta cerrada', noindex: true)];
        }

        // Se nombra al paciente: quien ya se atendió es familia reconocida del número, no alguien por confirmar.
        return [
            'data' => [
                'kind' => 'survey',
                'visit' => 'Sobre la atención de '.$survey->patient->first_name
                    .' del '.Str::lcfirst(Dates::day($survey->visited_on))
                    .($survey->doctor ? ' con '.$survey->doctor->name : '').'.',
                'score' => $survey->score,
                'comment' => $survey->comment,
            ],
            'meta' => $this->meta->for(title: 'Una sola pregunta', noindex: true),
        ];
    }

    public function answer(Request $request, string $token, SatisfactionSurveys $surveys): JsonResponse
    {
        $data = $request->validate([
            'score' => ['required', 'integer', 'between:0,10'],
            'comment' => ['nullable', 'string', 'max:500'],
        ], [
            'score.*' => 'Toca un número del 0 al 10.',
            'comment.max' => 'El comentario puede tener hasta 500 letras.',
        ]);

        $survey = $this->find($token);

        if (! $this->canAnswer($survey)) {
            return response()->json(['message' => 'Esta encuesta ya cerró. ¡Gracias de todos modos!'], 422);
        }

        // Sin "comment" (cuando solo toca otra nota), el comentario que ya dejó se queda.
        $comment = $request->exists('comment') ? ($data['comment'] ?? null) : $survey->comment;
        $surveys->answer($survey, (int) $data['score'], $comment);

        return response()->json(['message' => match (true) {
            $survey->isLow() => 'Gracias por contarnos. Te vamos a llamar para saber qué pasó.',
            $request->filled('comment') => 'Gracias, recibimos tu comentario.',
            default => '¡Gracias por tu respuesta!',
        }]);
    }

    /**
     * El enlace sirve 14 días, y no si se borró la ficha del paciente.
     *
     * @phpstan-assert-if-true SatisfactionSurvey $survey
     */
    private function canAnswer(?SatisfactionSurvey $survey): bool
    {
        return $survey !== null && $survey->isOpen() && ! $survey->patient->trashed();
    }

    private function find(string $token): ?SatisfactionSurvey
    {
        return SatisfactionSurvey::query()->where('token', $token)->with(['patient', 'doctor'])->first();
    }
}
