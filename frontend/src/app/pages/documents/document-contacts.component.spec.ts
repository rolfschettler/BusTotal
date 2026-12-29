import { Component } from '@angular/core';
import { Page } from '../../testing/page';
import { DocumentContactsComponent } from './document-contacts.component';

@Component({ imports: [DocumentContactsComponent], template: '<app-document-contacts documentId="d1" /><app-document-contacts documentId="d2" closed="Ersetzt." />' })
class HostComponent {}

describe('Kontakte zum Angebot', () => {
  it('Eintragen geht nur, solange das Angebot gilt; die alten Einträge bleiben zu lesen', async () => {
    const data = { notes: [{ id: 'n1', contacted_on: '2027-01-02', channel: 'telefon', result: 'offen', note: 'Ruft zurück', follow_up_on: null, by: null }], channels: [], results: [], follow_up_days: 7 };
    const p = await Page.open(HostComponent, { answers: { '/api/documents/d1/contacts': data, '/api/documents/d2/contacts': data } });
    const [open, closed] = Array.from(p.root.querySelectorAll<HTMLElement>('app-document-contacts'));
    expect(open.querySelectorAll('button').length).toBe(1);
    expect(closed.querySelectorAll('button').length).toBe(0);
    expect(closed.innerText).toContain('Ersetzt.');
    expect(closed.innerText).toContain('Ruft zurück');
    expect(closed.innerText).not.toContain('Noch keine Antwort');
  });
});
