import { useState } from 'react';
import { useParams } from 'react-router';
import { useAction } from '@/api/actions';
import { apiUrl } from '@/api/client';
import { usePage, useSite } from '@/api/queries';
import type { SurveyData } from '@/api/types';
import { SiteLayout } from '@/components/layout/SiteLayout';
import { Loading } from '@/components/ui/Loading';
import { ErrorPage } from '@/pages/ErrorPage';

type OpenSurvey = Extract<SurveyData, { kind: 'survey' }>;

/** Las notas, del 0 al 10. */
const SCORES = Array.from({ length: 11 }, (_, score) => score);

/**
 * La encuesta de una pregunta que llega por WhatsApp al día siguiente de la atención. Abrir el enlace no responde
 * nada (la vista previa de WhatsApp también lo abre): la nota se guarda al tocarla. Después puede dejar un
 * comentario o tocar otra nota mientras el enlace sirva.
 */
export function SurveyPage() {
  const { token = '' } = useParams();
  const site = useSite();
  const { data, error } = usePage<SurveyData>(`surveys/${token}`);

  if (error) {
    return <ErrorPage error={error} />;
  }

  if (!site || !data) {
    return (
      <SiteLayout whatsappFloat={false} minimalFooter>
        <Loading />
      </SiteLayout>
    );
  }

  const survey = data.data;

  if (survey.kind === 'closed') {
    return (
      <SiteLayout>
        <section className="stack">
          <h1>Esta encuesta ya cerró</h1>
          <p className="lead">Gracias de todos modos. Si quieres contarnos algo, escríbenos por WhatsApp.</p>
        </section>
      </SiteLayout>
    );
  }

  // Sin la barra de abajo ni el menú: aquí solo está la pregunta.
  return (
    <SiteLayout whatsappFloat={false} minimalFooter>
      <Survey token={token} survey={survey} />
    </SiteLayout>
  );
}

/** Lo que se le pregunta después de su nota: qué faltó, o qué le gustó. */
function commentQuestion(score: number): string {
  if (score <= 6) {
    return '¿Qué no salió bien? Cuéntanos (opcional)';
  }

  return score <= 8 ? '¿Qué nos faltó para un 10? (opcional)' : '¿Qué fue lo que más te gustó? (opcional)';
}

function Survey({ token, survey }: { token: string; survey: OpenSurvey }) {
  const { run, busy, errors, fix } = useAction();
  const [comment, setComment] = useState(survey.comment ?? '');
  const url = apiUrl(`surveys/${token}`);

  return (
    <section className="stack-lg">
      <div className="stack">
        <h1>Una sola pregunta</h1>
        <p className="muted">{survey.visit}</p>
      </div>

      <fieldset className="field survey-question">
        <legend>Del 0 al 10, ¿qué tan probable es que nos recomiendes a un familiar o amigo?</legend>
        <p className="hint">0 es nada probable y 10, muy probable.</p>
        <div className="scores">
          {SCORES.map((score) => (
            <button
              key={score}
              type="button"
              className="score"
              aria-pressed={survey.score === score}
              disabled={busy}
              onClick={() => void run(url, { score })}
            >
              {score}
            </button>
          ))}
        </div>
        {errors.score ? <span className="error">{errors.score}</span> : null}
      </fieldset>

      {survey.score === null ? null : (
        <form
          className="stack"
          onSubmit={(event) => {
            event.preventDefault();
            void run(url, { score: survey.score, comment: comment.trim() || null });
          }}
        >
          <div className="field">
            <label htmlFor="comment">{commentQuestion(survey.score)}</label>
            <textarea
              id="comment"
              name="comment"
              className="input"
              rows={3}
              maxLength={500}
              value={comment}
              aria-invalid={errors.comment ? true : undefined}
              aria-describedby={errors.comment ? 'comment-error' : undefined}
              onChange={(event) => {
                setComment(event.target.value);
                fix('comment');
              }}
            />
            {errors.comment ? (
              <span id="comment-error" className="error">
                {errors.comment}
              </span>
            ) : null}
          </div>
          <button type="submit" className="btn block" disabled={busy}>
            Enviar comentario
          </button>
          <p className="muted small">Si tocaste otro número sin querer, toca el que va: vale el último.</p>
        </form>
      )}
    </section>
  );
}
