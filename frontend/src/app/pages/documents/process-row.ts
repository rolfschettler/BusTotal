import { Process, ProcessDocument, ProcessTripOrder } from '../../core/process.service';
import { formatAmount } from './document-calc';

/** Eine Zeile einer Spalte: erledigt, offen (zu tun), überfällig oder nur zur Info. */
export type Tone = 'done' | 'todo' | 'danger' | 'muted';

export interface CellLine {
  text: string;
  tone?: Tone;
  /** Ziel beim Klick (Beleg oder Fahrtauftrag) */
  link?: string[];
  /** Belegnummer: hier werden Suchtreffer markiert */
  number?: string;
}

export interface NextStep {
  /** Satz über der Taste, z. B. ab wann der Schritt geht */
  text?: string;
  label: string;
  link: string[];
  queryParams?: Record<string, string>;
  fragment?: string;
}

export interface Rights {
  /** Planen und disponieren (Administrator, Disponent) */
  plan: boolean;
  /** Festschreiben und Zahlungen buchen (Administrator, Buchhaltung) */
  book: boolean;
}

/** Leere Spalte: Der Beleg kommt noch. Gibt es schon einen späteren, kommt er nicht mehr, ebenso bei einem beendeten Vorgang. */
function empty(p: Process, skipped = '', later: string[] = []): CellLine[] {
  const text = later.some((type) => valid(p, type).length) ? skipped : p.state === 'laufend' ? 'noch nicht erstellt' : '–';
  return [{ text, tone: 'muted' }];
}
const TYPE_LABELS: Record<string, string> = {
  angebot: 'Angebot', auftragsbestaetigung: 'Auftragsbestätigung', anzahlung: 'Anzahlung', rechnung: 'Rechnung', gutschrift: 'Stornorechnung',
};
const ORDER_STATES: Record<ProcessTripOrder['status'], { text: string; tone: Tone }> = {
  entwurf: { text: 'unvollständig', tone: 'todo' },
  disponiert: { text: 'geplant', tone: 'todo' },
  ausgegeben: { text: 'ausgegeben', tone: 'done' },
  erledigt: { text: 'rückerfasst', tone: 'done' },
};

/** Zu bezahlen, aber das Häkchen „an den Kunden verschickt“ fehlt */
const isUnsent = (d: ProcessDocument) => !d.sent_at && (d.payment?.state === 'offen' || d.payment?.state === 'teilweise');

export function shortDate(iso: string | null): string {
  return iso ? `${iso.slice(8, 10)}.${iso.slice(5, 7)}.${iso.slice(0, 4)}` : '';
}

function valid(p: Process, type: string): ProcessDocument[] {
  return p.documents.filter((d) => d.type === type && !d.cancelled);
}

function docLink(d: { id: string }): string[] {
  return ['/belege', d.id];
}

/** Kopfzeile eines Belegs (Nummer oder „Entwurf“) mit Datum und Betrag darunter. */
function documentLines(d: ProcessDocument): CellLine[] {
  const head: CellLine = d.status === 'entwurf'
    ? { text: 'Entwurf', tone: 'todo', link: docLink(d) }
    : { text: d.number ?? '', number: d.number ?? '', tone: 'done', link: docLink(d) };
  const details = [shortDate(d.document_date), formatAmount(d.gross_total)].filter(Boolean).join(' · ');
  return [head, { text: details, tone: 'muted' }];
}

/** Die gültigen Belege einer Art: der neueste ausführlich, dazu Hinweise auf weitere und stornierte. */
function typeCell(p: Process, type: string): CellLine[] {
  const docs = valid(p, type);
  const cancelled = p.documents.filter((d) => d.type === type && d.cancelled);
  const lines = docs.length ? documentLines(docs[docs.length - 1]) : [];
  for (const d of docs.slice(0, -1).reverse()) lines.push({ text: d.number ?? 'weiterer Entwurf', number: d.number ?? undefined, tone: 'muted', link: docLink(d) });
  for (const d of cancelled.slice(-1)) lines.push({ text: `${d.number} ${d.replaced ? 'ersetzt' : 'storniert'}`, number: d.number ?? '', tone: 'muted', link: docLink(d) });
  return lines;
}

