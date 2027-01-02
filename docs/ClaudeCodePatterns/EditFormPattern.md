# CodePattern: Bearbeiten-/Anlegen-Formular (verbindlicher Standard)

Das Muster für **jedes** Formular in BusTotal. Abweichungen nur nach Absprache mit dem Nutzer und mit Eintrag in diesem Dokument.
Stand 2026-11-28 (zweiter Entwurf, Vorlage `docs/redesign/vorschlag-2.html`).
**Ausgelegt für große PC-Bildschirme** (Maßstab 1920 × 1080). Mobile Seiten kommen erst mit dem Fahrerportal.

**Lebende Referenz:** `frontend/src/app/pages/customers/customer-form.component.(ts|html)`.
**Vorlage zum Kopieren:** `EditFormTemplate.html`. **Globale Optik:** `frontend/src/styles/_edit-form.scss` (`EditFormTemplate.scss` ist eine Kopie).
Grundwerte (Schrift, Farben, Tasten, Felder, Meldungen): `frontend/src/styles.scss`. **Kein eigenes CSS pro Seite, keine festen Farben.**

## So entsteht ein neues Formular (ohne Designentscheidungen)

1. `EditFormTemplate.html` kopieren, Feldnamen und Texte ersetzen.
2. Komponente: `host: { class: 'form-page form-page-record' }` (viele Felder) oder `'form-page'` (wenige Felder, schmal).
3. Route: `canDeactivate: [unsavedGuard]`; in der Komponente `canLeave = useFormPage({ unsaved, save })` (`core/form-page.ts`).
4. Felder in Abschnitte gliedern, Abschnitte auf zwei Spalten verteilen.
5. Hilfetext ergänzen, `ng build` und Tests müssen laufen.

Wer ein Designproblem findet, behebt es **hier im Muster**, nicht in einem einzelnen Formular.

## Aufbau

```
.form-head     [‹ Zurück]  Titel  [Zustand]                      .head-actions: Aktionen und nächster Schritt
               .form-meta: Zeile mit den wichtigsten Angaben (Fahrtauftrag, Rückerfassung: zusätzlich .form-subject, groß: Fahrt und Bus)
               Vorgang mit Kunde (Beleg, Reise, Fahrtauftrag): immer <app-customer-line>, der Name führt zum Kunden
.app-tabs      Reiter, falls es mehrere Bereiche gibt
<form class="form-area">   Abschnitte untereinander: Überschrift links, Felder rechts
.form-bar      dunkle Speicherleiste, nur bei ungespeicherten Änderungen
```

- **Nur ein Rückweg:** „Zurück“ oben im Kopf. `back()` ruft nur `BackNavigation.back('/liste')`; die Rückfrage kommt von `canLeave`.
- **Tasten haben genau zwei Plätze, auf jeder Seite dieselben:**
  1. `.head-actions` oben rechts: alles, was man mit dem Datensatz tun kann. Reihenfolge von links: seltene Nebenwege, weitere Aktionen,
     **Drucken**, ganz rechts die gefüllte Taste (nur auf Seiten ohne Kasten „Nächster Schritt“).
  2. Kasten „Nächster Schritt“ (nur bei Vorgängen mit Ablauf): **nur** die eine gefüllte Taste, direkt neben dem Satz.
  Höchstens **eine** Taste der Seite ist gefüllt (`btn-primary`): die, die jetzt dran ist. Keine steht doppelt da. Ausnahme ist nur die Speicherleiste unten.
- **Beschriftung:** Eine Taste nennt, was sie öffnet oder tut („Rechnung öffnen“, „Angebot festschreiben“), nie nur „Entwurf öffnen“ oder „Öffnen“.
  Ohne Zusatz geht es nur, wenn die Seite selbst der Gegenstand ist („Drucken“, „Festschreiben“ im Beleg).
