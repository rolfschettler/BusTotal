import { Component, inject } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, RouteReuseStrategy, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { RecordReuseStrategy } from './record-reuse.strategy';

@Component({ template: '{{ id }}' })
class RecordPage {
  id = inject(ActivatedRoute).snapshot.paramMap.get('id');
}

describe('RecordReuseStrategy', () => {
  let left: number;

  beforeEach(() => {
    left = 0;
    TestBed.configureTestingModule({
      providers: [
        provideRouter([{ path: 'auftrag', children: [{ path: ':id', component: RecordPage, canDeactivate: [() => { left++; return true; }] }] }]),
        { provide: RouteReuseStrategy, useClass: RecordReuseStrategy },
      ],
    });
  });

  it('zeigt nach dem Sprung zum nächsten Datensatz dessen Angaben und fragt vorher nach Eingaben', async () => {
    const h = await RouterTestingHarness.create('/auftrag/1');
    expect(h.routeNativeElement?.textContent).toBe('1');
    await h.navigateByUrl('/auftrag/2');
    expect(h.routeNativeElement?.textContent).toBe('2');
    expect(left).toBe(1);
  });

  it('behält die Seite, wenn sich nur Suchangaben ändern', async () => {
    const h = await RouterTestingHarness.create('/auftrag/1');
    const page = await h.navigateByUrl('/auftrag/1?reiter=2');
    expect(await h.navigateByUrl('/auftrag/1?reiter=3')).toBe(page);
  });
});