export function offerCell(p: Process): CellLine[] {
  const lines = typeCell(p, 'angebot');
  const contact = valid(p, 'angebot').at(-1)?.contact;
  if (contact) {
    const when = shortDate(contact.contacted_on);
    if (contact.result === 'abgesagt') lines.push({ text: `Kunde hat abgesagt (${when})`, tone: 'muted' });
    else if (contact.result === 'zugesagt') lines.push({ text: `Kunde hat zugesagt (${when})`, tone: 'done' });
    else lines.push({ text: `Kontakt ${when}${contact.follow_up_on ? `, nachfassen ${shortDate(contact.follow_up_on)}` : ''}`, tone: 'muted' });
  }
  return lines.length ? lines : empty(p, 'ohne Angebot', ['auftragsbestaetigung', 'anzahlung', 'rechnung']);
}

export function orderCell(p: Process): CellLine[] {
  const lines = typeCell(p, 'auftragsbestaetigung');
  return lines.length ? lines : empty(p, 'ohne Auftrag', ['anzahlung', 'rechnung']);
}

/** Eine Anzahlungsrechnung: Nummer, darunter Betrag und Zahlstand. */
function advanceLines(d: ProcessDocument): CellLine[] {
  const pay = d.payment;
  const head: CellLine = !pay ? { text: 'Entwurf', tone: 'todo', link: docLink(d) }
    : { text: d.number ?? '', number: d.number ?? '', tone: pay.overdue ? 'danger' : 'done', link: docLink(d) };
  const state = !pay ? null : pay.state === 'bezahlt' ? 'bezahlt' : pay.state === 'erledigt' ? 'verrechnet' : pay.state === 'guthaben' ? `Guthaben ${formatAmount(pay.credit)}`
    : (pay.overdue ? 'überfällig' : 'noch nicht bezahlt') + (pay.state === 'teilweise' ? `, offen ${formatAmount(pay.open)}` : '');
  const lines: CellLine[] = [head, { text: `Anzahlung · ${formatAmount(d.gross_total)}`, tone: 'muted' }];
  if (isUnsent(d)) lines.push({ text: 'noch nicht verschickt', tone: 'todo' });
  // Eigene Zeile: In einer schmalen Spalte würde sonst gerade der Zahlstand abgeschnitten
  if (state) lines.push({ text: state, tone: pay?.overdue ? 'danger' : 'muted' });
  return lines;
}

/** Die Fahrt ist vorbei und eingeteilt: Jetzt zählt nur noch die Rückerfassung, auch wenn der Auftrag nie ausgegeben wurde (Regel im Server: TripAttention) */
function driven(o: ProcessTripOrder, today: string): boolean {
  const end = o.date_to ?? o.date_from;
  return o.status !== 'erledigt' && !!end && end < today && (!!o.external_company || (!!o.vehicle && o.drivers.length > 0));
}

export function tripCell(p: Process, today = new Date().toLocaleDateString('sv-SE')): CellLine[] {
  const orders = p.trip_orders.filter((o) => !o.cancelled);
  if (!orders.length) {
    return p.trip_orders.length ? [{ text: 'abgesagt', tone: 'muted' }] : empty(p, 'ohne Fahrtauftrag', ['rechnung']);
  }
  const who = (o: ProcessTripOrder) => [o.vehicle ?? o.external_company, ...o.drivers].filter(Boolean).join(' · ');
  const link = (o: ProcessTripOrder) => ['/fahrtauftraege', o.id];

  if (orders.length === 1) {
    const o = orders[0];
    const state = ORDER_STATES[o.status];
    const lines: CellLine[] = [{ text: `${o.number ?? 'Fahrtauftrag'} ${state.text}`, number: o.number ?? undefined, tone: state.tone, link: link(o) }];
    if (who(o)) lines.push({ text: who(o), tone: 'muted' });
    return lines;
  }

  // Mehrere Busse: zuerst der Stand aller zusammen, dann die ersten beiden mit Bus und Fahrer
  const count = (status: ProcessTripOrder['status']) => orders.filter((o) => o.status === status).length;
  const todo = orders.filter((o) => o.status === 'entwurf' && !driven(o, today)).length;
  const past = orders.filter((o) => driven(o, today)).length;
  const summary: CellLine = past && past + count('erledigt') === orders.length
    ? { text: `${count('erledigt')} von ${orders.length} rückerfasst`, tone: 'todo' }
    : todo
    ? { text: `${orders.length - todo} von ${orders.length} geplant`, tone: 'todo' }
    : count('disponiert')
      ? { text: `${orders.length} geplant, ${count('disponiert')} nicht ausgegeben`, tone: 'todo' }
      : { text: `${orders.length} × ${count('erledigt') === orders.length ? 'rückerfasst' : 'ausgegeben'}`, tone: 'done' };
  const lines: CellLine[] = [{ ...summary }];
  for (const o of orders.slice(0, 2)) {
    lines.push({ text: who(o) || `${o.number ?? 'Fahrtauftrag'} offen`, tone: 'muted', link: link(o) });
  }
  if (orders.length > 2) lines.push({ text: `+ ${orders.length - 2} weitere`, tone: 'muted' });
  return lines;
}

