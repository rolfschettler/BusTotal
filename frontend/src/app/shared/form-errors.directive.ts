import { Directive, ElementRef, afterRender, contentChildren, effect, inject, input, model, untracked } from '@angular/core';
import { AbstractControl, NgControl } from '@angular/forms';

type Field = HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement;

/** Text zu einer Prüfung im Browser. Hat das Feld einen eigenen Text in der Vorlage, gilt dieser. */
export function controlErrorText(control: Pick<AbstractControl, 'errors'>): string {
  const e = control.errors ?? {};
  if (e['required']) return 'Bitte ausfüllen.';
  if (e['email']) return 'Bitte eine gültige E-Mail-Adresse angeben.';
  if (e['min']) return `Bitte mindestens ${number(e['min'].min)} eingeben.`;
  if (e['max']) return `Bitte höchstens ${number(e['max'].max)} eingeben.`;
  if (e['minlength']) return `Bitte mindestens ${e['minlength'].requiredLength} Zeichen eingeben.`;
  if (e['maxlength']) return `Bitte höchstens ${e['maxlength'].requiredLength} Zeichen eingeben.`;
  return 'Bitte diese Eingabe prüfen.';
}

const number = (n: number) => n.toLocaleString('de-DE');

/** Feldname wie beim Server: "legs.0.times.2.km". Ohne Pfad ([formControl], einzelnes ngModel) die id des Felds. */
export function errorKeys(path: readonly string[] | null, field: { id: string; dataset: DOMStringMap }): string[] {
  return [field.dataset['field'], path?.length ? path.join('.') : undefined, field.id].filter((k): k is string => !!k);
}

/**
 * Markiert in einem Formular jedes fehlerhafte Feld rot, mit dem Grund darunter, und springt zum ersten. Einmal am <form>:
 *
 *   <form [formGroup]="form" [(appFormErrors)]="fieldErrors" [submitted]="formSubmitted()">
 *
 * `fieldErrors` sind die Fehler je Feld (vom Server über `fieldErrors(err)` oder selbst geprüft). Heißt ein Feld im Browser anders
 * als beim Server, steht der Name des Servers in `data-field`. Mit `submitted` kommen die Prüfungen im Browser dazu.
 * Sobald sich der Wert des Felds ändert, ist sein Fehler weg, auch wenn ihn die Seite ändert (Bis folgt Von). Wird eine Zeile
 * entfernt oder eingefügt, bleibt der Fehler an seinem Feld. Fällt eine Pflicht aus anderem Grund weg: `#errors="appFormErrors"` und
 * `errors.clear('name')`. Mit `[(notice)]="message"` verschwindet auch die Meldung oben, sobald alle Felder berichtigt sind. Regel: docs/ClaudeCodePatterns/EditFormPattern.md.
 */
@Directive({
  selector: 'form[appFormErrors]',
  exportAs: 'appFormErrors',
  host: { '(input)': 'changed($event)', '(change)': 'changed($event)', '(submit)': 'jump = true' },
})
export class FormErrorsDirective {
  errors = model<Record<string, string>>({}, { alias: 'appFormErrors' });
  submitted = input(false);
  /** Meldung über dem Formular (Text oder `{ ok, text }`), die auf die markierten Felder verweist */
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  notice = model<any>(null);
  /** Die Meldung, die zu den jetzigen Fehlern gehört */
  private raised: unknown = null;

  private form = inject<ElementRef<HTMLFormElement>>(ElementRef).nativeElement;
  private controls = contentChildren(NgControl, { descendants: true });
  private hosts = contentChildren<NgControl, ElementRef<HTMLElement>>(NgControl, { descendants: true, read: ElementRef });
  /** Von hier gesetzte Markierungen, damit nur sie wieder verschwinden */
  private marks = new Map<Field, { text: string; box: HTMLElement | null; hidden: HTMLElement | null }>();
  protected jump = false;
  /** Fehler, die nach einer Eingabe übrig sind: Beim Tippen darf die Seite nie zum nächsten Feld springen */
  private rest: Record<string, string> | null = null;
  /** Zu welchem Feld jeder Fehler gehört. Der Name allein genügt nicht: „times.3.km“ ist nach dem Entfernen einer Zeile ein anderes Feld. */
  private owners: { control: AbstractControl; slot: number; key: string; value: unknown }[] = [];
  private bound: Record<string, string> | null = null;

  constructor() {
    effect(() => {
      const errors = this.errors();
      const submitted = this.submitted();
      if (errors !== this.rest && (Object.keys(errors).length || submitted)) this.jump = true;
    });
    afterRender({ write: () => untracked(() => this.update()) });
  }

  protected changed(event: Event) {
    const target = event.target as Node;
    const errors = this.errors();
    const hit = this.hosts().findIndex((h) => h.nativeElement.contains(target));
    const keys = hit < 0 ? [] : this.keysOf(hit).filter((k) => k in errors);
    if (keys.length) this.clear(...keys);
  }