- **Eine Hilfe je Seitenkopf:** `<app-help-link>` neben Titel und Zustand, nie zusätzlich bei den Tasten.
- **Infospalte** (`.form-cols` mit `<aside class="form-side">`) nur, wo es Angaben oder Hinweise gibt (Nummern, Dubletten,
  Summen, Verweise, Löschen).
- Abschnitt = `<section class="form-section"><h2 class="section-title">…</h2><div class="row g-2">…</div></section>`.
  Ab 1600 px steht die Überschrift links. Breite Inhalte (Tabellen): zusätzlich `.form-section-wide`.
  Seiten ohne Eingabefelder: `.form-section-full` (volle Breite, Überschrift bleibt links), eine kurze Erklärung steht dann als `.small.text-body-secondary` unter der Überschrift. Beispiel: Datensicherung.
  `.form-columns` und `.form-col` sind nur noch Gliederung ohne eigene Darstellung.
- Keine Rahmen um Abschnitte, keine grauen Hintergründe hinter Formularen.

## Kernblock

Die Felder, auf die es bei einem Vorgang ankommt, stehen **ganz oben** in einem eigenen Abschnitt
`<section class="form-section form-core">`: getönt, Beschriftung fett, Felder größer (kommt aus dem Muster, keine eigenen Klassen je Feld).

- Nur die Kernfelder, höchstens zwei Zeilen. Alles Weitere folgt in den normalen Abschnitten.
- Ein Formular hat höchstens einen Kernblock. Stammdaten-Formulare brauchen ihn nur, wenn der Nutzer Kernfelder benennt.
- Welche Felder Kernfelder sind, entscheidet der Nutzer. Bisher: Beleg „Kunde und Reise“ (Kunde, Abreise, Rückkehr);
  Fahrtauftrag „Einteilung“ (Beginn, Ende, Abfahrt, Fahrzeug, Fahrer 1, Personen);
  Rückerfassung (Datum, Bus, Fahrer, Kunde): nur Anzeige, deshalb als `.sheet-facts` statt mit Feldern.

## Nächster Schritt

Hat ein Vorgang einen Ablauf (Kasten mit Linienplan), muss der Benutzer von dort aus weiterkommen: Neben dem Satz „Nächster Schritt“
(`.next-step`) steht **genau eine Taste, gefüllt**, die ihn ausführt (zum fehlenden Feld springen, speichern, ausgeben, festschreiben). **Alles andere
steht oben rechts** in `.head-actions`, ungefüllt, auch „Drucken“. Ist eine dieser Aktionen selbst der nächste Schritt, steht sie nur im Kasten. **Ausnahme „Drucken“: immer oben rechts, nie im Kasten**, auch wenn gerade gedruckt werden soll; dann sagt es der Satz im Kasten.
Was noch nicht oder nicht mehr sinnvoll ist, fehlt. Leere Pflichtfelder werden nicht vorsorglich markiert, die Taste springt zum ersten.
(Entscheidung des Nutzers, 2026-12-29; ersetzt die Regel „Drucken im Kasten ganz links“.)
Umgesetzt im Fahrtauftrag (`nextStepAction`), im Beleg (`documentNextAction`, ohne Reise `chainStep`), in der Reise (`journeyStep`) und in der
Rückerfassung (`reportAction`).

**Geht der nächste Schritt erst später** (Rückerfassung vor dem Fahrttag), fehlt die Taste nie stillschweigend: Der Satz nennt den Tag und was
danach kommt, die Taste steht gesperrt mit dem Datum daneben („Rückerfassen ab 01.01.2027“, `NextAction.later`).

## Feld, Taste, Anzeige

Der Benutzer muss auf einen Blick sehen, was er ändern, was er anklicken und was er nur lesen kann:

