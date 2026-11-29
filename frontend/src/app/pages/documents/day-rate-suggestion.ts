/**
 * Hinweis zur Tagespauschale im Angebot: Ändert der Benutzer Abreise oder Rückkehr, passt die Menge oft nicht mehr zum Zeitraum.
 * Die Software ändert nichts, sie weist nur darauf hin. Die Planung auf der Reise bleibt davon unberührt.
 */

export interface DayRateLine {
  title: string;
  unit: string;
  quantity: number | string;
  description: string | null;
  journey_section_id: string | null;
  vehicle_type: string | null;
}

export interface DayRateSuggestion {
  /** Tage von Abreise bis Rückkehr, beide mitgezählt */
  days: number;
  /** Berechnete Tagespauschalen heute (alle Positionen zusammen) */
  current: number;
  /** Mehrere Strecken oder Fahrzeugtypen haben eine eigene Tagespauschale */
  several: boolean;
  weekend: boolean;
}

const utc = (iso: string) => Date.parse(`${iso}T00:00:00Z`);
const DAY = 86_400_000;

/** Tage des Zeitraums; ohne Rückkehr 1. Null ohne Abreise oder bei Rückkehr vor der Abreise. */
export function daySpan(from: string, to: string): number | null {
  if (!from) return null;
  const days = Math.round((utc(to || from) - utc(from)) / DAY) + 1;
  return days >= 1 && days <= 366 ? days : null;
}

export function suggestDayRate(lines: DayRateLine[], from: string, to: string): DayRateSuggestion | null {
  const days = daySpan(from, to);
  if (days === null) return null;
  const rates = lines.filter((line) => line.title.trim() === 'Tagespauschale' && line.unit.trim() === 'Tag');
  if (!rates.length) return null;

  // Mehrere gleiche Busse stehen als „2 × Reisebus“ in der Beschreibung, die Menge ist dann Tage × Anzahl.
  const buses = (line: DayRateLine) => Number(/· (\d+) × /.exec(line.description ?? '')?.[1] ?? 1);
  if (rates.every((line) => Number(line.quantity) === days * buses(line))) return null;

  let weekend = false;
  for (let i = 0; i < days && !weekend; i++) weekend = [0, 6].includes(new Date(utc(from) + i * DAY).getUTCDay());

  return {
    days,
    current: rates.reduce((sum, line) => sum + Number(line.quantity), 0),
    several: rates.length > 1,
    weekend,
  };
}
