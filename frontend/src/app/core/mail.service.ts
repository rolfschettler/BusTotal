import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';

/** Eine Mail zu einem Beleg oder Fahrtauftrag, wie sie im Verlauf steht */
export interface SentMail {
  id: string;
  at: string;
  to: string[];
  subject: string;
  /** unklar: Die Verbindung brach mitten im Senden ab */
  state: 'sendet' | 'gesendet' | 'fehler' | 'unklar';
  /** test: ging an die Testadresse des Servers; log: nur vorgetäuscht */
  mode: 'live' | 'test' | 'log';
  error: string | null;
  by: string | null;
}

export interface MailRecipient {
  email: string;
  label: string;
  greeting: string;
}

/** Vorschlag des Servers für das Versandfenster */
export interface MailDraft {
  /** setup: Das Postfach fehlt noch; off: Der Betreiber hat den Versand auf diesem Server nicht eingeschaltet */
  status: 'ready' | 'setup' | 'off';
  can_setup: boolean;
  mode: 'live' | 'test' | 'log' | 'off';
  test_to: string | null;
  copy_to: string | null;
  last: SentMail | null;
  subject: string;
  body: string;
  to: string;
  greeting: string;
  recipients: MailRecipient[];
  attachments: { name: string; kind: 'pdf' | 'zugferd' | 'xml' }[];
  /** Beschriftung des Häkchens, wenn beim Kunden oder Fahrer noch keine Adresse steht */
  save_to: string | null;
  note: string | null;
}

export interface MailInput {
  /** Kennung dieses Versands: Kommt dieselbe noch einmal an, sendet der Server nicht doppelt */
  request_id: string;
  to: string;
  subject: string;
  body: string;
  save_address: boolean;
}

/** Was verschickt wird: bestimmt die Adresse beim Server */
export type MailSubject = { kind: 'documents' | 'trip-orders'; id: string };

export interface MailText {
  subject: string;
  body: string;
}

export interface MailSettings {
  from_address: string | null;
  from_name: string | null;
  host: string;
  port: number;
  username: string | null;
  copy_to: string | null;
  signature: string;
  templates: Record<string, MailText>;
  configured: boolean;
  mode: 'live' | 'test' | 'log' | 'off';
  test_to: string | null;
  kinds: { value: string; label: string; default: MailText; placeholders: { value: string; label: string }[] }[];
}

@Injectable({ providedIn: 'root' })
export class MailService {
  private http = inject(HttpClient);

  draft(s: MailSubject) {
    return this.http.get<MailDraft>(`/api/${s.kind}/${s.id}/mail`);
  }
  send(s: MailSubject, input: MailInput) {
    return this.http.post<{ message: string; mails: SentMail[] }>(`/api/${s.kind}/${s.id}/mail`, input);
  }
  /** Der Anhang zum Ansehen. Beim Fahrtauftrag gilt das nicht als neuer Ausdruck. */
  attachment(s: MailSubject) {
    return this.http.get(`/api/${s.kind}/${s.id}/pdf`, { responseType: 'blob', params: s.kind === 'trip-orders' ? { ansehen: 1 } : {} });
  }

  settings() {
    return this.http.get<MailSettings>('/api/settings/mail');
  }
  saveSettings(data: object) {
    return this.http.put<MailSettings>('/api/settings/mail', data);
  }
  /** to: Empfänger der Testmail; null, wenn der Server selbst bestimmt, wohin sie geht */
  test(to: string | null) {
    return this.http.post<{ ok: boolean; message: string }>('/api/settings/mail/test', { to });
  }
}