/** Die Rechnung, darunter die Anzahlungen. Solange es nur Anzahlungen gibt, stehen sie oben und die Schlussrechnung als offen. */
export function invoiceCell(p: Process): CellLine[] {
  const docs = valid(p, 'rechnung');
  const lines = typeCell(p, 'rechnung');
  const latest = docs[docs.length - 1];
  const pay = latest?.payment;
  if (pay) {
    if (pay.state === 'bezahlt') lines[0] = { ...lines[0], text: `${latest.number} bezahlt` };
    else if (pay.overdue) lines[0] = { ...lines[0], text: `${latest.number} überfällig`, tone: 'danger' };
    else lines[0] = { ...lines[0], tone: 'todo' };
    if (isUnsent(latest)) lines.splice(2, 0, { text: 'noch nicht verschickt', tone: 'todo' });
    if (pay.state === 'guthaben') lines.splice(2, 0, { text: `Guthaben ${formatAmount(pay.credit)}`, tone: 'muted' });
    else if (pay.state !== 'bezahlt') lines.splice(2, 0, { text: `offen ${formatAmount(pay.open)}`, tone: pay.overdue ? 'danger' : 'muted' });
  }
  const advances = valid(p, 'anzahlung').flatMap(advanceLines);
  if (advances.length) return latest ? [...lines, ...advances] : [...advances, { text: 'Schlussrechnung noch nicht erstellt', tone: 'muted' }, ...lines];
  return lines.length ? lines : empty(p);
}

/**
 * Was an diesem Vorgang als Nächstes zu tun ist, passend zu den Rechten; sonst null. Eine Rechnung lässt sich erst festschreiben, wenn
 * alle Fahrten erfasst sind: Bis dahin geht die Fahrt ihrem Entwurf vor. Reihenfolge: offener Entwurf, offene
 * Rechnung, Fahrtaufträge nach dem Auftrag, überfällige Anzahlung, Rückerfassung einer laufenden oder kommenden Fahrt (mit Datum), Rechnung zum Auftrag (nach der Fahrt),
 * Auftragsbestätigung zum Angebot.
 */
