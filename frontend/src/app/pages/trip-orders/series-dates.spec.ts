import { seriesDates, seriesMessage } from './series-dates';

describe('seriesMessage', () => {
  it('sagt, was entstanden ist und was es schon gab', () => {
    expect(seriesMessage(21, 0)).toBe('21 Fahrten angelegt.');
    expect(seriesMessage(1, 1)).toBe('1 Fahrt angelegt. Ein Termin gab es schon.');
    expect(seriesMessage(20, 3)).toBe('20 Fahrten angelegt. 3 Termine gab es schon.');
    expect(seriesMessage(0, 21)).toBe('Keine neue Fahrt: Alle 21 Termine gab es schon.');
  });
});

describe('seriesDates', () => {
  it('nimmt nur die gewählten Wochentage', () => {
    // 2026-03-27 ist ein Freitag; dazwischen liegt die Zeitumstellung
    expect(seriesDates('2026-03-27', '2026-03-31', [1, 2, 5])).toEqual(['2026-03-27', '2026-03-30', '2026-03-31']);
  });

  it('liefert nichts ohne vollständigen Zeitraum', () => {
    expect(seriesDates('', '2026-03-31', [1])).toEqual([]);
    expect(seriesDates('2026-04-01', '2026-03-31', [1])).toEqual([]);
  });
});
