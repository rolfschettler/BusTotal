import { seriesDates } from './series-dates';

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