export function nextStep(p: Process, rights: Rights, today: string): NextStep | null {
  // Geld des Kunden auf einer stornierten Rechnung oder nach einer Absage: Das sieht sonst niemand mehr (Regel im Server: ProcessAttention::refunds)
  const refund = p.documents.find((d) => Number(d.payment?.paid) > 0
    && (d.payment!.state === 'storniert' || (p.state === 'abgesagt' && d.type === 'anzahlung' && !d.payment!.settled_by)));
  if (refund && rights.book) return { text: `${refund.payment!.state === 'storniert' ? `${TYPE_LABELS[refund.type]} storniert` : 'Reise abgesagt'}, ${formatAmount(refund.payment!.paid)} zurückzahlen`, label: 'Rückzahlung erfassen', link: docLink(refund), fragment: 'zahlungen' };
  if (p.state !== 'laufend') return null;
  const docs = p.documents.filter((d) => !d.cancelled && d.type !== 'gutschrift');
  const orders = p.trip_orders.filter((o) => !o.cancelled);

  const tripsOpen = orders.some((o) => o.status !== 'erledigt');
  const held = tripsOpen ? docs.find((d) => d.type === 'rechnung' && d.status === 'entwurf') : undefined;
  const draft = [...docs].reverse().find((d) => d.status === 'entwurf' && !(tripsOpen && d.type === 'rechnung'));
  if (draft) {
    const type = TYPE_LABELS[draft.type];
    const own = rights.book || (rights.plan && ['angebot', 'auftragsbestaetigung'].includes(draft.type));
    // Die Taste öffnet nur, festgeschrieben wird erst im Beleg
    return { text: `Noch Entwurf${own ? ': prüfen und festschreiben' : ''}`, label: `${type} öffnen`, link: docLink(draft) };
  }
  if (!docs.length) {
    if (p.kind !== 'journey' || !rights.plan) return null;
    return p.sections_count
      ? { text: 'Fahrt geplant, Angebot fehlt noch', label: 'Angebot erstellen', link: ['/reisen', p.id] }
      : { text: 'Noch keine Fahrt eingetragen', label: 'Fahrt hinzufügen', link: ['/reisen', p.id, 'fahrt'] };
  }

  const pay = (d: ProcessDocument): NextStep => ({ label: 'Zahlung erfassen', link: docLink(d), fragment: 'zahlungen' });
  const unsent = docs.find((d) => d.type === 'rechnung' && isUnsent(d)) ?? docs.find((d) => d.type === 'anzahlung' && isUnsent(d));
  if (unsent) return { text: 'Noch nicht an den Kunden verschickt', label: unsent.type === 'rechnung' ? 'Rechnung öffnen' : 'Anzahlungsrechnung öffnen', link: docLink(unsent) };
  const openInvoice = docs.find((d) => d.type === 'rechnung' && d.payment && d.payment.state !== 'bezahlt');
  if (openInvoice && rights.book) {
    return openInvoice.payment!.state === 'guthaben' ? { text: `Guthaben: ${formatAmount(openInvoice.payment!.credit)} zurückzahlen`, ...pay(openInvoice), label: 'Rückzahlung erfassen' } : pay(openInvoice);
  }

  const confirmed = docs.some((d) => d.type === 'auftragsbestaetigung');
  if (confirmed && rights.plan) {
    const target = (list: ProcessTripOrder[]) => (list.length === 1 ? { link: ['/fahrtauftraege', list[0].id] } : { link: ['/fahrtauftraege'], queryParams: { journey_id: p.id } });
    const todo = orders.filter((o) => o.status === 'entwurf' && !driven(o, today));
    // Den Auftrag gibt es schon: Die Taste öffnet ihn, der Satz darüber nennt, was darin zu tun ist
    const label = (list: ProcessTripOrder[]) => (list.length === 1 ? 'Fahrtauftrag öffnen' : 'Fahrtaufträge öffnen');
    // Dieselbe Regel wie in der Liste der Fahrtaufträge: Auch ein ausgegebener Auftrag kann wieder zu tun sein
    const replan = orders.filter((o) => o.step === 'umplanen');
    if (replan.length) return { text: 'Umplanen: doppelt verplant, abwesend oder gesperrt', label: label(replan), ...target(replan) };
    if (todo.length) {
      const missing = [...new Set(todo.flatMap((o) => o.missing ?? []))].join(', ');
      return { text: missing ? `Noch einzutragen: ${missing}` : 'Es fehlen noch Angaben', label: label(todo), ...target(todo) };
    }
    const planned = orders.filter((o) => o.status === 'disponiert' && !driven(o, today));
    if (planned.length) return { text: 'Fertig geplant, noch nicht an den Fahrer ausgegeben', label: label(planned), ...target(planned) };
    const changed = orders.filter((o) => o.step === 'informieren');
    if (changed.length) return { text: 'Nach dem Ausgeben geändert: neu drucken und Fahrer informieren', label: label(changed), ...target(changed) };
  }
  // Rückerfassen darf auch die Buchhaltung
  const away = confirmed && (rights.plan || rights.book)
    ? orders.filter((o) => o.status === 'ausgegeben' || driven(o, today)).sort((a, b) => (a.date_from ?? '').localeCompare(b.date_from ?? '')) : [];
  const report = (o: ProcessTripOrder, text: string): NextStep => ({ text, label: 'Fahrt rückerfassen', link: ['/fahrtauftraege', o.id, 'rueckerfassung'] });
  const back = away.find((o) => (o.date_to ?? o.date_from ?? today) < today);
  if (back) return report(back, 'Die Fahrt ist vorbei');

  const overdue = docs.find((d) => d.type === 'anzahlung' && d.payment?.overdue);
  if (overdue && rights.book) return pay(overdue);

  // Beim Fahrer: Möglich ist die Rückerfassung ab dem ersten Fahrttag, vorher steht der Tag da. Sind noch Busse zu planen, geht das vor.
  const next = away.find((o) => o.date_from);
  if (next && orders.every((o) => o.status === 'ausgegeben' || o.status === 'erledigt')) {
    return next.date_from! <= today
      ? report(next, 'Unterwegs, Rückerfassung schon möglich')
      : { text: `Beim Fahrer, Rückerfassung ab ${shortDate(next.date_from)}`, label: 'Fahrtauftrag öffnen', link: ['/fahrtauftraege', next.id] };
  }

  const order = docs.find((d) => d.type === 'auftragsbestaetigung');
  const travelled = (p.date_to ?? p.date_from ?? today) < today;
  if (order && travelled && !docs.some((d) => d.type === 'rechnung') && (rights.plan || rights.book)) {
    return { label: 'Rechnung erstellen', link: docLink(order) };
  }

  const offer = [...docs].reverse().find((d) => d.type === 'angebot');
  if (offer && !confirmed && !docs.some((d) => d.type === 'rechnung')) {
    // Bestätigt wird erst, wenn der Kunde zugesagt hat; bis dahin führt die Taste zum Angebot mit den Kontakten
    return offer.contact?.result === 'zugesagt'
      ? { text: 'Kunde hat zugesagt', label: 'Auftrag bestätigen', link: docLink(offer) }
      : { ...(p.attention.follow_up.some((f) => f.kind === 'angebot') ? {} : { text: 'Wartet auf die Antwort des Kunden' }), label: 'Angebot öffnen', link: docLink(offer) };
  }

  if (held) return { text: 'Die Rechnung wartet auf die Rückerfassung', label: 'Rechnung öffnen', link: docLink(held) };

  return null;
}

