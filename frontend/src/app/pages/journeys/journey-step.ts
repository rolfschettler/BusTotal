import { DocumentTypeValue, JourneyDocument } from '../../core/document.service';
import { JourneyState, JourneyTripOrderRow, QuoteStatus, RouteCheck } from '../../core/journey.service';

/** Ist der letzte Reisetag vorbei? Dann ergibt eine weitere Strecke keinen Sinn mehr. */
export function isOver(j: { date_from: string | null; date_to: string | null }): boolean {
  const last = j.date_to ?? j.date_from;
  return !!last && last < new Date().toLocaleDateString('sv-SE');
}

/** Die eine Taste im Kasten „Nächster Schritt“ von Reise und Beleg. */
export interface StepAction {
  /**
   * `quote`: Angebot oder Auftrag aus den Strecken erstellen, aktualisieren oder neu fassen; `order` und `invoice`: Folgebeleg aus
   * `documentId`; `link`: dorthin wechseln; `copy`: die geplante Strecke auf die übrigen Busse kopieren; `take`: Angaben aus der Rückerfassung in die Rechnung übernehmen; die übrigen gibt es nur im Entwurf eines Belegs.
   */
  kind: 'customer' | 'price' | 'save' | 'copy' | 'finalize' | 'quote' | 'order' | 'invoice' | 'link' | 'take';
  label: string;
  icon: string;
  documentId?: string;
  link?: string[];
  queryParams?: Record<string, string>;
  fragment?: string;
}

export interface Step {
  text: string;
  action?: StepAction;
  /** Es ist nichts mehr zu tun */
  done?: boolean;
}

export interface StepData {
  id: string;
  state?: JourneyState;
  /** Reise aus einzelnen Fahrten */
  collection?: boolean;
  sections: { id?: string; title?: string; by_route?: boolean; bus_no?: number | null; ride?: { id: string; pricing: string } | null }[];
  documents: JourneyDocument[];
  trip_order_list: JourneyTripOrderRow[];
  quote: QuoteStatus;
  route_check?: RouteCheck[];
}

export interface StepRights {
  /** Planen (Administrator, Disponent) */
  plan: boolean;
  /** Rechnungen festschreiben, Zahlungen buchen (Administrator, Buchhaltung) */
  book: boolean;
}

/** Tasten nennen immer, was sie öffnen, nie nur „Entwurf“ oder „Öffnen“ */
const NOUNS: Partial<Record<DocumentTypeValue, string>> = {
  angebot: 'Angebot', auftragsbestaetigung: 'Auftragsbestätigung', anzahlung: 'Anzahlungsrechnung', rechnung: 'Rechnung',
};

const NAMES: Partial<Record<DocumentTypeValue, string>> = {
  angebot: 'Das Angebot', auftragsbestaetigung: 'Die Auftragsbestätigung', anzahlung: 'Die Anzahlungsrechnung', rechnung: 'Die Rechnung',
};

const isOpen = (d: JourneyDocument) => d.payment_state === 'offen' || d.payment_state === 'teilweise';

/** Das festgeschriebene Angebot, das ein neuer Entwurf ersetzen wird; bis dahin gilt es weiter. */
export function replacedBy(draft: JourneyDocument, documents: JourneyDocument[]): JourneyDocument | undefined {
  return draft.status === 'entwurf' && draft.type === 'angebot'
    ? [...documents].reverse().find((d) => d.type === draft.type && d.status === 'festgeschrieben' && !d.cancelled) : undefined;
}

/** Zu bezahlen, aber noch nicht beim Kunden */
const isUnsent = (d: JourneyDocument) => isOpen(d) && !d.sent_at;

/** Erst verschicken, dann auf das Geld warten. `here`: Der Beleg ist gerade offen, das Häkchen steht rechts. */
export function sendStep(d: Pick<JourneyDocument, 'id' | 'type' | 'number'>, here = false): Step {
  return here
    ? { text: `Schicken Sie die ${NOUNS[d.type]} dem Kunden und setzen Sie danach rechts das Häkchen „An den Kunden verschickt“.` }
    : { text: `${NAMES[d.type]} ${d.number} ist noch nicht verschickt. Schicken Sie sie dem Kunden und setzen Sie dort das Häkchen.`,
        action: { kind: 'link', label: `${NOUNS[d.type]} öffnen`, icon: 'bi-arrow-right-circle', link: ['/belege', d.id] } };
}

