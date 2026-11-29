import { Component } from '@angular/core';
import { RouterLink, RouterLinkActive } from '@angular/router';

/** Die zwei Ansichten unter „Belege“: je Fahrt eine Zeile (Vorgänge) oder je Beleg eine Zeile. */
@Component({
  selector: 'app-documents-view-switch',
  imports: [RouterLink, RouterLinkActive],
  host: { class: 'btn-group', role: 'group', 'aria-label': 'Ansicht der Belege' },
  template: `
    <a class="btn btn-outline-secondary" routerLink="/belege" routerLinkActive="active" [routerLinkActiveOptions]="{ exact: true }"
       ariaCurrentWhenActive="page">Vorgänge</a>
    <a class="btn btn-outline-secondary" routerLink="/belege/einzeln" routerLinkActive="active" ariaCurrentWhenActive="page">Einzelne Belege</a>
  `,
})
export class DocumentsViewSwitchComponent {}