/**
 * Alles erledigt: sagt es und nennt, wann der Vorgang von selbst zu „Abgeschlossen“ wandert (der Tag nach dem letzten Reisetag, Regel
 * im Server: Journey::billedRule). Null: Es fehlt noch etwas, auch wenn dieser Benutzer dafür keinen Schritt hat.
 */
export function doneText(p: Process, today: string): string | null {
  if (p.state === 'abgeschlossen') return 'Alles erledigt';
  const invoices = valid(p, 'rechnung');
  const end = p.date_to ?? p.date_from;
  if (p.state !== 'laufend' || !end || end < today || !invoices.length) return null;
  if (invoices.some((d) => d.status === 'entwurf' || d.payment?.state !== 'bezahlt')) return null;
  if (p.trip_orders.some((o) => !o.cancelled && o.status !== 'erledigt')) return null;
  const next = new Date(`${end}T12:00:00`);
  next.setDate(next.getDate() + 1);
  return `Alles erledigt. Ab ${end === today ? 'morgen' : `dem ${shortDate(next.toLocaleDateString('sv-SE'))}`} unter „Abgeschlossen“.`;
}

/** Der Kunde ist dran: Die Rechnung ist gestellt und noch offen. Überfällig oder bald fällig meldet schon das Nachfassen. */
export function waitText(p: Process): string | null {
  if (p.state !== 'laufend') return null;
  const open = valid(p, 'rechnung').find((d) => d.payment?.state === 'offen' || d.payment?.state === 'teilweise');
  if (!open) return null;
  return `Wartet auf Zahlung${open.due_date ? `, fällig am ${shortDate(open.due_date)}` : ''}`;
}

/** Ziel beim Klick auf die Zeile: die Reise, ohne Reise der neueste gültige Beleg. */
export function processLink(p: Process): string[] {
  if (p.kind === 'journey') return ['/reisen', p.id];
  const latest = [...p.documents].reverse().find((d) => !d.cancelled && d.type !== 'gutschrift') ?? p.documents[p.documents.length - 1];
  return latest ? docLink(latest) : ['/belege'];
}
