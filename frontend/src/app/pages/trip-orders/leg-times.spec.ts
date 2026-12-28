import { endError, legForm, legInput, legMoments, otherDay } from './leg-times';

describe('Termine einer Strecke', () => {
  const iso = (local: string) => new Date(local).toISOString();
  const leg = (over: object = {}) => ({
    id: 'l', pickup_place: 'Ulm', destination: 'Wien', date_from: '2027-05-10', date_to: '2027-05-12', from_depot: true,
    starts_at: iso('2027-05-10T06:00'), staging_at: iso('2027-05-10T07:00'), departure_at: iso('2027-05-10T07:30'), arrival_at: iso('2027-05-10T13:00'), return_place: null, return_at: iso('2027-05-12T16:00'), return_arrival_at: iso('2027-05-12T19:00'), ends_at: iso('2027-05-12T20:00'), ...over,
  });

  it('zeigt Tage und Uhrzeiten getrennt und setzt sie unverändert wieder zusammen', () => {
    const f = legForm(leg());
    expect(f).toEqual({ id: 'l', pickup: 'Ulm', destination: 'Wien', from: '2027-05-10', to: '2027-05-12', start: '06:00', staging: '07:00', departure: '07:30', arrival: '13:00', returning: '16:00', returnPlace: '', returnArrival: '19:00', end: '20:00' });
    const { starts_at, staging_at, departure_at, return_at, return_arrival_at, ends_at } = leg();
    expect(legInput(f, leg())).toEqual(jasmine.objectContaining({ starts_at, staging_at, departure_at, return_at, return_arrival_at, ends_at }));
  });

  it('legt eine frühere Uhrzeit auf den nächsten Tag', () => {
    const f = { ...legForm(leg()), to: '2027-05-10', start: '23:00', staging: '23:30', departure: '00:15', arrival: '01:30', returning: '03:00', returnArrival: '04:30', end: '05:00' };
    expect(legMoments(f, leg())).toEqual({ starts_at: '2027-05-10T23:00', staging_at: '2027-05-10T23:30', departure_at: '2027-05-11T00:15', arrival_at: '2027-05-11T01:30', return_at: '2027-05-11T03:00', return_arrival_at: '2027-05-11T04:30', ends_at: '2027-05-11T05:00' });
  });

  it('verschiebt eine gespeicherte Zeit an einem anderen Tag nicht', () => {
    const saved = leg({ departure_at: iso('2027-05-11T09:00'), staging_at: null });
    const f = legForm(saved);
    expect(legMoments({ ...f, destination: 'Graz' }, saved).departure_at).toBe('2027-05-11T09:00');
    expect(legMoments({ ...f, departure: '10:00' }, saved).departure_at).toBe('2027-05-10T10:00');
    expect(otherDay('2027-05-11T09:00', '2027-05-10')).toBe('am 11.05.2027');
    expect(otherDay('2027-05-10T09:00', '2027-05-10')).toBe('');
  });

  it('legt die Rückfahrt der Gäste vor die Rückkehr', () => {
    const f = legForm(leg());
    expect(legMoments({ ...f, returning: '17:00' }, leg()).return_at).toBe('2027-05-12T17:00');
    // Rückkehr nach Mitternacht: Die Gäste fahren am Abend davor los
    expect(legMoments({ ...f, returning: '22:00', end: '02:00' }, leg()).return_at).toBe('2027-05-11T22:00');
    expect(legMoments({ ...f, to: '2027-05-10', returning: '22:00', end: '02:00' }, leg()).return_at).toBe('2027-05-10T22:00');
    // Ankunft der Gäste nach Mitternacht, Abfahrt am Abend davor
    const night = legMoments({ ...f, returning: '22:00', returnArrival: '01:00', end: '02:00' }, leg());
    expect([night.return_at, night.return_arrival_at]).toEqual(['2027-05-11T22:00', '2027-05-12T01:00']);
    expect(legMoments({ ...f, returning: '' }, leg()).return_at).toBe('');
  });

  it('ordnet eine Rückfahrt über Mitternacht dem nächsten Tag zu', () => {
    const day = { ...legForm(leg()), to: '2027-05-10', arrival: '', returning: '18:30', returnArrival: '00:30', end: '22:00' };
    const early = legMoments(day, leg());
    expect([early.return_at, early.return_arrival_at]).toEqual(['2027-05-10T18:30', '2027-05-11T00:30']);
    // Falsch ist nicht die Ankunft, sondern die Rückkehr davor
    expect(endError(early)).toContain('erst um 00:30 Uhr an');

    const late = legMoments({ ...day, end: '01:00' }, leg());
    expect([late.return_at, late.return_arrival_at, late.ends_at]).toEqual(['2027-05-10T18:30', '2027-05-11T00:30', '2027-05-11T01:00']);
    expect(endError(late)).toBe('');
    // Auch die Abfahrt zur Rückfahrt kann nach Mitternacht liegen
    const night = legMoments({ ...day, returning: '00:15', returnArrival: '02:00', end: '02:30' }, leg());
    expect([night.return_at, night.return_arrival_at, endError(night)]).toEqual(['2027-05-11T00:15', '2027-05-11T02:00', '']);
  });

  it('stellt am Ziel vor der Abfahrt bereit', () => {
    const f = { ...legForm(leg()), start: '00:30', staging: '23:45', departure: '' };
    expect(legMoments(f, leg({ from_depot: false })).staging_at).toBe('2027-05-09T23:45');
  });

  it('schickt die Tage auch ohne Uhrzeiten', () => {
    const saved = leg({ starts_at: null, staging_at: null, departure_at: null, ends_at: null });
    expect(legInput({ ...legForm(saved), from: '2027-05-11', to: '' }, saved)).toEqual(jasmine.objectContaining({ date_from: '2027-05-11', date_to: '2027-05-11', starts_at: null, ends_at: null }));
  });
});
