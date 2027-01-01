import { TripOrder } from '../../core/trip-order.service';

/** Hinweis beim Ändern eines ausgegebenen Auftrags, im Formular und auf der Plantafel */
export const ISSUED_CHANGE_HINT = 'Bitte senden oder drucken Sie den Auftrag nach dem Speichern neu, damit der Fahrer die Änderung kennt.';

/** Fenster vor dem Speichern, wenn der Fahrer einen betroffenen Auftrag schon hat. Bleibt der Bus am Ziel, kann es auch der einer anderen Fahrt sein. */
export function issuedChange(issued: string[]): { title: string; message: string } {
  return issued.length > 1
    ? { title: `Der Fahrer hat ${issued.length} dieser Aufträge schon`, message: `Bitte senden oder drucken Sie sie nach dem Speichern neu, damit der Fahrer die Änderung kennt: ${issued.map((t) => `„${t}“`).join(', ')}.` }
    : { title: issued[0] ? 'Der Fahrer hat einen Auftrag schon' : 'Der Fahrer hat diesen Auftrag schon', message: issued[0] ? `„${issued[0]}“: ${ISSUED_CHANGE_HINT}` : ISSUED_CHANGE_HINT };
}

/** Der Ablauf eines Fahrtauftrags, wie ihn die Leiste zeigt. */
export const TRIP_ORDER_STEPS = [
  { value: 'entwurf', label: 'Zu planen' },
  { value: 'disponiert', label: 'Geplant' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Rückerfasst' },
] as const;

type StepOrder = Pick<TripOrder, 'status' | 'number' | 'cancelled_at' | 'voided'>;
type ActionOrder = StepOrder & Pick<TripOrder, 'id' | 'date_from' | 'next_step'> & Partial<Pick<TripOrder, 'missing_text' | 'changed_at' | 'date_to' | 'invoice' | 'invoice_from' | 'invoice_buses' | 'main_order' | 'external_company'>> & Partial<Pick<TripOrder, 'warnings'>>;

/** Was als Nächstes zu tun ist, in einem Satz. `missing`: auf der Rückerfassung das, was zum Abschließen noch fehlt. */
export function nextStepText(o: StepOrder, missing: string[] | null = null): string {
  if (o.voided) return 'Hier ist nichts mehr zu tun. Die neuen Fahrtaufträge stehen auf der Reise.';
  if (o.cancelled_at) return 'Die Fahrt findet nicht statt.';
  if (missing) {
    return missing.length
      ? 'Tippen Sie das Blatt des Fahrers ab. Felder mit Stern sind Pflicht, vorher lässt sich die Rückerfassung nicht abschließen.'
      : 'Tippen Sie das Blatt ab. Wenn alles stimmt, klicken Sie auf „Rückerfassung abschließen“.';
  }
  switch (o.status) {
    case 'entwurf':
      return 'Tragen Sie zuerst Ziel, Abfahrt und Rückkehr ein und speichern Sie. Danach teilt die Dispo Bus und Fahrer ein.';
    case 'disponiert':
      // Eine Nummer ohne den Stand „ausgegeben“ heißt: Die Ausgabe wurde zurückgenommen.
      return o.number
        ? 'Die Ausgabe wurde zurückgenommen. Nach der Korrektur erneut ausgeben und den Fahrer informieren.'
        : 'Alles geplant. Geben Sie den Auftrag erst aus, wenn der Fahrer ihn bekommen soll.';
    case 'ausgegeben':
      return 'Der Auftrag ist beim Fahrer. Nach der Fahrt tragen Sie die Rückerfassung ein.';
    default:
      return 'Die Fahrt ist rückerfasst.';
  }
}

const day = (iso: string) => iso.split('-').reverse().join('.');

/** Text der Rückfrage vor dem Ausgeben: die Angaben zur Kontrolle und die Folgen. */
export function issueSummary(o: TripOrder): string {
  const period = o.date_from
    ? day(o.date_from) + (o.date_to && o.date_to !== o.date_from ? ` – ${day(o.date_to)}` : '')
    : 'noch kein Datum';
  const at = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : 'offen';
  const drivers = [o.driver?.display_name, o.driver2?.display_name].filter(Boolean).join(' und ');
  const lines = [
    'Bitte prüfen:',
    `Termin: ${period}`,
    ...o.legs.map((l) => `Ziel${o.legs.length > 1 ? ` (${l.title})` : ''}: ${l.destination || 'noch offen'}`),
    ...o.legs.map((l) => `${o.legs.length > 1 ? l.title : 'Einsatz'}: ${at(l.starts_at)} bis ${at(l.ends_at)} Uhr`),
    o.external_company ? `Fremdunternehmer: ${o.external_company}` : `Bus: ${o.vehicle?.display_name ?? 'noch offen'}`,
    ...(drivers ? [`Fahrer: ${drivers}`] : []),
    '',
    o.number ? `• Der Auftrag behält seine Nummer ${o.number}.` : '• Der Auftrag bekommt eine Nummer.',
    '• Ändern Sie danach etwas, braucht der Fahrer den Auftrag neu.',
    '• Verschickt wird noch nichts: Danach senden Sie ihn per E-Mail oder drucken ihn.',
  ];
  return lines.join('\n');
}

/** Was für „Geplant“ noch fehlt, schon während der Eingabe (der Server prüft dasselbe) */
export function missingAssignment(v: { vehicle_id: string; external_company: string; driver_id: string }): { vehicle: boolean; driver: boolean } {
  const own = v.external_company.trim() === '';
  return { vehicle: own && !v.vehicle_id, driver: own && !v.driver_id };
}

/** Der Satz im Kasten „Nächster Schritt“ und die eine Taste dazu. „Drucken“ steht nie hier, sondern immer oben rechts. */
export interface NextAction {
  /** plan: zum ersten fehlenden Feld; report und open: Rückerfassung oder Rechnung öffnen; send: dem Fahrer per E-Mail senden; wait: im Kasten ist nichts zu klicken */
  kind: 'plan' | 'save' | 'issue' | 'wait' | 'report' | 'open' | 'fill' | 'complete' | 'send';
  /** Beschriftung der Taste; ohne sie steht nur der Satz da */
  label?: string;
  icon?: string;
  /** Ohne Text gilt der Satz zum Stand (nextStepText) */
  text?: string;
  /** Tooltip der Taste: was beim Klick passiert */
  hint?: string;
  /** Was danach kommt, aber noch nicht geht: farbige Angabe neben der Taste, mit dem Tag */
  later?: string;
  /** Zweiter Weg (Taste oben rechts): diese Fahrt an ihrem Tag auf der Plantafel öffnen */
  board?: { fahrt: string; tag: string | null };
}

export const sendLabel = (o: { external_company?: string | null }): string => (o.external_company ? 'An Fremdunternehmer senden …' : 'An Fahrer senden …');

/** Die Taste folgt derselben Regel des Servers wie Liste, Reise und Startseite (`next_step`); nur ungespeicherte Änderungen gehen vor. */
export function nextStepAction(o: ActionOrder, state: { dirty: boolean; readOnly: boolean }): NextAction | null {
  if (state.dirty && !state.readOnly) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg', text: 'Speichern Sie Ihre Änderungen.' };
  const n = o.next_step;
  if (!n) {
    // Ohne Rückerfassung abgerechnet und bezahlt: Sie ist dann freiwillig (Regel im Server: TripAttention)
    const past = (o.date_to ?? o.date_from ?? '9') < new Date().toLocaleDateString('sv-SE');
    if (past && o.main_order && !o.cancelled_at) {
      return { kind: 'wait', text: `Der Ausflug ist vorbei. Erfasst wird er im Fahrtauftrag „${o.main_order.title}“, hier ist nichts mehr zu tun.` };
    }
    return past && !o.cancelled_at && o.status !== 'erledigt'
      ? { kind: 'wait', text: 'Die Fahrt ist vorbei und die Rechnung bezahlt. Es ist nichts mehr zu tun. Die Rückerfassung können Sie freiwillig nachtragen.' }
      : null;
  }
  if (n.step === 'abwarten' || n.step === 'informieren') {
    const later = n.report_from && !n.report_open ? { later: `Danach: Rückerfassung ab ${day(n.report_from)}` } : {};
    if (o.changed_at) {
      const text = 'Der Auftrag wurde nach dem Ausgeben geändert. Senden Sie ihn neu, oder drucken Sie ihn oben rechts und geben Sie ihn dem Fahrer.';
      return state.readOnly ? { kind: 'wait', text, ...later } : { kind: 'send', label: sendLabel(o), icon: 'bi-send', text, ...later };
    }
    if (n.report_open) {
      return { kind: 'report', label: 'Rückerfassen', icon: 'bi-clipboard-check', hint: 'Öffnet das Erfassungsblatt zum Eintragen',
        text: 'Die Fahrt hat begonnen. Sie können die Rückerfassung schon eintragen und zwischendurch speichern. Abgeschlossen wird sie nach der Fahrt.' };
    }
    const waiting = n.report_from ? `Der Auftrag ist beim Fahrer. Ab dem ${day(n.report_from)} tragen Sie hier die Rückerfassung ein, danach kommt die Rechnung.` : n.text.replace(/\.?$/, '.');
    if (o.main_order) return { kind: 'wait', text: 'Der Auftrag ist beim Fahrer, hier ist nichts mehr zu tun. Erfasst wird der Ausflug zusammen mit der Hin- und Rückfahrt.' };
    return { kind: 'wait', text: waiting, ...later };
  }
  if (!n.label) return null;
  const board = { fahrt: o.id, tag: o.date_from };
  const text = n.text.replace(/\.?$/, '.');
  switch (n.step) {
    case 'einteilen':
      return { kind: 'plan', label: n.label, icon: 'bi-arrow-down', text: (o.status === 'ausgegeben' ? 'Der Auftrag ist schon ausgegeben, muss aber neu eingeteilt werden. ' : '') + (o.missing_text || text),
        hint: n.label !== 'Disponieren' ? 'Springt zum ersten leeren Feld bei Ziel und Terminen' : 'Hier im Auftrag: springt zu Bus und Fahrer. Es geht auch auf der Plantafel.',
        ...(n.label !== 'Disponieren' ? {} : { board }) };
    case 'umplanen':
      return { kind: 'plan', label: n.label, icon: 'bi-arrow-down', text, hint: 'Hier im Auftrag: springt zu Bus und Fahrer. Es geht auch auf der Plantafel.', board };
    case 'ausgeben':
      return { kind: 'issue', label: `${n.label} …`, icon: 'bi-check2-circle', text: o.warnings?.some((w) => w.code === 'trip_times') ? text : nextStepText(o), hint: 'Vergibt die Nummer. Vorher sehen Sie alle Angaben zur Kontrolle.' };
    case 'erfassen':
      return { kind: 'report', label: n.label, icon: 'bi-clipboard-check',
        text: o.invoice_from || (!o.invoice && (o.invoice_buses ?? 1) > 1) ? 'Die Fahrt ist vorbei. Tragen Sie zuerst ein, was der Fahrer aufgeschrieben hat. Danach kommt die Rechnung.'
          : o.invoice && !o.invoice.number ? 'Die Fahrt ist vorbei. Tragen Sie ein, was der Fahrer aufgeschrieben hat. Danach schreiben Sie die Rechnung fest.' : text };
    default:
      return { kind: 'open', label: n.label, icon: n.trip ? 'bi-bus-front' : 'bi-receipt', text };
  }
}

/** Die Taste auf der Rückerfassung: speichern, fehlende Pflichtfelder zeigen oder die Fahrt abschließen. */
export function reportAction(state: { readOnly: boolean; dirty: boolean; missing: number }): NextAction | null {
  if (state.readOnly) return null;
  if (state.dirty) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg' };
  if (state.missing) return { kind: 'fill', label: 'Fehlende Pflichtfelder zeigen', icon: 'bi-arrow-down' };
  return { kind: 'complete', label: 'Rückerfassung abschließen …', icon: 'bi-check2-all' };
}
