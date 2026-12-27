import { TripOrder } from '../../core/trip-order.service';

/** Der Ablauf eines Fahrtauftrags, wie ihn die Leiste zeigt. */
export const TRIP_ORDER_STEPS = [
  { value: 'entwurf', label: 'Zu disponieren' },
  { value: 'disponiert', label: 'Disponiert' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Rückerfasst' },
] as const;

type StepOrder = Pick<TripOrder, 'status' | 'number' | 'cancelled_at'>;
type ActionOrder = StepOrder & Pick<TripOrder, 'labels'>;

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
      return 'Wählen Sie Bus und Fahrer 1 oder einen Fremdunternehmer und speichern Sie.';
    case 'disponiert':
      // Eine Nummer ohne den Stand „ausgegeben“ heißt: Die Ausgabe wurde zurückgenommen.
      return o.number
        ? 'Die Ausgabe wurde zurückgenommen. Nach der Korrektur erneut ausgeben und den Fahrer informieren.'
        : 'Alles geplant. Geben Sie den Auftrag erst aus, wenn der Fahrer ihn bekommen soll.';
    case 'ausgegeben':
      return 'Drucken Sie den Auftrag für den Fahrer. Nach der Fahrt tragen Sie die Rückerfassung ein.';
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
  const at = (label: string, iso: string | null) =>
    iso ? [`${label}: ${new Date(iso).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })} Uhr`] : [];
  const drivers = [o.driver?.display_name, o.driver2?.display_name].filter(Boolean).join(' und ');
  const lines = [
    'Bitte prüfen:',
    `Termin: ${period}`,
    ...(o.starts_at_depot ? [] : at('Bereitstellung', o.staging_at)),
    ...at(o.labels.start, o.depot_departure_at),
    ...(o.starts_at_depot ? at('Bereitstellung beim Kunden', o.staging_at) : []),
    ...at(o.labels.end, o.depot_return_at),
    o.external_company ? `Fremdunternehmer: ${o.external_company}` : `Bus: ${o.vehicle?.display_name ?? 'noch offen'}`,
    ...(drivers ? [`Fahrer: ${drivers}`] : []),
    '',
    o.number ? `• Der Auftrag behält seine Nummer ${o.number}.` : '• Der Auftrag bekommt eine Nummer.',
    '• Änderungen brauchen dann eine Begründung.',
    '• Es wird nichts verschickt: Bitte drucken und dem Fahrer geben.',
  ];
  return lines.join('\n');
}

/** times: Beginn und Ende des Einsatzes */
export type AssignmentField = 'times' | 'vehicle' | 'driver';

/** Was für „Disponiert“ noch fehlt (wie auf dem Server): ein Fremdunternehmer, oder Fahrzeug und Fahrer 1. */
export function missingAssignment(v: { vehicle_id: string; external_company: string; driver_id: string }): AssignmentField[] {
  if (v.external_company.trim() !== '') return [];
  return [...(v.vehicle_id ? [] : ['vehicle' as const]), ...(v.driver_id ? [] : ['driver' as const])];
}

/** Die eine Taste im Kasten „Nächster Schritt“ mit dem Satz dazu. */
export interface NextAction {
  kind: AssignmentField | 'save' | 'issue' | 'print' | 'fill' | 'complete';
  label: string;
  icon: string;
  /** Ohne Text gilt der Satz zum Stand (nextStepText) */
  text?: string;
}

export function nextStepAction(
  o: ActionOrder,
  state: { missing: AssignmentField[]; dirty: boolean; canEdit: boolean; readOnly: boolean },
): NextAction | null {
  if (o.cancelled_at) return null;
  if (!state.readOnly) {
    if (state.missing[0] === 'times' && ['entwurf', 'disponiert'].includes(o.status)) {
      return { kind: 'times', label: 'Zeiten eintragen', icon: 'bi-arrow-down', text: `Es fehlen noch ${o.labels.missing} mit Uhrzeit.` };
    }
    if (['entwurf', 'ausgegeben'].includes(o.status) && state.missing.length) {
      // Aus einem ausgegebenen Auftrag wurden Bus oder Fahrer wieder herausgenommen: erst neu einteilen, dann drucken
      const issued = o.status === 'ausgegeben' ? 'Der Auftrag ist schon ausgegeben, muss aber neu eingeteilt werden. ' : '';
      if (state.missing[0] === 'driver') return { kind: 'driver', label: 'Fahrer wählen', icon: 'bi-arrow-down', text: `${issued}Es fehlt noch Fahrer 1.` };
      return {
        kind: 'vehicle',
        label: 'Fahrzeug wählen',
        icon: 'bi-arrow-down',
        text: `${issued}${state.missing.length > 1 ? 'Wählen Sie Fahrzeug und Fahrer 1.' : 'Es fehlt noch das Fahrzeug.'} Stellt ein anderes Unternehmen den Bus, tragen Sie unten den Fremdunternehmer ein.`,
      };
    }
    if (state.dirty) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg', text: 'Speichern Sie Ihre Änderungen.' };
  }
  if (o.status === 'disponiert' && state.canEdit && !state.readOnly) {
    return { kind: 'issue', label: 'An Fahrer ausgeben …', icon: 'bi-check2-circle', text: nextStepText(o) };
  }
  if (o.status === 'ausgegeben') return { kind: 'print', label: 'Drucken', icon: 'bi-printer', text: nextStepText(o) };
  return null;
}

/** Die Taste auf der Rückerfassung: speichern, Fehlendes eintragen oder die Fahrt abschließen. */
export function reportAction(state: { readOnly: boolean; dirty: boolean; missing: number }): NextAction | null {
  if (state.readOnly) return null;
  if (state.dirty) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg' };
  if (state.missing) return { kind: 'fill', label: 'Fehlendes eintragen', icon: 'bi-arrow-down' };
  return { kind: 'complete', label: 'Rückerfassung abschließen …', icon: 'bi-check2-all' };
}