| Art | Aussehen |
|---|---|
| **Eingabefeld** | weiß, grauer Rand, wenig gerundet; Auswahlfelder mit Pfeil |
| **Taste** | ganz rund; Haupttaste in der Firmenfarbe gefüllt, andere weiß mit Rand und Schrift in der Firmenfarbe; gesperrt grau und flach |
| **Verweis** | Schrift in der Firmenfarbe, unterstrichen |
| **Nur Anzeige** | Text ohne Kasten, ohne Pfeil und Kalender |

- Gesperrte (`disabled`) und schreibgeschützte (`readonly`) Felder werden von selbst zu reinem Text. Komponenten mit
  Datumsfeldern importieren `EmptyDateDirective`, damit leere Felder nicht „tt.mm.jjjj“ zeigen.
- Eine Taste neben einem Feld (`.input-group`) bleibt ganz rund mit Abstand; das regelt das Muster, keine eigenen Klassen.
- Reine Werte nie in einen Rahmen oder eine Fläche setzen, die wie Feld oder Taste aussieht.
- Reiter sind Text mit Balken darunter, keine Tastenform.

## Felder

- **Label oben**, keine Floating Labels, kein `placeholder`. Labels kurz und einzeilig, Hinweise als `form-text` darunter.
- **Feldbreiten nur über das Bootstrap-Raster** (`col-12 col-lg-N`), nie eigene Breiten. Je Abschnittsspalte ergibt eine Zeile höchstens 12.
- **Ein Raster je Formular:** Drittel (4, 8, 12) oder Viertel (3, 6, 9, 12), damit die Kanten fluchten. Bei Adressen: PLZ 3, Ort 6, Land 3.
  Zeilen müssen nicht voll sein.
- **Zeitpunkte (`<app-moment-field>`, Datum und Uhrzeit nebeneinander) brauchen eine halbe Zeile** (`col-12 col-lg-6`), sonst werden Datum und Uhrzeit abgeschnitten.
- **Drei Zeichen, nie vermischt (gilt für alle Formulare):** Pflichtfeld = rotes `*` im Label, sonst nichts. Fehler = Feld **rot** mit dem Grund darunter, erst wenn er wirklich auftritt (Speichern oder Aktion scheitert). Gelb (`.is-suggested`) = freiwilliges Feld, bei dem ein Eintrag wahrscheinlich sinnvoll ist (Bus und Fahrer im Fahrtauftrag), nie ein Pflichtfeld und nie ein Fehler.
- Rot macht der Baustein `shared/form-errors.directive.ts`, einmal am `<form>`: `[(appFormErrors)]="fieldErrors" [submitted]="formSubmitted()"`. Er ordnet jeden Fehler des Servers und jede Prüfung im Browser seinem Feld zu, springt zum ersten und nimmt das Rot weg, sobald das Feld geändert wird. Heißt ein Feld im Browser anders als beim Server: `data-field="name_beim_server"`. Mit `[(notice)]="message"` (oder `error`) verschwindet auch die Meldung oben, sobald alle Felder berichtigt sind. Eigene Texte am Feld (`invalid-feedback`) sind weiter möglich.
  Gültige Felder werden nie grün. Teil-Formulare mit `ngModel`: `required`, Feldname = Name beim Server, kein `was-validated` (es überdeckt das Rot bei Fehlern des Servers).
- Archivierte oder festgeschriebene Datensätze: `form.disable()`.

## Speicherleiste (`.form-bar`)

Dunkle Leiste unten in der Mitte. **Sichtbar nur, wenn es etwas zu speichern gibt**
(`[class.d-none]="id && !form.dirty"`; beim Anlegen immer).

- Inhalt: Hinweis „Ungespeicherte Änderungen“ (`.form-bar-hint`), **Speichern** mit `<kbd>Strg+S</kbd>` (`btn-primary`),
  **Verwerfen**. Beim Speichern Spinner und „Speichert …“.
- Keine anderen Aktionen in der Leiste.
- Teil-Formulare (Ansprechpartner, Adressen, Abwesenheiten): **Speichern** und **Abbrechen**.
- Inline-Formulare auf Listenseiten und „Zahlung erfassen“: `form-bar form-bar-static` (schlicht, im Fluss).

