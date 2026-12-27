import { TripOrder } from '../../core/trip-order.service';

/** Der Ablauf eines Fahrtauftrags, wie ihn die Leiste zeigt. */
export const TRIP_ORDER_STEPS = [
  { value: 'entwurf', label: 'Zu planen' },
  { value: 'disponiert', label: 'Geplant' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Rückerfasst' },
] as const;

type StepOrder = Pick<TripOrder, 'status' | 'number' | 'cancelled_at'>;
type ActionOrder = StepOrder & Pick<TripOrder, 'next_step' | 'missing_text' | 'changed_at'>;

/** Was als Nächstes zu tun ist, in einem Satz. `missing`: auf der Rückerfassung das, was zum Abschließen noch fehlt. */
export function nextStepText(o: StepOrder, missing: string[] | null = null): string {
  if (o.cancelled_at) return 'Die Fahrt findet nicht statt.';
  if (missing) {
    return missing.length
      ? `Tippen Sie das Blatt ab. Es fehlt noch: ${missing.join(', ')}.`
      : 'Tippen Sie das Blatt ab. Wenn alles stimmt, klicken Sie auf „Rückerfassung abschließen“.';
  }
  switch (o.status) {
    case 'entwurf':
      return 'Tragen Sie Bus, Fahrer 1 und die Uhrzeiten ein und speichern Sie.';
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
    ...o.legs.map((l) => `${o.legs.length > 1 ? l.title : 'Einsatz'}: ${at(l.starts_at)} bis ${at(l.ends_at)} Uhr`),
    o.external_company ? `Fremdunternehmer: ${o.external_company}` : `Bus: ${o.vehicle?.display_name ?? 'noch offen'}`,
    ...(drivers ? [`Fahrer: ${drivers}`] : []),
    '',
    o.number ? `• Der Auftrag behält seine Nummer ${o.number}.` : '• Der Auftrag bekommt eine Nummer.',
    '• Änderungen brauchen dann eine Begründung.',
    '• Es wird nichts verschickt: Bitte drucken und dem Fahrer geben.',
  ];
  return lines.join('\n');
}

/** Was für „Geplant“ noch fehlt, schon während der Eingabe (der Server prüft dasselbe) */
export function missingAssignment(v: { vehicle_id: string; external_company: string; driver_id: string }): { vehicle: boolean; driver: boolean } {
  const own = v.external_company.trim() === '';
  return { vehicle: own && !v.vehicle_id, driver: own && !v.driver_id };
}

/** Die eine Taste im Kasten „Nächster Schritt“ mit dem Satz dazu. */
export interface NextAction {
  /** plan: zum ersten fehlenden Feld; report und open: Rückerfassung oder Rechnung öffnen */
  kind: 'plan' | 'save' | 'issue' | 'print' | 'report' | 'open' | 'fill' | 'complete';
  label: string;
  icon: string;
  /** Ohne Text gilt der Satz zum Stand (nextStepText) */
  text?: string;
}

/** Die Taste folgt derselben Regel des Servers wie Liste, Reise und Startseite (`next_step`); nur ungespeicherte Änderungen gehen vor. */
export function nextStepAction(o: ActionOrder, state: { dirty: boolean; readOnly: boolean }): NextAction | null {
  if (state.dirty && !state.readOnly) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg', text: 'Speichern Sie Ihre Änderungen.' };
  const n = o.next_step;
  if (!n) return null;
  if (n.step === 'abwarten') {
    return { kind: 'print', label: 'Drucken', icon: 'bi-printer', text: o.changed_at ? 'Der Auftrag wurde nach dem Ausgeben geändert. Drucken Sie ihn neu und informieren Sie den Fahrer.' : nextStepText(o) };
  }
  if (!n.label) return null;
  const text = n.text.replace(/\.?$/, '.');
  switch (n.step) {
    case 'einteilen':
      return { kind: 'plan', label: n.label, icon: 'bi-arrow-down', text: (o.status === 'ausgegeben' ? 'Der Auftrag ist schon ausgegeben, muss aber neu eingeteilt werden. ' : '') + (o.missing_text || text) };
    case 'umplanen':
      return { kind: 'plan', label: n.label, icon: 'bi-arrow-down', text };
    case 'ausgeben':
      return { kind: 'issue', label: `${n.label} …`, icon: 'bi-check2-circle', text: nextStepText(o) };
    case 'erfassen':
      return { kind: 'report', label: n.label, icon: 'bi-clipboard-check', text };
    default:
      return { kind: 'open', label: n.label, icon: 'bi-receipt', text };
  }
}

/** Die Taste auf der Rückerfassung: speichern, Fehlendes eintragen oder die Fahrt abschließen. */
export function reportAction(state: { readOnly: boolean; dirty: boolean; missing: number }): NextAction | null {
  if (state.readOnly) return null;
  if (state.dirty) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg' };
  if (state.missing) return { kind: 'fill', label: 'Fehlendes eintragen', icon: 'bi-arrow-down' };
  return { kind: 'complete', label: 'Rückerfassung abschließen …', icon: 'bi-check2-all' };
}
