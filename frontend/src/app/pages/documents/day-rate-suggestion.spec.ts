import { DayRateLine, daySpan, suggestDayRate } from './day-rate-suggestion';

describe('Hinweis zur Tagespauschale', () => {
  const line = (over: Partial<DayRateLine> = {}): DayRateLine => ({
    title: 'Tagespauschale', unit: 'Tag', quantity: 1, description: 'Hinfahrt: Ulm – Dom · Reisebus', journey_section_id: 's1', vehicle_type: 'reisebus', ...over,
  });

  it('zählt Abreise und Rückkehr mit, ohne Rückkehr einen Tag', () => {
    expect(daySpan('2026-12-01', '2026-12-03')).toBe(3);
    expect(daySpan('2026-12-01', '')).toBe(1);
    expect(daySpan('', '2026-12-03')).toBeNull();
    expect(daySpan('2026-12-03', '2026-12-01')).toBeNull();
  });

  it('warnt, wenn die Menge nicht zum Zeitraum passt, bei mehreren Bussen mal Anzahl', () => {
    const s = suggestDayRate([line({ title: 'Fahrstrecke', unit: 'km' }), line()], '2026-12-01', '2026-12-03')!;
    expect(s).toEqual({ days: 3, current: 1, several: false, weekend: false });
    const twoBuses = line({ description: 'Hinfahrt: Ulm · 2 × Reisebus', quantity: 2 });
    expect(suggestDayRate([twoBuses], '2026-12-04', '2026-12-06')?.weekend).toBe(true);
    expect(suggestDayRate([{ ...twoBuses, quantity: 6 }], '2026-12-04', '2026-12-06')).toBeNull();
  });

  it('nennt mehrere Tagespauschalen', () => {
    const s = suggestDayRate([line(), line({ journey_section_id: 's2' })], '2026-12-01', '2026-12-03')!;
    expect(s.current).toBe(2);
    expect(s.several).toBe(true);
  });

  it('schweigt, wenn die Menge passt oder es keine Tagespauschale gibt', () => {
    expect(suggestDayRate([line({ quantity: 3 })], '2026-12-01', '2026-12-03')).toBeNull();
    expect(suggestDayRate([line({ title: 'Maut', unit: 'Stk' })], '2026-12-01', '2026-12-03')).toBeNull();
  });
});