/** Zahlung zu einer festgeschriebenen Rechnung oder Anzahlungsrechnung */
export function paymentStep(d: Pick<JourneyDocument, 'id' | 'type' | 'number' | 'payment_state'>, book: boolean): Step {
  const action = (label: string): StepAction | undefined =>
    book ? { kind: 'link', label, icon: 'bi-cash-coin', link: ['/belege', d.id], fragment: 'zahlungen' } : undefined;
  const who = book ? '' : ' Das bucht Administrator oder Buchhaltung.';
  if (d.payment_state === 'guthaben') {
    return { text: `Der Kunde hat ein Guthaben. Zahlen Sie es zurück und tragen Sie die Rückzahlung ein.${who}`, action: action('Rückzahlung erfassen') };
  }
  if (d.payment_state === 'offen' || d.payment_state === 'teilweise') {
    return {
      text: `${NAMES[d.type]} ${d.number} ist noch nicht ${d.payment_state === 'teilweise' ? 'ganz ' : ''}bezahlt. Tragen Sie die Zahlung ein, sobald das Geld da ist.${who}`,
      action: action('Zahlung erfassen'),
    };
  }
  return { text: 'Die Rechnung ist bezahlt. Es ist nichts mehr zu tun.', done: true };
}

/** Etwas passt nicht zusammen: sagen, was, und zur Lösung führen. */
export function conflictStep(journey: string, c: RouteCheck): Step {
  return c.kind === 'rueckfahrt_fehlt'
    ? { text: 'Im Auftrag geht die Reise hin und zurück, geplant ist nur die Hinfahrt.',
        action: { kind: 'link', label: 'Rückfahrt ergänzen', icon: 'bi-arrow-left-right', link: ['/streckenplanung'], queryParams: { journey, section: c.section_id, return: '1' } } }
    : { text: `${c.label}: Eingetragen ist ${c.entered} Uhr, nach der Strecke ist es frühestens ${c.planned} Uhr. Passen Sie die Zeiten im Fahrtauftrag an.`,
        action: { kind: 'link', label: 'Fahrtauftrag öffnen', icon: 'bi-bus-front', link: ['/fahrtauftraege', c.order_id!] } };
}

/** Reise aus einzelnen Fahrten: Was fehlt noch, bevor es einen Preis geben kann? */
function rideStep(j: StepData): Step | null {
  if (!j.sections.length) return { text: 'Tragen Sie die erste Fahrt ein.', action: { kind: 'link', label: 'Fahrt hinzufügen', icon: 'bi-plus-lg', link: ['/reisen', j.id, 'fahrt'] } };
  const open = j.quote.sections.filter((s) => s.state === 'ohne_preis').map((s) => s.id);
  const s = j.sections.find((x) => open.includes(x.id!));
  if (!s) return null;
  if (s.ride?.pricing === 'fest') {
    return { text: `Bei „${s.title}“ fehlt noch der Preis.`, action: { kind: 'link', label: 'Fahrt öffnen', icon: 'bi-pencil', link: ['/reisen', j.id, 'fahrt', s.id!] } };
  }
  if (j.sections.some((x) => x.ride?.id === s.ride?.id && !open.includes(x.id!))) {
    return { text: `Bus ${s.bus_no} hat bei „${s.title}“ noch keine Strecke. Fährt er dieselbe, kopieren Sie sie. Sonst planen Sie seine eigene mit dem Stift in der Zeile.`, action: { kind: 'copy', label: 'Strecke kopieren', icon: 'bi-copy' } };
  }
  return { text: `Planen Sie die Strecke für „${s.title}“ (Bus ${s.bus_no}), dann lässt sich der Preis rechnen.`, action: { kind: 'link', label: 'Strecke planen', icon: 'bi-signpost-split', link: ['/streckenplanung'], queryParams: { journey: j.id, section: s.id! } } };
}

/**
 * Wie es mit der Reise weitergeht. Eine Regel für die Reise und alle ihre Belege, damit überall derselbe Schritt steht: Strecken,
 * Angebot, Auftragsbestätigung, Fahrtaufträge (deren Schritt nennt der Server), Rechnung, Zahlung. Abgesagte Reisen haben keinen.
 */
