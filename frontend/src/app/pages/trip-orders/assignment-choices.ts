import { Availability } from '../../core/trip-order.service';

export interface Choice {
  id: string;
  label: string;
}

export interface ChoiceGroup {
  /** leer: ohne Überschrift, weil die Belegung (noch) nicht bekannt ist */
  label: string;
  items: Choice[];
}

export const STATE_WORD: Record<Availability['state'], string> = { busy: 'belegt', absent: 'abwesend', blocked: 'gesperrt', tight: 'knapp', same_day: 'fährt am selben Tag', deadline: 'Frist prüfen' };

/**
 * Busse oder Fahrer für die Auswahl: Freie zuerst, dann die mit einer abgelaufenen Frist, dann die mit einer weiteren Fahrt am selben Tag, zuletzt Belegte und Abwesende.
 * Alle bleiben wählbar (Hinweis statt Sperre). `current` ist der gespeicherte Eintrag; er steht auch dann in der Liste, wenn er
 * inzwischen archiviert ist.
 */
export function choiceGroups(choices: Choice[], availability: Record<string, Availability> | null, current?: Choice | null): ChoiceGroup[] {
  const all = current && !choices.some((c) => c.id === current.id) ? [...choices, current] : choices;
  if (!availability) return all.length ? [{ label: '', items: all }] : [];
  const pick = (states: (Availability['state'] | undefined)[]) =>
    all.filter((c) => states.includes(availability[c.id]?.state)).map((c) => {
      const a = availability[c.id];
      const words = a && [STATE_WORD[a.state], ...(a.deadline && a.state !== 'deadline' ? [STATE_WORD.deadline] : [])];
      return words ? { id: c.id, label: `${c.label} (${words.join(', ')})` } : c;
    });
  return [
    { label: 'Frei', items: pick([undefined]) },
    { label: 'Frei, aber eine Frist ist abgelaufen oder läuft vorher ab', items: pick(['deadline']) },
    { label: 'Am selben Tag noch eine Fahrt', items: pick(['same_day']) },
    { label: 'Frei, aber knapp', items: pick(['tight']) },
    { label: 'Belegt, abwesend oder gesperrt', items: pick(['busy', 'absent', 'blocked']) },
  ].filter((g) => g.items.length);
}

/** Satz unter dem Feld zum gewählten Eintrag; null, wenn er frei ist. */
export function choiceNote(id: string, availability: Record<string, Availability> | null): string | null {
  const a = id ? availability?.[id] : undefined;
  if (!a) return null;
  if (a.state === 'deadline') return a.deadline ?? null;
  return conflictNote(a) + (a.deadline ? `. ${a.deadline}` : '');
}

function conflictNote(a: Availability): string {
  return a.state === 'busy' ? `Schon eingesetzt: ${a.text}` : a.state === 'tight' ? `Hat ${a.text}` : a.state === 'absent' ? `Abwesend: ${a.text}` : a.state === 'blocked' ? `Gesperrt: ${a.text}` : `Fährt ${a.text}`;
}
