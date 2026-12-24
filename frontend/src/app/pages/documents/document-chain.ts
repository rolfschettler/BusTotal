import type { ChainDocument, DocumentTypeValue } from '../../core/document.service';
import { LineStep } from '../../shared/route-line.component';
import { formatAmount } from './document-calc';
import { DocumentAction } from './document-next-action';

/**
 * Führung für Belege ohne Reise: Linienplan und „Nächster Schritt“ aus der Belegkette. Belege einer Reise nutzen `documentLine`
 * und `documentNextAction`. Die Reihenfolge der Schritte ist dieselbe wie in der Vorgangsliste (`nextStep` in process-row.ts).
 */

const NAMES: Partial<Record<DocumentTypeValue, string>> = {
  angebot: 'Das Angebot', auftragsbestaetigung: 'Die Auftragsbestätigung', anzahlung: 'Die Anzahlungsrechnung', rechnung: 'Die Rechnung',
};

/** Was erst nach dem Festschreiben geht: Ein vergessener Entwurf soll auffallen. */
const AFTER_FINALIZE: Partial<Record<DocumentTypeValue, string>> = {
  angebot: 'Erst danach können Sie die Auftragsbestätigung erstellen.',
  auftragsbestaetigung: 'Erst danach können Sie Anzahlung oder Rechnung erstellen.',
  anzahlung: 'Erst danach können Sie die Zahlung buchen, und erst dann zieht die Rechnung die Anzahlung ab.',
  rechnung: 'Erst danach können Sie Zahlungen buchen.',
};

export function finalizeText(type: DocumentTypeValue): string {
  return `Prüfen Sie die Positionen und schreiben Sie den Beleg fest. ${AFTER_FINALIZE[type] ?? ''}`.trim();
}

/** Gültige Belege des Vorgangs: ohne Stornorechnungen und Storniertes */
const validDocs = (chain: ChainDocument[]) => chain.filter((d) => !d.cancelled && d.type !== 'gutschrift');
const last = (docs: ChainDocument[], type: DocumentTypeValue) => [...docs].reverse().find((d) => d.type === type);
const isRejected = (docs: ChainDocument[]) =>
  last(docs, 'angebot')?.contact_result === 'abgesagt' && !docs.some((d) => d.type === 'auftragsbestaetigung' || d.type === 'rechnung');

/**
 * Haltestellen des Vorgangs. Er beginnt mit dem ersten Beleg, den es gibt: Eine von Hand angelegte Rechnung hat kein Angebot.
 * Die Anzahlung ist freiwillig und erscheint nur, wenn es sie gibt. Ist eine spätere Haltestelle erreicht, gelten die früheren
 * als erledigt.
 */
export function chainLine(chain: ChainDocument[]): LineStep[] {
  const docs = validDocs(chain);
  const final = docs.filter((d) => d.status === 'festgeschrieben');
  const has = (type: DocumentTypeValue) => final.some((d) => d.type === type);
  const known = (type: DocumentTypeValue) => chain.some((d) => d.type === type);
  const paid = (type: DocumentTypeValue) =>
    has(type) && docs.filter((d) => d.type === type).every((d) => d.payment?.state === 'bezahlt' || d.payment?.state === 'erledigt');

  const stops: { label: string; reached: boolean }[] = [];
  if (known('angebot')) stops.push({ label: 'Angebot', reached: has('angebot') });
  if (known('angebot') || known('auftragsbestaetigung')) stops.push({ label: 'Auftrag', reached: has('auftragsbestaetigung') });
  if (docs.some((d) => d.type === 'anzahlung')) stops.push({ label: 'Anzahlung bezahlt', reached: paid('anzahlung') });
  stops.push({ label: 'Rechnung', reached: has('rechnung') }, { label: 'Rechnung bezahlt', reached: paid('rechnung') });

  const done = stops.map((s) => s.reached).lastIndexOf(true);
  const running = docs.length > 0 && !isRejected(docs);
  return stops.map((s, i) => ({ label: s.label, state: i <= done ? 'done' : i === done + 1 && running ? 'current' : 'open' }));
}

export interface ChainStep {
  text: string;
  action?: DocumentAction;
  /** Der Vorgang ist erledigt, es gibt keinen nächsten Schritt */
  done?: boolean;
}

export interface ChainSituation {
  /** Festschreiben und Zahlungen buchen (Administrator, Buchhaltung) */
  canBook: boolean;
  /** Die Fahrt ist vorbei, oder der Beleg nennt kein Datum */
  tripOver: boolean;
}

