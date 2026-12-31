import { ReportInput } from '../../core/trip-report.service';

type Km = number | null | undefined;

/** Unterschied zweier Kilometerstände; null, solange einer fehlt oder er nicht passt. */
export function kmBetween(from: Km, to: Km): number | null {
  return from !== null && from !== undefined && to !== null && to !== undefined && to >= from ? to - from : null;
}

/** Gefahrene Kilometer: letzte Zeile minus erste Zeile. */
export function drivenKm(times: { km: Km }[]): number | null {
  return times.length > 1 ? kmBetween(times[0].km, times[times.length - 1].km) : null;
}

/** Gefahrene Kilometer aller Strecken; was der Bus dazwischen am Ziel fährt, zählt nicht. Null, solange eine Strecke fehlt. */
export function drivenTotal(legs: { times: { km: Km }[] }[]): number | null {
  const each = legs.map((l) => drivenKm(l.times));
  return each.length === 0 || each.includes(null) ? null : each.reduce<number>((sum, km) => sum + km!, 0);
}

/** „geplant 18:30“ zum Ereignis der Zeile; mit Datum, wenn die Zeile einen anderen Tag trägt. Leer ohne geplante Zeit. */
export function plannedText(planned: Record<string, string>, event: string, date: string | null): string {
  const at = planned[event];
  if (!at) return '';
  const [day, time] = at.split(' ');
  return `geplant ${!date || day === date.split('-').reverse().join('.') ? time : at}`;
}

/** Geplante Zeit zum Ereignis als Feldwerte, zum Übernehmen per Klick. */
export function plannedValue(planned: Record<string, string>, event: string): { date: string; time: string } | null {
  const at = planned[event];
  if (!at) return null;
  const [day, time] = at.split(' ');
  return { date: day.split('.').reverse().join('-'), time };
}

/** Kurzfassung vor „Rückerfassung abschließen“: was eingetragen ist und was danach gilt. */
export function completeSummary(report: Omit<ReportInput, 'legs'> & { legs: { times: { km: Km }[] }[] }, hasNumber: boolean): string {
  const driven = drivenTotal(report.legs) ?? report.driven_km ?? null;
  const kept = report.costs.filter((c) => !c.charge_customer).length;
  const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;
  return [
    'Bitte prüfen:',
    `Gefahren: ${driven === null ? 'keine Angabe' : `${driven} km`}`,
    `Personen tatsächlich: ${report.actual_passengers || 'keine Angabe'}`,
    [
      count(report.borders.length, 'Grenzübertritt', 'Grenzübertritte'),
      count(report.extras.length, 'Zusatzleistung', 'Zusatzleistungen'),
      count(report.costs.length, 'Kostenposten', 'Kostenposten'),
    ].join(', '),
    ...(kept ? [`${count(kept, 'Kostenposten kommt', 'Kostenposten kommen')} nicht auf die Rechnung („An Kunden weiterberechnen“ ist nicht angehakt).`] : []),
    '',
    ...(hasNumber ? [] : ['• Der Auftrag bekommt jetzt seine Nummer.']),
    '• Die Angaben sind dann gesperrt.',
    '• Ein Fehler lässt sich mit „Rückerfassung zurücknehmen“ korrigieren.',
  ].join('\n');
}
