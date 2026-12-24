/** Angaben der Datensicherung als Text, für die Seite Datensicherung und „Weitere Sicherungen“. */

const dateTime = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' });
const date = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium' });

/** „19.12.2026, 18:34“ */
export function whenText(iso: string | null | undefined): string {
  return iso ? dateTime.format(new Date(iso)) : '–';
}

/** Nur das Datum, z. B. „17.03.2027“ */
export function dateText(iso: string): string {
  return date.format(new Date(iso));
}

/** „1 Dokument“, „12 Dokumente“ */
export function documentsText(n: number): string {
  return n === 1 ? '1 Dokument' : `${n} Dokumente`;
}

/** Höchstens fünf Namen, damit die Meldung lesbar bleibt */
export function namesText(list: string[]): string {
  const more = list.length - 5;
  return list.slice(0, 5).join(', ') + (more > 0 ? ` und ${more} weitere` : '');
}

/** „2,4 MB“ */
export function fileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} Byte`;
  const kb = bytes / 1024;
  const [value, unit] = kb < 1024 ? [kb, 'KB'] : kb < 1024 * 1024 ? [kb / 1024, 'MB'] : [kb / 1024 / 1024, 'GB'];
  return `${value.toLocaleString('de-DE', { maximumFractionDigits: value < 10 ? 1 : 0 })} ${unit}`;
}
