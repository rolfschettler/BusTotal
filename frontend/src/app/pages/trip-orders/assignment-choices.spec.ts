import { Availability } from '../../core/trip-order.service';
import { choiceGroups, choiceNote } from './assignment-choices';

const choices = [{ id: 'a', label: 'Adler' }, { id: 'b', label: 'Bauer' }, { id: 'c', label: 'Conrad' }, { id: 'd', label: 'Dorn' }];
const taken: Record<string, Availability> = {
  a: { state: 'busy', text: 'Salzburg am 12.05.2027' },
  b: { state: 'absent', text: 'Urlaub 01.05.2027 bis 14.05.2027' },
  c: { state: 'same_day', text: 'am selben Tag auch um 14:00: Spätschicht' },
};

describe('Auswahl mit Belegung', () => {
  it('zeigt Freie zuerst und nennt den Grund bei den anderen', () => {
    expect(choiceGroups(choices, taken).map((g) => [g.label, g.items.map((i) => i.label)])).toEqual([
      ['Frei', ['Dorn']],
      ['Am selben Tag noch eine Fahrt', ['Conrad (fährt am selben Tag)']],
      ['Belegt, abwesend oder gesperrt', ['Adler (belegt)', 'Bauer (abwesend)']],
    ]);
  });

  it('behauptet ohne bekannten Zeitraum nicht, jemand sei frei', () => {
    expect(choiceGroups(choices, null)).toEqual([{ label: '', items: choices }]);
  });

  it('behält einen archivierten, aber eingeteilten Eintrag in der Liste', () => {
    expect(choiceGroups(choices, {}, { id: 'x', label: 'Alt' })[0].items.map((i) => i.id)).toContain('x');
    expect(choiceGroups(choices, {}, choices[0])[0].items.length).toBe(4);
  });

  it('erklärt die getroffene Wahl', () => {
    expect(choiceNote('a', taken)).toBe('Schon eingesetzt: Salzburg am 12.05.2027');
    expect(choiceNote('b', taken)).toBe('Abwesend: Urlaub 01.05.2027 bis 14.05.2027');
    expect(choiceNote('c', taken)).toBe('Fährt am selben Tag auch um 14:00: Spätschicht');
    expect(choiceNote('a', { a: { state: 'blocked', text: 'Werkstatt 12.05.2027 bis 14.05.2027' } })).toBe('Gesperrt: Werkstatt 12.05.2027 bis 14.05.2027');
    expect(choiceNote('d', taken)).toBeNull();
    expect(choiceNote('', taken)).toBeNull();
  });
});
