import { DocumentTypeValue } from '../../core/document.service';
import { Step } from '../journeys/journey-step';

export interface DraftSituation {
  type: DocumentTypeValue;
  dirty: boolean;
  hasCustomer: boolean;
  canFinalize: boolean;
  /** Reise, deren Strecken sich seit der Berechnung des Entwurfs geändert haben */
  outdatedJourney: string | null;
  /** In keiner Position steht ein Preis */
  noPrice: boolean;
  /** Entwurf aus „Stornieren und neu“ */
  restarted?: boolean;
}

/** Was erst nach dem Festschreiben geht: Ein vergessener Entwurf soll auffallen. */
const AFTER: Partial<Record<DocumentTypeValue, string>> = {
  angebot: 'Erst danach können Sie die Auftragsbestätigung erstellen.',
  auftragsbestaetigung: 'Damit entstehen die Fahrtaufträge, und Sie können Bus und Fahrer einteilen.',
  anzahlung: 'Erst danach können Sie die Zahlung erfassen, und erst dann zieht die Rechnung die Anzahlung ab.',
  rechnung: 'Erst danach können Sie Zahlungen erfassen.',
};

/** Der nächste Schritt in einem Entwurf. Nach dem Festschreiben gilt der Schritt der Reise (`journeyStep`). */
export function draftStep(s: DraftSituation): Step {
  if (!s.hasCustomer) return { text: 'Wählen Sie den Kunden.', action: { kind: 'customer', label: 'Kunden wählen', icon: 'bi-arrow-down' } };
  if (s.dirty) return { text: 'Speichern Sie Ihre Änderungen.', action: { kind: 'save', label: 'Speichern', icon: 'bi-check-lg' } };
  if (s.outdatedJourney) {
    return { text: 'Die Strecken der Reise haben sich geändert, dieser Entwurf zeigt das noch nicht. Aktualisieren Sie ihn auf der Reise.',
      action: { kind: 'link', label: 'Reise öffnen', icon: 'bi-arrow-right-circle', link: ['/reisen', s.outdatedJourney] } };
  }
  if (s.noPrice) return { text: 'Tragen Sie bei den Positionen den Preis ein.', action: { kind: 'price', label: 'Preis eintragen', icon: 'bi-arrow-down' } };
  if (!s.canFinalize) return { text: 'Der Beleg ist fertig zum Festschreiben. Das machen Administrator oder Buchhaltung.' };
  const after = AFTER[s.type];
  if (s.restarted) {
    return { text: `Ändern Sie, was anders werden soll, und schreiben Sie den Beleg fest. ${after ?? ''}`.trim(), action: { kind: 'finalize', label: 'Festschreiben', icon: 'bi-lock' } };
  }
  return { text: `Prüfen Sie die Positionen und schreiben Sie den Beleg fest. ${after ?? ''}`.trim(), action: { kind: 'finalize', label: 'Festschreiben', icon: 'bi-lock' } };
}
