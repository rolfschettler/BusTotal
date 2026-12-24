import { DocumentJourney } from '../../core/document.service';

/** Die eine Taste im Kasten „Nächster Schritt“ eines Belegs, mit dem Satz dazu (Formular-Muster, „Nächster Schritt“). */
export interface DocumentAction {
  kind: 'customer' | 'save' | 'finalize' | 'order' | 'trips' | 'pay' | 'invoice' | 'open';
  label: string;
  icon: string;
  text: string;
  /** nur bei `open`: der Beleg, auf dem es weitergeht */
  target?: { id: string; fragment?: string };
}

export interface DocumentSituation {
  type: string;
  draft: boolean;
  /** Storniert, oder ein Planungsbeleg einer abgesagten Reise */
  blocked: boolean;
  dirty: boolean;
  hasCustomer: boolean;
  canFinalize: boolean;
  /** Rechnungsentwurf: Anzahlung oder Rückerfassung noch zu klären, Festschreiben geht noch nicht */
  finalizeBlocked: boolean;
  /** Fahrt ins Ausland noch nicht aufgeteilt: nichts gesperrt, aber „Nächster Schritt“ führt nicht zum Festschreiben */
  abroadOpen: boolean;
  canPlan: boolean;
  /** Zum Angebot gibt es noch keine Auftragsbestätigung */
  orderMissing: boolean;
  tripOrders: DocumentJourney['trip_orders'] | null | undefined;
  paymentState: string | null | undefined;
}

export function documentNextAction(s: DocumentSituation): DocumentAction | null {
  if (s.blocked) return null;
  if (s.draft) {
    if (!s.hasCustomer) return { kind: 'customer', label: 'Kunden wählen', icon: 'bi-arrow-down', text: 'Wählen Sie den Kunden.' };
    if (s.dirty) return { kind: 'save', label: 'Speichern', icon: 'bi-check-lg', text: 'Speichern Sie Ihre Änderungen.' };
    return s.canFinalize && !s.finalizeBlocked && !s.abroadOpen ? { kind: 'finalize', label: 'Festschreiben', icon: 'bi-lock', text: 'Prüfen Sie die Positionen und schreiben Sie den Beleg fest.' } : null;
  }
  if (s.type === 'angebot' && s.orderMissing) {
    return { kind: 'order', label: 'Auftragsbestätigung erstellen', icon: 'bi-arrow-right-circle', text: 'Hat der Kunde zugesagt? Dann erstellen Sie die Auftragsbestätigung.' };
  }
  const o = s.tripOrders;
  if (s.type === 'auftragsbestaetigung' && s.canPlan && o) {
    if (o.to_plan > 0) {
      const one = o.to_plan === 1;
      return { kind: 'trips', label: 'Fahrer/Fahrzeug disponieren', icon: 'bi-bus-front',
        text: one ? 'Weisen Sie dem Fahrtauftrag Fahrzeug und Fahrer zu.' : `${o.to_plan} Fahrtaufträge brauchen noch Fahrzeug und Fahrer.` };
    }
    if (o.planned > 0) {
      const one = o.planned === 1;
      return { kind: 'trips', label: one ? 'Fahrtauftrag ausgeben' : 'Fahrtaufträge ausgeben', icon: 'bi-bus-front',
        text: one ? 'Der Fahrtauftrag ist geplant. Geben Sie ihn aus, wenn der Fahrer ihn bekommen soll.' : `${o.planned} Fahrtaufträge sind geplant und noch nicht ausgegeben.` };
    }
  }
  if (s.canFinalize && (s.paymentState === 'offen' || s.paymentState === 'teilweise')) {
    return { kind: 'pay', label: 'Zahlung erfassen', icon: 'bi-cash-coin', text: 'Tragen Sie den Zahlungseingang ein, sobald das Geld da ist.' };
  }
  if (s.canFinalize && s.paymentState === 'guthaben') {
    return { kind: 'pay', label: 'Rückzahlung erfassen', icon: 'bi-cash-coin', text: 'Die Rechnung weist ein Guthaben aus. Zahlen Sie es zurück und tragen Sie die Rückzahlung ein.' };
  }
  return null;
}