  /** Fehler wegnehmen, ohne zu einem anderen Feld zu springen */
  clear(...keys: string[]) {
    this.keep(Object.fromEntries(Object.entries(this.errors()).filter(([k]) => !keys.includes(k))));
  }

  private keep(rest: Record<string, string>) {
    this.rest = rest;
    this.errors.set(rest);
  }

  /** Neue Fehler ihren Feldern zuordnen; bei bekannten prüfen, ob das Feld noch da ist, anders heißt oder einen neuen Wert hat. */
  private follow(): Record<string, string> {
    const errors = this.errors();
    if (errors !== this.bound && errors !== this.rest) {
      this.owners = this.controls().flatMap((c, i) => {
        const keys = this.keysOf(i);
        const slot = keys.findIndex((k) => errors[k]);
        return slot < 0 || !c.control ? [] : [{ control: c.control, slot, key: keys[slot], value: c.control.value }];
      });
      this.bound = errors;
      return errors;
    }
    this.bound = errors;
    const owned = new Set(this.owners.map((o) => o.key));
    const next = Object.fromEntries(Object.entries(errors).filter(([k]) => !owned.has(k)));
    this.owners = this.owners.flatMap((o) => {
      const i = this.controls().findIndex((c) => c.control === o.control);
      if (i < 0 || !errors[o.key] || o.control.value !== o.value) return [];
      const key = this.keysOf(i)[o.slot] ?? o.key;
      next[key] = errors[o.key];
      return [{ ...o, key }];
    });
    const same = Object.keys(next).length === Object.keys(errors).length && Object.keys(next).every((k) => next[k] === errors[k]);
    if (same) return errors;
    this.keep(next);
    this.bound = next;
    return next;
  }

  private keysOf(i: number): string[] {
    return errorKeys(this.controls()[i].path, this.hosts()[i].nativeElement);
  }

  private update() {
    const errors = this.follow();
    const wanted = new Map<Field, { text: string; server: boolean }>();
    this.controls().forEach((c, i) => {
      const host = this.hosts()[i].nativeElement;
      const field = host.matches('input, select, textarea') ? (host as Field) : host.querySelector<Field>('input, select, textarea');
      if (!field) return;
      const key = this.keysOf(i).find((k) => errors[k]);
      // Bausteine mit eigener Anzeige (Zeitpunkt, Auswahl) zeigen ihren Fehler selbst
      const own = field !== host && !!host.querySelector('.is-invalid') && !this.marks.has(field);
      if (own) return;
      if (key) wanted.set(field, { text: errors[key], server: true });
      else if (this.submitted() && c.invalid && c.control) wanted.set(field, { text: controlErrorText(c.control), server: false });
    });

    for (const [field, mark] of [...this.marks]) {
      if (wanted.get(field)?.text === mark.text) continue;
      mark.box?.remove();
      mark.hidden?.classList.remove('d-none');
      if (!wanted.has(field)) {
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
      }
      this.marks.delete(field);
    }
    for (const [field, { text, server }] of wanted) {
      field.classList.add('is-invalid');
      if (!this.marks.has(field)) this.mark(field, text, server);
    }

    this.settleNotice(wanted.size > 0 || Object.keys(errors).length > 0);

    if (!this.jump) return;
    this.jump = false;
    const first = this.form.querySelector<HTMLElement>('.is-invalid:not(:disabled)');
    // Nach dem Bildlauf zur Meldung oben, damit das Feld zu sehen ist
    if (first) setTimeout(() => {
      first.focus({ preventScroll: true });
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  }

  /** Alles berichtigt: Die Meldung dazu stimmt nicht mehr. Erfolgsmeldungen und spätere Meldungen bleiben. */
  private settleNotice(faulty: boolean) {
    const notice = this.notice();
    if (faulty) this.raised = typeof notice === 'string' || notice?.ok === false ? notice : null;
    else if (this.raised !== null) {
      if (notice === this.raised) this.notice.set(null);
      this.raised = null;
    }
  }

  private mark(field: Field, text: string, server: boolean) {
    field.setAttribute('aria-invalid', 'true');
    const group = field.closest<HTMLElement>('.input-group') ?? field;
    const parent = group.parentElement!;
    const given = parent.querySelector<HTMLElement>(':scope > .invalid-feedback, .input-group > .invalid-feedback');
    const givenText = given?.textContent?.trim();
    // Der Text der Vorlage passt: bei Prüfungen im Browser immer, beim Server nur, wenn er dasselbe sagt
    if (given && givenText && (!server || givenText === text)) {
      this.marks.set(field, { text, box: null, hidden: null });
      return;
    }
    given?.classList.add('d-none');
    const box = document.createElement('div');
    box.className = 'invalid-feedback d-block';
    box.textContent = text;
    group.after(box);
    this.marks.set(field, { text, box, hidden: given ?? null });
  }
}
