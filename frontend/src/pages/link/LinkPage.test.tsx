import { screen, waitFor, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import type { PlanOffer, PlanOption } from '@/api/types';
import { mockApi, offline, renderApp } from '@/test/app';
import { account, appointment, page } from '@/test/fixtures';

const LINK = '/api/v1/links/abc';

function option(changes: Partial<PlanOption> = {}): PlanOption {
  return {
    name: 'Plan de tratamiento',
    total: 'S/ 800.00',
    facts: '3 semanas · 3 sesiones',
    lines: [
      {
        label: 'Curación con resina en el primer molar inferior izquierdo (pieza 36), cara oclusal',
        price: 'S/ 150.00',
        includes: [],
      },
      {
        label: 'Endodoncia en el primer molar inferior derecho (pieza 46) · 2 sesiones',
        price: 'S/ 650.00',
        includes: [],
      },
    ],
    payment: [
      'Por sesión: pagas lo de cada sesión al terminarla.',
      'Pago único: pagas todo al empezar y las sesiones ya quedan pagadas.',
      'En cuotas: una inicial y una cuota al mes, sin pagar cada sesión aparte.',
    ],
    signed: false,
    ...changes,
  };
}

function budget(changes: Partial<PlanOffer> = {}) {
  return page({
    kind: 'plan',
    title: 'Hola, Rosa',
    plan: {
      who: 'Rosa Quispe',
      doctor: 'Dra. Ana Torres',
      date: '2 de noviembre de 2026',
      state: 'open',
      state_text: 'Vale hasta el 2 de diciembre.',
      options: [option()],
      ...changes,
    },
  });
}

describe('the personal link that arrives by WhatsApp', () => {
  it('shows the appointment without changing anything: only the buttons act', async () => {
    let confirmed = false;
    const calls = mockApi({
      [LINK]: () => ({
        body: page({
          kind: 'appointment',
          title: 'Tu cita en Clínica Vega',
          appointment: appointment(confirmed ? { status: 'Confirmada', tone: 'ok', can_confirm: false } : {}),
        }),
      }),
      [`POST ${LINK}/confirm`]: () => {
        confirmed = true;

        return { body: { message: 'Listo, tu asistencia quedó confirmada.' } };
      },
    });
    const { user } = renderApp('/c/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'Tu cita en Clínica Vega' })).toBeInTheDocument();
    // La vista previa de WhatsApp también abre el enlace: abrirlo no confirma nada.
    expect(calls.every((call) => call.method === 'GET')).toBe(true);
    const main = within(screen.getByRole('main'));
    expect(main.getByRole('link', { name: 'Cambiar horario' })).toHaveAttribute('href', '/c/abc/cambiar');
    expect(main.getByRole('link', { name: 'Mi cuenta' })).toHaveAttribute('href', '/mi-cuenta');
    // Aquí los botones son los de la cita: sin la barra de acciones.
    expect(screen.queryByRole('navigation', { name: 'Acciones rápidas' })).not.toBeInTheDocument();

    await user.click(main.getByRole('button', { name: 'Confirmar asistencia' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Listo, tu asistencia quedó confirmada.');
    expect(main.getByText('Confirmada')).toBeInTheDocument();
    expect(main.queryByRole('button', { name: 'Confirmar asistencia' })).not.toBeInTheDocument();
  });

  it('cancels the appointment from the link', async () => {
    const calls = mockApi({
      [LINK]: page({ kind: 'appointment', title: 'Tu cita en Clínica Vega', appointment: appointment() }),
      [`POST ${LINK}/cancel`]: { message: 'Tu cita quedó cancelada.' },
    });
    const { user } = renderApp('/c/abc');

    await user.click(await screen.findByText('Cancelar cita'));
    await user.click(screen.getByRole('button', { name: 'Sí, cancelar la cita' }));

    expect(await screen.findByRole('status')).toHaveTextContent('Tu cita quedó cancelada.');
    expect(calls.find((call) => call.method === 'POST')).toMatchObject({ url: `${LINK}/cancel`, body: { reason: '' } });
  });

  it('remembers this phone and enters Mi cuenta only when the patient touches the button', async () => {
    const calls = mockApi({
      [LINK]: page({ kind: 'access' }),
      [`POST ${LINK}/enter`]: { message: 'Listo, este celular quedó recordado.' },
      '/api/v1/account': page(account()),
    });
    const { user, router } = renderApp('/c/abc');

    await user.click(await screen.findByRole('button', { name: 'Entrar a Mi cuenta' }));

    expect(await screen.findByRole('heading', { level: 2, name: 'Hola, Rosa' })).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('Listo, este celular quedó recordado.');
    expect(router.state.location.pathname).toBe('/mi-cuenta');
    expect(calls.filter((call) => call.method === 'POST')).toMatchObject([{ url: `${LINK}/enter` }]);
  });

  it('says it when the link is no longer active', async () => {
    mockApi({ [LINK]: page({ kind: 'expired' }) });
    renderApp('/c/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'Este enlace ya no está activo' })).toBeInTheDocument();
    expect(within(screen.getByRole('main')).getByRole('link', { name: 'Mi cuenta' })).toHaveAttribute(
      'href',
      '/mi-cuenta',
    );
  });

  it('shows the budget with what it includes and how to pay, and says once that the patient saw it', async () => {
    const calls = mockApi({ [LINK]: budget(), [`POST ${LINK}/seen`]: { status: 204, body: null } });
    renderApp('/c/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'Hola, Rosa' })).toBeInTheDocument();
    const main = within(screen.getByRole('main'));
    expect(
      main.getByText('Presupuesto de Rosa Quispe con la Dra. Ana Torres, del 2 de noviembre de 2026.'),
    ).toBeInTheDocument();
    expect(main.getByText('Vale hasta el 2 de diciembre.')).toBeInTheDocument();

    const offer = within(main.getByRole('article'));
    expect(offer.getByRole('heading', { level: 2, name: 'Plan de tratamiento' })).toBeInTheDocument();
    expect(offer.getByText('3 semanas · 3 sesiones')).toBeInTheDocument();
    const lines = within(offer.getAllByRole('list')[0]!).getAllByRole('listitem');
    expect(lines.map((line) => line.textContent)).toEqual([
      'Curación con resina en el primer molar inferior izquierdo (pieza 36), cara oclusalS/\u00a0150.00',
      'Endodoncia en el primer molar inferior derecho (pieza 46) · 2 sesionesS/\u00a0650.00',
    ]);
    expect(offer.getByText('Total').nextElementSibling).toHaveTextContent('S/ 800.00');
    expect(offer.getByRole('heading', { level: 3, name: 'Formas de pago' })).toBeInTheDocument();
    expect(
      offer.getByText('En cuotas: una inicial y una cuota al mes, sin pagar cada sesión aparte.'),
    ).toBeInTheDocument();
    expect(offer.getByText('La eliges al firmar, en el consultorio.')).toBeInTheDocument();

    // Las dudas y la primera cita, por WhatsApp; desde aquí no se acepta ni se firma.
    expect(main.getByRole('link', { name: 'Escribir por WhatsApp' })).toHaveAttribute(
      'href',
      `https://wa.me/51912345678?text=${encodeURIComponent('Hola, tengo una consulta sobre mi presupuesto.')}`,
    );
    expect(main.queryByRole('button')).not.toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Acciones rápidas' })).not.toBeInTheDocument();

    // Al mostrarse avisa, una sola vez, que lo vio: la vista previa de WhatsApp no corre la página.
    await waitFor(() =>
      expect(calls.filter((call) => call.method === 'POST')).toMatchObject([{ url: `${LINK}/seen` }]),
    );
  });

  it('shows the options side by side to compare them and the payment the patient signed once chosen', async () => {
    mockApi({
      [LINK]: budget({
        options: [
          option({ name: 'Opción 1: Implante', total: 'S/ 4,700.00', facts: '4 a 6 meses · 4 sesiones' }),
          option({ name: 'Opción 2: Puente fijo', total: 'S/ 2,400.00', facts: '3 semanas · 3 sesiones' }),
        ],
      }),
      [`POST ${LINK}/seen`]: { status: 204, body: null },
    });
    renderApp('/c/abc');

    expect(
      await screen.findByText('Son 2 opciones: compáralas con calma y elige una cuando vengas a firmar.'),
    ).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual(
      expect.arrayContaining(['Opción 1: Implante', 'Opción 2: Puente fijo']),
    );
  });

  it('says how the chosen budget is paid and does not call it referential any more', async () => {
    mockApi({
      [LINK]: budget({
        state: 'accepted',
        state_text: 'Lo aceptaste el 2 de noviembre.',
        options: [
          option({ name: 'Puente fijo', payment: ['Por sesión. Paga lo de cada sesión al terminarla.'], signed: true }),
        ],
      }),
      [`POST ${LINK}/seen`]: { status: 204, body: null },
    });
    renderApp('/c/abc');

    expect(await screen.findByText('Lo aceptaste el 2 de noviembre.')).toBeInTheDocument();
    const main = within(screen.getByRole('main'));
    expect(main.getByRole('heading', { level: 3, name: 'Forma de pago que firmaste' })).toBeInTheDocument();
    expect(main.queryByText('La eliges al firmar, en el consultorio.')).not.toBeInTheDocument();
    expect(main.queryByText(/Es un presupuesto referencial/)).not.toBeInTheDocument();
    expect(main.getByRole('link', { name: 'Escribir por WhatsApp' })).toHaveAttribute(
      'href',
      `https://wa.me/51912345678?text=${encodeURIComponent('Hola, tengo una consulta sobre mi tratamiento.')}`,
    );
  });

  it('still shows the budget when the notice that it was seen does not arrive', async () => {
    mockApi({
      [LINK]: budget({
        state: 'expired',
        state_text: 'Su precio venció el 2 de diciembre. Escríbenos y te lo actualizamos.',
      }),
      [`POST ${LINK}/seen`]: offline,
    });
    renderApp('/c/abc');

    expect(
      await screen.findByText('Su precio venció el 2 de diciembre. Escríbenos y te lo actualizamos.'),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Escribir por WhatsApp' })).toHaveAttribute(
      'href',
      `https://wa.me/51912345678?text=${encodeURIComponent('Hola, quisiera actualizar mi presupuesto.')}`,
    );
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('shows the not found page for a link that never existed', async () => {
    mockApi({ [LINK]: { status: 404, body: { message: 'No encontramos esta página' } } });
    renderApp('/c/abc');

    expect(await screen.findByRole('heading', { level: 1, name: 'No encontramos esta página' })).toBeInTheDocument();
  });
});
