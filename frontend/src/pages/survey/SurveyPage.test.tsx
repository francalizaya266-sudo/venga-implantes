import { screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { mockApi, renderApp } from '@/test/app';
import { page } from '@/test/fixtures';

const SURVEY = '/api/v1/surveys/abc';
const VISIT = 'Sobre la atención de Rosa del martes 3 de diciembre con Dr. Vega.';

/** La API de la encuesta: guarda lo que se le envía, como Laravel (sin "comment", el que ya había se queda). */
function surveyApi(
  message: string,
  answer: { score: number | null; comment: string | null } = { score: null, comment: null },
) {
  return mockApi({
    [SURVEY]: () => ({ body: page({ kind: 'survey', visit: VISIT, ...answer }) }),
    [`POST ${SURVEY}`]: (sent: unknown) => {
      const { score, comment } = sent as { score: number; comment?: string | null };
      answer = { score, comment: comment === undefined ? answer.comment : comment };

      return { body: { message } };
    },
  });
}

describe('the one-question survey that arrives by WhatsApp', () => {
  it('asks without answering anything: the score is saved only when the patient touches it', async () => {
    const calls = surveyApi('¡Gracias por tu respuesta!');
    const { user } = renderApp('/e/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'Una sola pregunta' })).toBeInTheDocument();
    expect(screen.getByText(VISIT)).toBeInTheDocument();
    // La vista previa de WhatsApp también abre el enlace: abrirlo no responde nada.
    expect(calls.every((call) => call.method === 'GET')).toBe(true);
    const question = within(
      screen.getByRole('group', {
        name: 'Del 0 al 10, ¿qué tan probable es que nos recomiendes a un familiar o amigo?',
      }),
    );
    expect(question.getAllByRole('button').map((button) => button.textContent)).toEqual([
      '0',
      '1',
      '2',
      '3',
      '4',
      '5',
      '6',
      '7',
      '8',
      '9',
      '10',
    ]);
    expect(question.queryAllByRole('button', { pressed: true })).toEqual([]);
    // Sin nota todavía, no hay comentario que dejar; y sin la barra de abajo: aquí solo está la pregunta.
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Acciones rápidas' })).not.toBeInTheDocument();

    await user.click(question.getByRole('button', { name: '9' }));

    expect(await screen.findByRole('status')).toHaveTextContent('¡Gracias por tu respuesta!');
    expect(calls.filter((call) => call.method === 'POST')).toMatchObject([{ url: SURVEY, body: { score: 9 } }]);
    expect(question.getByRole('button', { name: '9' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('textbox', { name: '¿Qué fue lo que más te gustó? (opcional)' })).toBeInTheDocument();
  });

  it('leaves a comment with the score already touched, and another number replaces the score', async () => {
    const calls = surveyApi('Gracias, recibimos tu comentario.', { score: 8, comment: null });
    const { user } = renderApp('/e/abc');

    // Ni 9 ni 10: se le pregunta qué faltó.
    await user.type(
      await screen.findByRole('textbox', { name: '¿Qué nos faltó para un 10? (opcional)' }),
      '  Más horarios en la tarde ',
    );
    await user.click(screen.getByRole('button', { name: 'Enviar comentario' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Gracias, recibimos tu comentario.');
    expect(calls.filter((call) => call.method === 'POST').map((call) => call.body)).toEqual([
      { score: 8, comment: 'Más horarios en la tarde' },
    ]);

    await user.click(screen.getByRole('button', { name: '10' }));

    // Al tocar otro número no se envía el comentario: el que dejó se queda.
    expect(await screen.findByRole('button', { name: '10', pressed: true })).toBeInTheDocument();
    expect(calls.filter((call) => call.method === 'POST').map((call) => call.body)).toEqual([
      { score: 8, comment: 'Más horarios en la tarde' },
      { score: 10 },
    ]);
    expect(screen.getByRole('textbox', { name: '¿Qué fue lo que más te gustó? (opcional)' })).toHaveValue(
      '  Más horarios en la tarde ',
    );
  });

  it('after a low score, says that they will call and asks what went wrong', async () => {
    surveyApi('Gracias por contarnos. Te vamos a llamar para saber qué pasó.');
    const { user } = renderApp('/e/abc');

    await user.click(await screen.findByRole('button', { name: '4' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Te vamos a llamar para saber qué pasó.');
    expect(screen.getByRole('textbox', { name: '¿Qué no salió bien? Cuéntanos (opcional)' })).toBeInTheDocument();
  });

  it('says it when the survey closed, also if the patient touches a number just as it closes', async () => {
    let closed = false;
    mockApi({
      [SURVEY]: () => ({
        body: page(closed ? { kind: 'closed' } : { kind: 'survey', visit: VISIT, score: null, comment: null }),
      }),
      [`POST ${SURVEY}`]: () => {
        closed = true;

        return { status: 422, body: { message: 'Esta encuesta ya cerró. ¡Gracias de todos modos!' } };
      },
    });
    const { user } = renderApp('/e/abc');

    await user.click(await screen.findByRole('button', { name: '7' }));

    expect(await screen.findByRole('heading', { level: 1, name: 'Esta encuesta ya cerró' })).toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent('Esta encuesta ya cerró. ¡Gracias de todos modos!');
  });

  it('shows the not found page for an address that is not a survey link', async () => {
    mockApi({ [SURVEY]: { status: 404, body: { message: 'No encontramos esta página' } } });
    renderApp('/e/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'No encontramos esta página' })).toBeInTheDocument();
  });
});
