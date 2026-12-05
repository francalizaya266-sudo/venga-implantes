import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { createMemoryRouter, RouterProvider, type RouteObject } from 'react-router';
import { vi } from 'vitest';
import { routes } from '@/app/router';
import { Root } from '@/app/Root';
import { contractErrors } from '@/test/contract';
import { site } from '@/test/fixtures';

interface Reply {
  status?: number;
  body: unknown;
}

/**
 * Lo que responde un recurso de la API: el cuerpo (200), una respuesta con su estado o una función que la arma
 * con lo que se le envió (o que falla, como `offline`).
 */
type Answer = unknown | ((sent: unknown) => Reply);

export interface ApiCall {
  method: string;
  url: string;
  headers: Record<string, string>;
  body: unknown;
}

/** La respuesta que no llega (sin señal): 'POST /api/v1/…': offline. */
export function offline(): never {
  throw new TypeError('Failed to fetch');
}

function isReply(value: unknown): value is Reply {
  return typeof value === 'object' && value !== null && 'body' in value;
}

/** Lo que las respuestas de mentira no cumplen de docs/api/openapi.json: setup.ts lo revisa al final de cada prueba. */
const contractViolations: string[] = [];

export function takeContractViolations(): string[] {
  return contractViolations.splice(0);
}

function checkContract(key: string, reply: Reply): void {
  const [method = 'GET', url = ''] = key.split(' ');
  contractViolations.push(...contractErrors(method, url, reply.status ?? 200, reply.body));
}

/**
 * La API de mentira de una prueba. Las claves son "GET /api/v1/home" o "POST /api/v1/…" (sin método, GET). Lo
 * que no se declare responde 404. Devuelve las peticiones hechas, para comprobar qué se envió.
 */
export function mockApi(answers: Record<string, Answer> = {}): ApiCall[] {
  const calls: ApiCall[] = [];
  const all: Record<string, Answer> = { 'GET /api/v1/site': { data: site() } };

  for (const [key, answer] of Object.entries(answers)) {
    all[key.includes(' ') ? key : `GET ${key}`] = answer;
  }

  // Cada respuesta tiene que ser una que la API de verdad puede dar.
  for (const [key, answer] of Object.entries(all)) {
    if (typeof answer !== 'function') {
      checkContract(key, isReply(answer) ? answer : { body: answer });
    }
  }

  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init: RequestInit = {}) => {
      const url = String(input);
      const method = init.method ?? 'GET';
      const body: unknown = typeof init.body === 'string' ? JSON.parse(init.body) : undefined;
      calls.push({ method, url, headers: (init.headers ?? {}) as Record<string, string>, body });

      const answer = all[`${method} ${url}`];

      try {
        const reply: Reply =
          answer === undefined
            ? { status: 404, body: { message: `Sin respuesta de prueba para ${method} ${url}` } }
            : typeof answer === 'function'
              ? answeredWith(`${method} ${url}`, (answer as (sent: unknown) => Reply)(body))
              : isReply(answer)
                ? answer
                : { body: answer };

        // Un 204 no lleva cuerpo (Response no deja ponerle uno).
        const status = reply.status ?? 200;

        return Promise.resolve(new Response(status === 204 ? null : JSON.stringify(reply.body), { status }));
      } catch (error) {
        return Promise.reject(error);
      }
    }),
  );

  return calls;
}

function answeredWith(key: string, reply: Reply): Reply {
  checkContract(key, reply);

  return reply;
}

function mount(routeObjects: RouteObject[], path: string) {
  // Sin reintentos ni datos guardados: cada prueba ve lo que la API de mentira responde.
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 30_000 } } });
  const router = createMemoryRouter(routeObjects, { initialEntries: [path] });
  const view = render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );

  return { ...view, router, queryClient, user: userEvent.setup() };
}

/** Abre la web en una dirección, con todas sus páginas. `documentError`: el estado con que respondió Laravel. */
export function renderApp(path = '/', documentError: number | null = null) {
  return mount(routes(documentError), path);
}

/** Monta una pieza suelta dentro de lo que la web le da a todas (avisos, navegación, consultas a la API). */
export function renderPiece(piece: ReactNode, path = '/') {
  return mount(
    [
      {
        element: <Root documentError={null} />,
        children: [
          { path: '*', element: piece },
          { path: '/destino/*', element: <p>Otra página</p> },
        ],
      },
    ],
    path,
  );
}