## Tastatur und ungespeicherte Eingaben

`useFormPage` (`core/form-page.ts`) liefert für jedes Formular: **Strg+S**, Warnung beim Neuladen und die Rückfrage
„Änderungen verwerfen?“ beim Verlassen (Menü, Link, Zurück). Wer nach Speichern, Archivieren oder Löschen selbst weiterleitet,
setzt vorher `form.markAsPristine()`.

## Meldungen

**Folgen vor dem Speichern** (z. B. „Der Fahrer hat diesen Auftrag schon“) erklärt ein Fenster mit `ConfirmService.ask()`, ohne etwas abzufragen.
Einen Grund nur abfragen, wenn er danach auch angezeigt wird (z. B. Absage einer Reise). Fehlt eine wirklich nötige Angabe, fragt das Fenster
direkt danach. Nie nur melden, dass etwas fehlt, während das Feld weit unten auf der Seite steht.

Ein `message`-Signal, `alert` über dem Blatt. `notify()` setzt die Meldung und scrollt den eigenen Host nach oben.
Meldungen, die zur Leiste gehören (lange Seiten), stehen in `.form-bar-messages`.

## Sonderfälle

| Fall | Regel | Beispiel |
|---|---|---|
| Formular ohne Listenseite | `host`-Klasse oder ein `<div class="form-page">` um Formular **und** Leiste. „Zurück“ entfällt, wenn es kein Zurück gibt. | Einstellungen, Mein Konto |
| Formular in einem Reiter | Nur der Reiter mit Formular bekommt `.form-page`. | Einstellungen |
| Inline-Formular auf einer Listenseite | `.form-area` in `.list-body` (`.list-box`), Leiste `form-bar form-bar-static`: Speichern, Abbrechen. | Benutzer |
| Werte direkt in der Zeile | Felder `form-control-sm`, je Zeile „Speichern“. | Steuersätze, Nummernkreise |
| Positionen eines Belegs | Tabelle `.line-table`, eine Zeile je Position, Details aufklappbar; Summen als `.sum-table` in der Infospalte; Verweise auf andere Belege über `openDocument` (Rückfrage bei offenen Eingaben). Unter 1600 px steht die Infospalte unter dem Formular. | Belege |
| Planungsseite mit Karte | `form-page form-page-wide` mit `.plan`: `.plan-input` (Abschnitte `.plan-block`, unten klebend `.plan-calc` mit Meldungen und Berechnen) neben `.plan-view` (Karte `.plan-map`, Ergebnis `.plan-result`). Alle übrigen Tasten in `.head-actions`. | Streckenplanung |
| Anmeldeseite | Zentrierte Karte, volle Tastenbreite. | Login |

## Belegblatt (gesperrter Datensatz)

Ist ein Vorgang endgültig gesperrt (festgeschriebener Beleg), steht an Stelle des Formulars das **Belegblatt** (`.sheet`,
Referenz `document-sheet.component`): Es wird gelesen, nicht ausgefüllt.

- Oben die Kernangaben in einem Block `.sheet-facts` (wer, wann, Betrag), darunter Inhalt, Positionen (`.sheet-lines`) und
  **direkt darunter** die Summen (`.sheet-sums`).
- **Was leer ist, erscheint nicht.** Keine Ausfüllhinweise, nichts doppelt zum Seitenkopf.
- Zahlen immer formatiert (Beträge in Euro, Menge mit Einheit, Datum mit Wochentag beim Reisetermin).
- Die rechte Spalte gibt es nur, wenn sie Aktionen enthält, sonst `.form-cols-single`.
- Entwürfe bleiben Formulare.

## Prüfung

Ein Formular gilt erst als fertig, wenn der Nutzer es im Browser angesehen hat.
