import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { Provider, Type, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { AuthService } from '../core/auth.service';
import { ConfirmService } from '../core/confirm.service';

type Field = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;

/**
 * Eine Seite im Test bedienen wie ein Benutzer: tippen, klicken, ansehen, was rot ist und wohin die Seite springt.
 * Geprüft wird nur, was auf dem Schirm steht, nie der innere Zustand der Komponente.
 *
 *   const page = await Page.open(TripReportComponent, { id: 'o1', answers: { '/api/trip-orders/o1/report': data } });
 *   await page.type('#km_in_0', '1200');
 *   expect(page.red()).toEqual([]);
 */
export class Page<T> {
  /** Felder und Bereiche, zu denen die Seite seit dem letzten `jumps()` gesprungen ist */
  private jumped: Element[] = [];

  private constructor(readonly fixture: ComponentFixture<T>, readonly http: HttpTestingController, readonly ask: jasmine.Spy) {
    spyOn(Element.prototype, 'scrollIntoView').and.callFake(function (this: Element) {
      jumped.push(this);
    });
    const jumped = this.jumped;
  }

  /** `answers`: Antworten auf die GET-Anfragen beim Öffnen, je Adresse. Rückfragen beantwortet der Test mit Ja. */
  static async open<T>(component: Type<T>, o: { id?: string; query?: Record<string, string>; role?: string; answers?: Record<string, unknown>; providers?: Provider[] }): Promise<Page<T>> {
    const params = convertToParamMap(o.id ? { id: o.id } : {});
    const query = convertToParamMap(o.query ?? {});
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]),
        { provide: AuthService, useValue: { user: signal({ role: o.role ?? 'admin' }), isLoggedIn: () => true } },
        { provide: ActivatedRoute, useValue: { paramMap: of(params), queryParamMap: of(query), snapshot: { paramMap: params, queryParamMap: query, fragment: null } } },
        ...(o.providers ?? []),
      ],
    });
    const ask = spyOn(TestBed.inject(ConfirmService), 'ask').and.resolveTo(true);
    const page = new Page(TestBed.createComponent(component), TestBed.inject(HttpTestingController), ask);
    document.body.appendChild(page.root);
    page.fixture.componentRef.onDestroy(() => page.root.remove());
    page.fixture.detectChanges();
    for (const [url, body] of Object.entries(o.answers ?? {})) page.http.match((r) => r.method === 'GET' && r.url === url).forEach((r) => r.flush(body as object));
    await page.settle();
    return page;
  }

  get root(): HTMLElement {
    return this.fixture.nativeElement;
  }

  /** Anzeige nachführen und Verzögertes (Sprung zum Feld) abwarten */
  async settle(ms = 5) {
    for (let i = 0; i < 3; i++) {
      this.fixture.changeDetectorRef.markForCheck();
      this.fixture.detectChanges();
      await new Promise((done) => setTimeout(done, ms));
    }
  }

  field(selector: string): Field {
    const el = this.root.querySelector<Field>(selector);
    if (!el) throw new Error(`Nicht auf der Seite: ${selector}`);
    return el;
  }

  /** Feld anklicken und Zeichen für Zeichen tippen (Auswahl, Datum und Uhrzeit in einem Schritt), danach verlassen */
  async type(target: string | Field, value: string) {
    const el = typeof target === 'string' ? this.field(target) : target;
    el.focus();
    const steps = el instanceof HTMLSelectElement || ['date', 'time', 'datetime-local'].includes(el.type) || !value ? [value] : [...value].map((_, i) => value.slice(0, i + 1));
    for (const step of steps) {
      el.value = step;
      el.dispatchEvent(new Event('input', { bubbles: true }));
      await this.settle(0);
    }
    el.dispatchEvent(new Event('change', { bubbles: true }));
    el.dispatchEvent(new Event('blur'));
    await this.settle();
  }

  /** Taste mit dieser Beschriftung oder diesem aria-label klicken */
  async click(label: string) {
    const button = Array.from(this.root.querySelectorAll<HTMLButtonElement>('button')).find(
      (b) => !b.closest('.d-none') && (b.textContent!.replace(/\s+/g, ' ').trim().startsWith(label) || b.getAttribute('aria-label') === label),
    );
    if (!button) throw new Error(`Keine Taste „${label}“`);
    if (button.disabled) throw new Error(`Taste „${label}“ ist gesperrt`);
    button.click();
    await this.settle();
  }

  /** Beschriftung der Tasten in einem Bereich von links nach rechts: oben rechts und im Kasten „Nächster Schritt“ */
  buttons(area: '.head-actions' | '.next-step'): string[] {
    return Array.from(this.root.querySelectorAll<HTMLElement>(`${area} .btn`)).map((b) => b.textContent!.replace(/\s+/g, ' ').trim());
  }

  /** Strg+S */
  async saveKey() {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, cancelable: true }));
    await this.settle();
  }

  /** Genau eine Anfrage beantworten; liefert, was die Seite geschickt hat */
  async answer(method: string, url: string, body: unknown, status = 200) {
    const req = this.http.expectOne((r) => r.method === method && r.url === url);
    req.flush(body as object, { status, statusText: status < 400 ? 'OK' : 'Fehler' });
    await this.settle();
    return req.request.body;
  }

  /** Die roten Felder: Name (id oder aria-label) */
  red(): string[] {
    return Array.from(this.root.querySelectorAll<Field>('.is-invalid')).map((f) => f.id || f.getAttribute('aria-label') || f.tagName);
  }

  /** Alles, was gerade zu lesen ist */
  text(): string {
    return this.root.innerText.replace(/\s+/g, ' ');
  }

  /** Zu welchen Feldern ist die Seite seither gesprungen? Bildlauf zur Meldung oben zählt nicht. */
  jumps(): string[] {
    return this.jumped.splice(0).filter((e) => e.matches('input, select, textarea')).map((e) => e.id || e.getAttribute('aria-label') || e.tagName);
  }
}