/** Wie es an einem festgeschriebenen Beleg ohne Reise weitergeht: hier, oder auf einem anderen Beleg der Kette. */
export function chainStep(chain: ChainDocument[], currentId: string, s: ChainSituation): ChainStep | null {
  const docs = validDocs(chain);
  const step = (text: string, action: Omit<DocumentAction, 'text'>): ChainStep => ({ text, action: { ...action, text } });
  const open = (d: ChainDocument, label: string, text: string, fragment?: string) =>
    step(text, { kind: 'open', label, icon: 'bi-arrow-right-circle', target: { id: d.id, fragment } });
  const pay = (d: ChainDocument, label: string, text: string): ChainStep => {
    if (!s.canBook) return { text: `${text} Das bucht Administrator oder Buchhaltung.` };
    return d.id === currentId ? step(text, { kind: 'pay', label, icon: 'bi-cash-coin' }) : open(d, label, text, 'zahlungen');
  };

  const advance = last(docs, 'anzahlung');
  const advanceOpen = advance?.payment?.state === 'offen' || advance?.payment?.state === 'teilweise';

  // Ein Rechnungsentwurf lässt sich erst festschreiben, wenn die Anzahlung geklärt ist: Dann geht die Zahlung vor.
  const draft = [...docs].reverse().find((d) => d.status === 'entwurf');
  if (draft && !(draft.type === 'rechnung' && advanceOpen)) {
    return open(draft, 'Entwurf öffnen', `${NAMES[draft.type]} ist noch ein Entwurf. Öffnen Sie den Entwurf und schreiben Sie ihn fest. ${AFTER_FINALIZE[draft.type] ?? ''}`.trim());
  }

  const invoices = docs.filter((d) => d.type === 'rechnung');
  if (invoices.length && !draft) {
    const due = invoices.find((d) => d.payment && d.payment.state !== 'bezahlt');
    if (!due) return { text: 'Die Rechnung ist bezahlt. Es ist nichts mehr zu tun.', done: true };
    const p = due.payment!;
    if (p.state === 'guthaben') return pay(due, 'Rückzahlung erfassen', 'Der Kunde hat ein Guthaben. Zahlen Sie es zurück und tragen Sie die Rückzahlung ein.');
    return pay(due, 'Zahlung erfassen', p.state === 'teilweise'
      ? `Von der Rechnung sind ${formatAmount(p.open)} noch offen. Tragen Sie die Zahlung ein, sobald das Geld da ist.`
      : `Die Rechnung über ${formatAmount(p.billed)} ist noch nicht bezahlt. Tragen Sie die Zahlung ein, sobald das Geld da ist.`);
  }

  if (advance?.payment && advanceOpen) {
    const p = advance.payment;
    return pay(advance, 'Zahlung erfassen', p.state === 'teilweise'
      ? `Von der Anzahlung sind ${formatAmount(p.open)} noch offen. Tragen Sie die Zahlung ein, sobald das Geld da ist.`
      : `Die Anzahlung über ${formatAmount(p.billed)} ist noch nicht bezahlt. Tragen Sie die Zahlung ein, sobald das Geld da ist.`);
  }

  const order = last(docs, 'auftragsbestaetigung');
  if (order) {
    const text = [
      advance ? 'Die Anzahlung ist bezahlt.' : '',
      s.tripOver ? 'Erstellen Sie die Rechnung.' : 'Nach der Fahrt erstellen Sie die Rechnung.',
      !advance && !s.tripOver && order.id === currentId ? 'Vorher können Sie eine Anzahlung verlangen (Taste oben rechts), das ist freiwillig.' : '',
    ].filter(Boolean).join(' ');
    return order.id === currentId
      ? step(text, { kind: 'invoice', label: 'Rechnung erstellen', icon: 'bi-arrow-right-circle' })
      : open(order, 'Auftragsbestätigung öffnen', text);
  }

  const offer = last(docs, 'angebot');
  if (!offer) return null;
  if (isRejected(docs)) {
    return { text: 'Der Kunde hat abgesagt, der Vorgang ist erledigt. Meldet er sich doch noch, tragen Sie unten einen Kontakt ein.', done: true };
  }
  const text = offer.contact_result === 'zugesagt'
    ? 'Der Kunde hat zugesagt. Erstellen Sie die Auftragsbestätigung.'
    : 'Hat der Kunde zugesagt? Dann erstellen Sie die Auftragsbestätigung.';
  return offer.id === currentId
    ? step(text, { kind: 'order', label: 'Auftragsbestätigung erstellen', icon: 'bi-arrow-right-circle' })
    : open(offer, 'Angebot öffnen', text);
}
