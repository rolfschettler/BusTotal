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

const STATE_WORD: Record<Availability['state'], string> = { busy: 'belegt', absent: 'abwesend', tight: 'knapp', same_day: 'fährt am selben Tag', away: 'unterwegs' };

/**
 * Busse oder Fahrer für die Auswahl: Freie zuerst, dann die mit einer weiteren Fahrt am selben Tag, zuletzt Belegte und Abwesende.
 * Alle bleiben wählbar (Hinweis statt Sperre). `current` ist der gespeicherte Eintrag; er steht auch dann in der Liste, wenn er
 * inzwischen archiviert ist.
 */
export function choiceGroups(choices: Choice[], availability: Record<string, Availability> | null, current?: Choice | null): ChoiceGroup[] {
  const all = current && !choices.some((c) => c.id === current.id) ? [...choices, current] : choices;
  if (!availability) return all.length ? [{ label: '', items: all }] : [];
  const pick = (states: (Availability['state'] | undefined)[]) =>
    all.filter((c) => states.includes(availability[c.id]?.state)).map((c) => {
      const a = availability[c.id];
      return a ? { id: c.id, label: `${c.label} (${STATE_WORD[a.state]})` } : c;
    });
  return [
    { label: 'Frei', items: pick([undefined]) },
    { label: 'Am selben Tag noch eine Fahrt', items: pick(['same_day']) },
    { label: 'Frei, aber knapp', items: pick(['tight']) },
    { label: 'Mit einer anderen Reise unterwegs', items: pick(['away']) },
    { label: 'Belegt oder abwesend', items: pick(['busy', 'absent']) },
  ].filter((g) => g.items.length);
}

/** Satz unter dem Feld zum gewählten Eintrag; null, wenn er frei ist. */
export function choiceNote(id: string, availability: Record<string, Availability> | null): string | null {
  const a = id ? availability?.[id] : undefined;
  if (!a) return null;
  return a.state === 'busy' ? `Schon eingesetzt: ${a.text}` : a.state === 'tight' ? `Hat ${a.text}` : a.state === 'absent' ? `Abwesend: ${a.text}` : a.state === 'away' ? `Ist ${a.text}` : `Fährt ${a.text}`;
}
