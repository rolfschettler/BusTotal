import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { TripStep } from './trip-order.service';

/** Eine Aufgabe der Startseite: zu einer Fahrt, zu einem Beleg oder zu einer Reise ohne Beleg. */
export interface WorkItem {
  kind: 'trip' | 'document' | 'journey';
  /** Fahrtauftrag, Beleg oder Reise */
  id: string;
  title: string;
  number: string | null;
  customer: string | null;
  date_from: string | null;
  date_to: string | null;
  /** mehr als 1: gleichnamige regelmäßige Fahrten, die zusammen abgerechnet werden */
  count: number;
  /** „strecke“: Reise ohne Strecke, die Taste öffnet gleich die Streckenplanung */
  step: TripStep | 'beleg' | 'strecke';
  text: string;
  /** Beschriftung der Taste; null: gerade nichts zu tun, die Fahrt steht bevor */
  action: string | null;
  tone: 'warn' | 'danger' | null;
}

export interface WorkPage {
  data: WorkItem[];
  current_page: number;
  last_page: number;
  total: number;
  /** Fahrten, die erst nach dem gewählten Zeitraum stattfinden */
  later: number;
  /** Reisen und Angebote, die erst danach stattfinden und bei denen nichts zu tun ist */
  later_processes: number;
  /** letzter Tag des Zeitraums */
  until: string;
}

/** Wie weit voraus die Liste kommende Fahrten zeigt */
export type WorkRange = 'woche' | 'monat' | 'quartal';
export const WORK_RANGES: { value: WorkRange; label: string }[] = [
  { value: 'woche', label: '1 Woche' },
  { value: 'monat', label: '1 Monat' },
  { value: 'quartal', label: '3 Monate' },
];

@Injectable({ providedIn: 'root' })
export class WorkListService {
  private http = inject(HttpClient);

  page(page: number, range: WorkRange) {
    return this.http.get<WorkPage>('/api/worklist', { params: { page, range } });
  }
}

/** Die Fahrt, der Beleg oder die Reise selbst */
export function workTarget(w: WorkItem): string[] {
  return [{ trip: '/fahrtauftraege', document: '/belege', journey: '/reisen' }[w.kind], w.id];
}

/** Wohin die Taste führt */
export function workLink(w: WorkItem): string[] {
  if (w.step === 'strecke') return ['/streckenplanung'];
  if (w.step === 'abrechnen') return ['/fahrtauftraege/monatsrechnung'];
  return w.step === 'erfassen' ? ['/fahrtauftraege', w.id, 'rueckerfassung'] : workTarget(w);
}
