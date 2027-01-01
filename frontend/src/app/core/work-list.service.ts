import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { TripStep, billingQuery } from './trip-order.service';

/** Eine Aufgabe der Startseite: zu einer Fahrt, zu einem Beleg oder zu einer Reise ohne Beleg. */
export interface WorkItem {
  kind: 'trip' | 'document' | 'journey';
  /** Fahrtauftrag, Beleg oder Reise */
  id: string;
  title: string;
  number: string | null;
  customer: string | null;
  /** nur bei einer Fahrt */
  customer_id?: string | null;
  date_from: string | null;
  date_to: string | null;
  /** nur bei mehreren Bussen in der Reise, z. B. „Bus 2“ */
  bus?: string | null;
  /** mehr als 1: gleichnamige regelmäßige Fahrten, die zusammen abgerechnet werden */
  count: number;
  /** „fahrt“: Reise ohne Fahrt, die Taste öffnet gleich „Fahrt hinzufügen“ */
  step: TripStep | 'beleg' | 'fahrt';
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
  /** davon doppelt verplant, abwesend oder gesperrt */
  later_replan?: number;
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

export function workQuery(w: WorkItem) {
  return billingQuery(w.step, w.customer_id, w.date_from);
}

/** Wohin die Taste führt */
export function workLink(w: WorkItem): string[] {
  if (w.step === 'fahrt') return ['/reisen', w.id, 'fahrt'];
  if (w.step === 'abrechnen') return ['/fahrtauftraege/monatsrechnung'];
  return w.step === 'erfassen' ? ['/fahrtauftraege', w.id, 'rueckerfassung'] : workTarget(w);
}
