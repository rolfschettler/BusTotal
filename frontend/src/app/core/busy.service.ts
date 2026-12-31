import { HttpContext, HttpContextToken, HttpInterceptorFn } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { finalize } from 'rxjs';

export interface BusyText {
  /** Was gerade geschieht, zum Beispiel „Angebot wird festgeschrieben …“ */
  title: string;
  detail?: string;
}

const BUSY = new HttpContextToken<BusyText | null>(() => null);

/** Für Anfragen, die spürbar dauern können: `this.http.post(url, body, busy('Rechnung wird erstellt …'))` */
export const busy = (title: string, detail?: string) => ({ context: new HttpContext().set(BUSY, { title, detail }) });

/** Kürzeres bleibt ohne Anzeige, sonst flackert sie */
const DELAY = 200;

/** Zeigt mitten auf dem Schirm, was gerade passiert, bis die Antwort da ist (`shared/busy.component.ts`). */
@Injectable({ providedIn: 'root' })
export class BusyService {
  private readonly running = signal<BusyText[]>([]);
  readonly current = computed<BusyText | null>(() => this.running().at(-1) ?? null);

  /** Liefert die Funktion, die die Anzeige beendet */
  start(text: BusyText): () => void {
    const entry = { ...text };
    const timer = setTimeout(() => this.running.update((r) => [...r, entry]), DELAY);
    return () => {
      clearTimeout(timer);
      this.running.update((r) => (r.includes(entry) ? r.filter((x) => x !== entry) : r));
    };
  }
}

export const busyInterceptor: HttpInterceptorFn = (req, next) => {
  const text = req.context.get(BUSY);
  return text ? next(req).pipe(finalize(inject(BusyService).start(text))) : next(req);
};
