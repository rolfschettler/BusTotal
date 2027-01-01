/** Die Termine einer Fahrtenserie: alle Tage im Zeitraum, die auf einen der Wochentage fallen (1 = Montag … 7 = Sonntag). */
export function seriesDates(from: string, to: string, weekdays: readonly number[], limit = 400): string[] {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(to) || from > to) return [];
  const out: string[] = [];
  // In UTC rechnen, damit die Zeitumstellung keinen Tag verschluckt
  for (let d = new Date(`${from}T00:00:00Z`); out.length < limit; d.setUTCDate(d.getUTCDate() + 1)) {
    const iso = d.toISOString().slice(0, 10);
    if (iso > to) break;
    if (weekdays.includes(d.getUTCDay() || 7)) out.push(iso);
  }
  return out;
}

/** Was nach „Fahrten anlegen“ entstanden ist. Übersprungen wird nur, was es mit gleicher Bezeichnung und Abfahrt schon gibt. */
export function seriesMessage(created: number, skipped: number): string {
  const made = created === 1 ? '1 Fahrt angelegt.' : `${created} Fahrten angelegt.`;
  if (!skipped) return made;
  if (!created) return skipped === 1 ? 'Keine neue Fahrt: Diesen Termin gab es schon.' : `Keine neue Fahrt: Alle ${skipped} Termine gab es schon.`;
  return `${made} ${skipped === 1 ? 'Ein Termin' : `${skipped} Termine`} gab es schon.`;
}
