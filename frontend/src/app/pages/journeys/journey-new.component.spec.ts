import { Router } from '@angular/router';
import { Page } from '../../testing/page';
import { JourneyNewComponent } from './journey-new.component';

const customer = { id: 'k1', display_name: 'Gymnasium Ehingen', customer_number: 'K-00007', company_name: 'Gymnasium Ehingen', first_name: null, last_name: null, street: 'Hehlestraße 12', postal_code: '89584', city: 'Ehingen' };
const open = () => Page.open(JourneyNewComponent, {});

describe('Neue Reise planen', () => {
  it('getippter Kunde ohne Auswahl: rotes Feld statt stillschweigend ohne Kunden', async () => {
    const p = await open();
    await p.type('#jTitle', 'Klassenfahrt');
    await p.type('#jCustomer', 'Gymn');
    await p.click('Weiter zur ersten Fahrt');
    expect(p.red()).toEqual(['jCustomer']);
    expect(p.text()).toContain('Bitte den Kunden aus der Liste wählen oder das Feld leeren.');
  });

  it('Enter wählt den einzigen Treffer, danach geht es mit der ersten Fahrt weiter', async () => {
    const p = await open();
    const navigate = spyOn(p.fixture.debugElement.injector.get(Router), 'navigate').and.resolveTo(true);
    await p.type('#jTitle', 'Klassenfahrt');
    await p.type('#jCustomer', 'Gymn');
    await new Promise((r) => setTimeout(r, 350));
    await p.answer('GET', '/api/customers', { data: [customer], meta: { total: 1 } });
    p.field('#jCustomer').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', cancelable: true, bubbles: true }));
    await p.settle();
    expect(p.field('#jCustomer').value).toBe('Gymnasium Ehingen (K-00007)');
    await p.click('Weiter zur ersten Fahrt');
    expect(await p.answer('POST', '/api/journeys', { id: 'j1' })).toEqual(jasmine.objectContaining({ title: 'Klassenfahrt', customer_id: 'k1' }));
    expect(navigate).toHaveBeenCalledWith(['/reisen', 'j1', 'fahrt']);
  });
});
