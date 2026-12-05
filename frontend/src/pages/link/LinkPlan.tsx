import { useEffect, useRef } from 'react';
import { apiUrl, post } from '@/api/client';
import type { Clinic, PlanOffer, PlanOption } from '@/api/types';
import { Icon } from '@/components/ui/Icon';
import { keepAmountTogether, withArticle } from '@/lib/text';
import { whatsappUrl } from '@/lib/whatsapp';

interface Props {
  token: string;
  title: string;
  plan: PlanOffer;
  clinic: Clinic;
}

/** Lo que se le escribe al consultorio desde el presupuesto, según cómo está. */
const MESSAGE: Record<PlanOffer['state'], string> = {
  open: 'Hola, tengo una consulta sobre mi presupuesto.',
  expired: 'Hola, quisiera actualizar mi presupuesto.',
  accepted: 'Hola, tengo una consulta sobre mi tratamiento.',
  closed: 'Hola, quisiera retomar mi presupuesto.',
};

/**
 * El presupuesto que abre su enlace de WhatsApp: cada opción con lo que incluye y su precio, el total, cuánto dura,
 * cómo se paga y hasta cuándo vale. Aquí no se acepta ni se firma (eso es en el consultorio): las dudas van por
 * WhatsApp. Al mostrarse avisa que lo vio; la vista previa de WhatsApp no corre la página, así que no cuenta.
 */
export function LinkPlan({ token, title, plan, clinic }: Props) {
  useSeen(token);
  const whatsapp = whatsappUrl(clinic, MESSAGE[plan.state]);
  const pending = plan.state === 'open' || plan.state === 'expired';

  return (
    <section className="stack-lg">
      <div className="stack">
        <h1>{title}</h1>
        <p className="lead">
          Presupuesto de {plan.who}
          {plan.doctor ? ` con ${withArticle(plan.doctor)}` : ''}, del {plan.date}.
        </p>
        <p className={`offer-state ${plan.state}`}>{plan.state_text}</p>
        {plan.options.length > 1 ? (
          <p>Son {plan.options.length} opciones: compáralas con calma y elige una cuando vengas a firmar.</p>
        ) : null}
      </div>

      {plan.options.map((option) => (
        <Option key={option.name} option={option} />
      ))}

      <div className="offer-ask">
        <p>
          {plan.state === 'open'
            ? '¿Tienes dudas o quieres reservar tu primera cita? Escríbenos y te ayudamos.'
            : '¿Tienes dudas? Escríbenos y te ayudamos.'}
        </p>
        {whatsapp ? (
          <a href={whatsapp} className="btn whatsapp" rel="noopener">
            <Icon name="whatsapp" />
            Escribir por WhatsApp
          </a>
        ) : clinic.phone ? (
          <a href={clinic.phone.href} className="btn">
            Llamar al {clinic.phone.display}
          </a>
        ) : null}
      </div>

      {pending ? (
        <p className="muted small">
          Es un presupuesto referencial: si en el camino el tratamiento cambia, te lo explicamos antes.
        </p>
      ) : null}
    </section>
  );
}

/** Una opción: lo que incluye renglón por renglón, el total y cómo se paga. */
function Option({ option }: { option: PlanOption }) {
  return (
    <article className="plan offer">
      <div className="plan-head">
        <h2>{option.name}</h2>
        {option.facts ? <p className="muted">{option.facts}</p> : null}
      </div>

      <div className="plan-body">
        <div className="plan-part">
          <h3>Lo que incluye</h3>
          <ul className="offer-lines">
            {option.lines.map((line) => (
              <li key={`${line.label} ${line.price}`}>
                <span className="what">
                  {line.label}
                  {line.includes.length ? (
                    <ul>
                      {line.includes.map((included) => (
                        <li key={included}>{included}</li>
                      ))}
                    </ul>
                  ) : null}
                </span>
                <span className="amount">{keepAmountTogether(line.price)}</span>
              </li>
            ))}
          </ul>
          <p className="offer-total">
            <span>Total</span>
            <strong>{keepAmountTogether(option.total)}</strong>
          </p>
        </div>

        {option.payment.length ? (
          <div className="plan-part">
            <h3>{option.signed ? 'Forma de pago que firmaste' : 'Formas de pago'}</h3>
            <ul className="offer-pay">
              {option.payment.map((way) => (
                <li key={way}>{way}</li>
              ))}
            </ul>
            {option.signed ? null : <p className="muted small">La eliges al firmar, en el consultorio.</p>}
          </div>
        ) : null}
      </div>
    </article>
  );
}

/** Avisa una vez que el paciente vio su presupuesto. Si no llega (sin señal), se anota la próxima vez que lo abra. */
function useSeen(token: string): void {
  const sent = useRef<string | null>(null);

  useEffect(() => {
    if (sent.current === token) {
      return;
    }

    sent.current = token;
    void post(apiUrl(`links/${token}/seen`)).catch(() => undefined);
  }, [token]);
}
