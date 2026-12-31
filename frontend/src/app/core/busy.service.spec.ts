import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed, fakeAsync, tick } from '@angular/core/testing';
import { BusyComponent } from '../shared/busy.component';
import { busy, busyInterceptor } from './busy.service';

describe('Anzeige bei längeren Schritten', () => {
  const setup = () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(withInterceptors([busyInterceptor])), provideHttpClientTesting()] });
    const screen = TestBed.createComponent(BusyComponent);
    const text = (ms: number) => { tick(ms); screen.detectChanges(); return screen.nativeElement.textContent as string; };
    return { http: TestBed.inject(HttpClient), server: TestBed.inject(HttpTestingController), text };
  };

  it('sagt, was passiert, nach einer Weile dass es noch läuft, und verschwindet mit der Antwort', fakeAsync(() => {
    const { http, server, text } = setup();
    http.post('/x', {}, busy('Angebot wird festgeschrieben …', 'Das PDF wird erstellt.')).subscribe();
    expect(text(100)).toBe('');
    expect(text(150)).toContain('Angebot wird festgeschrieben …');
    expect(text(0)).not.toContain('länger');
    expect(text(4000) + text(0)).toContain('es läuft noch');
    server.expectOne('/x').flush({});
    expect(text(0)).toBe('');
  }));

  it('verschwindet auch bei einem Fehler; schnelle und gewöhnliche Anfragen zeigen nichts', fakeAsync(() => {
    const { http, server, text } = setup();
    http.post('/x', {}, busy('Läuft')).subscribe({ error: () => null });
    expect(text(300)).toContain('Läuft');
    server.expectOne('/x').flush({}, { status: 422, statusText: 'x' });
    expect(text(0)).toBe('');
    http.post('/y', {}, busy('Läuft')).subscribe();
    server.expectOne('/y').flush({});
    http.get('/z').subscribe();
    expect(text(1000)).toBe('');
    server.expectOne('/z').flush({});
  }));
});
