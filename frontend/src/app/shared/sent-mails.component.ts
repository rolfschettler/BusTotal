import { DatePipe } from '@angular/common';
import { Component, input } from '@angular/core';
import { SentMail } from '../core/mail.service';

/** Versandverlauf am Beleg und am Fahrtauftrag: wann, an wen, von wem und ob es geklappt hat. Reine Anzeige. */
@Component({
  selector: 'app-sent-mails',
  imports: [DatePipe],
  template: `
    @if (mails().length) {
      <h2>E-Mails</h2>
      <ul class="list-unstyled small mb-0">
        @for (m of mails(); track m.id) {
          <li class="mb-2 text-break">
            <div>{{ m.at | date: 'dd.MM.yyyy, HH:mm' }} Uhr@if (m.by) {, {{ m.by }}}</div>
            <div>an {{ m.to.join(', ') }}</div>
            @switch (m.state) {
              @case ('gesendet') {
                <div class="text-body-secondary"><i class="bi bi-check-lg text-success me-1" aria-hidden="true"></i>{{ m.mode === 'live' ? 'Verschickt' + (m.format ? ' als ' + m.format : '') : m.mode === 'test' ? 'Probebetrieb: ging nur an die Testadresse' + (m.format ? ', als ' + m.format : '') : 'Probebetrieb: nicht wirklich verschickt' }}</div>
              }
              @case ('sendet') { <div class="text-body-secondary">Wird gerade gesendet</div> }
              @case ('fehler') { <div class="text-danger"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Nicht verschickt: {{ m.error }}</div> }
              @case ('unklar') { <div class="text-warning-emphasis"><i class="bi bi-question-lg me-1" aria-hidden="true"></i>Unklar, ob sie hinausging. Bitte im Postfach nachsehen.</div> }
            }
          </li>
        }
      </ul>
    }
  `,
})
export class SentMailsComponent {
  mails = input.required<SentMail[]>();
}