export function journeyStep(j: StepData, rights: StepRights): Step | null {
  if (j.state === 'abgesagt') return null;
  const docs = j.documents.filter((d) => !d.cancelled && d.type !== 'gutschrift');
  const last = (type: DocumentTypeValue) => [...docs].reverse().find((d) => d.type === type && d.status === 'festgeschrieben');
  if (j.state === 'abgeschlossen') {
    return { done: true, text: last('rechnung')
      ? 'Die Fahrt ist vorbei und die Rechnung bezahlt. Es ist nichts mehr zu tun.'
      : 'Der Kunde hat abgelehnt, der Vorgang ist erledigt. Meldet er sich doch noch, tragen Sie im Angebot einen Kontakt ein.' };
  }

  const q = j.quote;
  if (j.collection && rights.plan && !q.locked) {
    const open = rideStep(j);
    if (open) return open;
  }
  if (!docs.length) {
    if (!rights.plan) return { text: 'Die Reise wird noch geplant.' };
    if (j.collection) {
      return { text: 'Erstellen Sie das Angebot. Fehlt noch eine Fahrt, zum Beispiel ein Ausflug, fügen Sie sie vorher hinzu. Hat der Kunde schon zugesagt, nehmen Sie oben „Ohne Angebot bestätigen“.', action: { kind: 'quote', label: 'Angebot erstellen', icon: 'bi-file-earmark-text' } };
    }
    if (!j.sections.length) {
      return { text: 'Fügen Sie die erste Strecke hinzu.', action: { kind: 'link', label: 'Strecke hinzufügen', icon: 'bi-plus-lg', link: ['/streckenplanung'], queryParams: { journey: j.id } } };
    }
    const unplanned = q.sections.find((s) => s.state === 'ohne_preis');
    const bus = j.sections.find((s) => s.id === unplanned?.id && s.by_route);
    if (unplanned && bus && q.sections.some((s) => s.state !== 'ohne_preis')) {
      return { text: `Bus ${bus.bus_no} hat noch keine Strecke. Fährt er dieselbe, kopieren Sie sie. Sonst planen Sie seine eigene mit dem Stift in der Zeile.`, action: { kind: 'copy', label: 'Strecke kopieren', icon: 'bi-copy' } };
    }
    if (unplanned) {
      return { text: 'Planen Sie zuerst die Strecke, dann lässt sich der Preis rechnen.', action: { kind: 'link', label: 'Strecke planen', icon: 'bi-signpost-split', link: ['/streckenplanung'], queryParams: { journey: j.id, section: unplanned.id } } };
    }
    if (j.sections.some((s) => s.by_route)) {
      return { text: 'Die Strecke ist geplant. Erstellen Sie das Angebot. Hat der Kunde schon zugesagt, nehmen Sie oben „Ohne Angebot bestätigen“.', action: { kind: 'quote', label: 'Angebot erstellen', icon: 'bi-file-earmark-text' } };
    }
    return { text: 'Erstellen Sie das Angebot. Fehlt noch eine Strecke, zum Beispiel die Rückfahrt, fügen Sie sie vorher hinzu.', action: { kind: 'quote', label: 'Angebot erstellen', icon: 'bi-file-earmark-text' } };
  }

  // Ein Entwurf wird leicht vergessen: Er geht allem anderen vor
  // (außer der Rechnung, solange eine Fahrt nicht erfasst ist: Vorher lässt sie sich nicht festschreiben)
  const tripsOpen = !!last('auftragsbestaetigung') && j.trip_order_list.some((t) => !t.cancelled_at && t.status !== 'erledigt');
  const draft = [...docs].reverse().find((d) => d.status === 'entwurf' && !(tripsOpen && d.type === 'rechnung'));
  if (draft) {
    if (draft.id === q.draft_id && q.pending > 0 && rights.plan) {
      const name = draft.type === 'angebot' ? 'Angebot' : 'Auftrag';
      return { text: `Sie haben ${j.collection ? 'Fahrten' : 'Strecken'} geändert. ${NAMES[draft.type]} zeigt das noch nicht.`, action: { kind: 'quote', label: `${name} aktualisieren`, icon: 'bi-arrow-repeat' } };
    }
    const it = draft.type === 'angebot' ? 'es' : 'sie';
    const valid = replacedBy(draft, docs);
    // „Stornieren und neu“: Bis der neue Auftrag fest ist, gilt keiner
    const old = draft.type === 'auftragsbestaetigung' ? [...j.documents].reverse().find((d) => d.type === draft.type && d.cancelled) : undefined;
    // Rechnungen schreiben nur Administrator und Buchhaltung fest
    const own = rights.book || (rights.plan && ['angebot', 'auftragsbestaetigung'].includes(draft.type));
    return {
      text: `${old ? `${old.number} ist storniert, es gibt noch keinen gültigen Auftrag. ` : ''}${valid ? `Das neue Angebot zu ${valid.number}` : NAMES[draft.type]} ist noch nicht festgeschrieben. ${own ? `Öffnen Sie ${it}, prüfen Sie die Positionen und schreiben Sie ${it} fest.` : 'Das machen Administrator oder Buchhaltung.'}`,
      action: { kind: 'link', label: `${NOUNS[draft.type] ?? 'Beleg'} öffnen`, icon: 'bi-arrow-right-circle', link: ['/belege', draft.id] },
    };
  }

  // Strecken nach dem Festschreiben geändert: Der Kunde muss die neue Fassung bekommen
  if (q.pending > 0 && rights.plan && q.action === 'new_offer') {
    return { text: 'Sie haben die Reise geändert. Das festgeschriebene Angebot nennt noch den alten Stand; bearbeiten Sie es, damit der Kunde den neuen bekommt.', action: { kind: 'quote', label: 'Angebot bearbeiten', icon: 'bi-pencil' } };
  }

  const invoice = last('rechnung');
  if (invoice) return isUnsent(invoice) ? sendStep(invoice) : paymentStep(invoice, rights.book);

  const order = last('auftragsbestaetigung');
  if (order) {
    const advance = last('anzahlung');
    if (advance && isUnsent(advance)) return sendStep(advance);
    const trips = j.trip_order_list.filter((t) => !t.cancelled_at);
    const todo = trips.filter((t) => t.next_step?.label && ['umplanen', 'einteilen', 'ausgeben', 'erfassen'].includes(t.next_step.step));
    // Vor der Fahrt gehen Widersprüche zwischen Auftrag, Strecke und Uhrzeiten vor, danach zählt, was gefahren wurde
    if (rights.plan && trips.length && todo[0]?.next_step?.step !== 'erfassen') {
      const conflict = j.route_check?.find((c) => c.kind === 'rueckfahrt_fehlt' && !q.locked) ?? j.route_check?.find((c) => c.kind === 'zu_knapp');
      if (conflict) return conflictStep(j.id, conflict);
    }
    if (todo.length) {
      const { step, text, label } = todo[0].next_step!;
      // Die Taste nennt, was sie öffnet. Was dort zu tun ist, steht im Satz.
      const then = step === 'ausgeben' ? ' Geben Sie ihn an den Fahrer aus.' : step === 'umplanen' ? ' Planen Sie Bus oder Fahrer um.' : '';
      const which = trips.length > 1 ? `Fahrtauftrag „${todo[0].title}“ (Bus ${todo[0].bus_no}): ` : 'Fahrtauftrag: ';
      const more = todo.length > 1 ? ` Danach ${todo.length === 2 ? 'ein weiterer' : `${todo.length - 1} weitere`}.` : '';
      return { text: `${which}${text.replace(/\.?$/, '.')}${then}${more}`, action: { kind: 'link', label: step === 'erfassen' ? label! : 'Fahrtauftrag öffnen', icon: 'bi-bus-front', link: ['/fahrtauftraege', todo[0].id, ...(step === 'erfassen' ? ['rueckerfassung'] : [])] } };
    }
    if (advance && isOpen(advance)) return paymentStep(advance, rights.book);
    // Beim Fahrer: sagen, ab wann es weitergeht, und dorthin führen
    const waiting = trips.filter((t) => t.next_step?.report_from).sort((a, b) => a.next_step!.report_from!.localeCompare(b.next_step!.report_from!))[0];
    if (waiting && trips.every((t) => t.status === 'ausgegeben' || t.status === 'erledigt')) {
      const { report_from, report_open } = waiting.next_step!;
      return report_open
        ? { text: 'Die Fahrt hat begonnen. Sie können die Rückerfassung schon eintragen, danach kommt die Rechnung.',
            action: { kind: 'link', label: 'Rückerfassen', icon: 'bi-clipboard-check', link: ['/fahrtauftraege', waiting.id, 'rueckerfassung'] } }
        : { text: `Der Auftrag ist beim Fahrer. Ab dem ${report_from!.split('-').reverse().join('.')} tragen Sie im Fahrtauftrag die Rückerfassung ein, danach kommt die Rechnung.`,
            action: { kind: 'link', label: 'Fahrtauftrag öffnen', icon: 'bi-bus-front', link: ['/fahrtauftraege', waiting.id] } };
    }
    if (trips.some((t) => t.status !== 'erledigt')) {
      return { text: trips.every((t) => t.status === 'ausgegeben' || t.status === 'erledigt')
        ? 'Der Fahrer hat seinen Auftrag. Nach der Fahrt tragen Sie die Rückerfassung ein.'
        : 'Die Disposition plant noch Bus, Fahrer und Uhrzeiten.' };
    }
    return { text: trips.length ? 'Die Fahrt ist rückerfasst. Erstellen Sie die Rechnung.' : 'Erstellen Sie die Rechnung.',
      action: { kind: 'invoice', label: 'Rechnung erstellen', icon: 'bi-receipt', documentId: order.id } };
  }

  const offer = last('angebot');
  if (!offer) return { text: 'Alle Belege sind storniert. Erstellen Sie bei Bedarf einen neuen.' };
  return { text: 'Hat der Kunde zugesagt? Dann erstellen Sie die Auftragsbestätigung. Mit dem Festschreiben entstehen die Fahrtaufträge.',
    action: { kind: 'order', label: 'Auftragsbestätigung erstellen', icon: 'bi-arrow-right-circle', documentId: offer.id } };
}
