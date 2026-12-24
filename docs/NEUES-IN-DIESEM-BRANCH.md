# Was ist neu? Redesign und Etappe 4

Stand 2026-12-09, Branch `develop` (gleich `redesign`). Gegenüber dem vorigen Stand (Etappe 3) sind es zwei große Blöcke:
das **Redesign der Oberfläche** und **Etappe 4: Rechnungen**. Wie man alles ausprobiert, steht in `ANLEITUNG-ERKUNDEN.md`.

## A. Neue Oberfläche (Redesign)

| Neu | Was es bringt |
|---|---|
| **Seitenleiste links** statt Menü oben | Alle Bereiche immer sichtbar: Reisen, Belege, Fahrtaufträge, Streckenplanung, Tour-Archiv, Kunden, Fahrzeuge, Fahrer, Benutzer, Einstellungen. Ausgelegt für große PC-Bildschirme. |
| **Alles durchsuchen** (Strg+K) | Eine Suche über Kunden, Reisen, Belege und Fahrtaufträge. |
| **Feld, Taste, Anzeige** klar getrennt | Eingabefeld = weiß mit grauem Rand. Taste = ganz rund. Reine Anzeige = Text ohne Kasten. |
| **Listen** | Klick auf die Zeile öffnet, Pfeiltasten wählen, Enter öffnet. Kundenliste mit Vorschau (Doppelklick öffnet) und Schnellfiltern. |
| **Formulare** | „Zurück“ und alle Aktionen oben rechts, nur eine gefüllte Taste. Eine Speicherleiste erscheint nur bei Änderungen (Speichern mit Strg+S). Bei ungespeicherten Eingaben fragt die App zurück. |
| **Linienplan** | Auf Reise, Beleg und Fahrtauftrag zeigt eine Linie, wo der Vorgang steht (zum Beispiel: zu disponieren, disponiert, ausgegeben, erledigt). |
| **Nächster Schritt** | In Beleg, Reise, Fahrtauftrag und Rückerfassung steht, was als Nächstes zu tun ist, mit der passenden Taste. Fehlende Pflichtfelder sind markiert. |
| **Streckenplanung neu** | Eingaben links, Karte und Ergebnis rechts. „Ort suchen“, Auswahl per Enter. |
| **Kernblock** | Die wichtigsten Felder eines Vorgangs stehen ganz oben: im Beleg Kunde, Abreise, Rückkehr; im Fahrtauftrag die Einteilung. |
| **Abreise ist Pflicht** | Bei Angebot, Auftragsbestätigung und Rechnung. Das Datum der Strecken wird mit der Abreise abgeglichen. |
| **Vorgangsliste unter „Belege“** | Je Fahrt eine Zeile mit Angebot, Auftrag, Fahrtauftrag, Rechnung und nächstem Schritt. Die bisherige Liste heißt **Einzelne Belege**. Gesucht wird auch über alle Orte der Strecken. |
| **Belegblatt** | Ein festgeschriebener Beleg erscheint als reine Anzeige statt als Formular. |

## B. Etappe 4: Rechnungen

### 4a – Rechnung aus der Auftragsbestätigung, mit Anzahlungsabzug
- Aus jeder Auftragsbestätigung entsteht mit **Rechnung erstellen** die Rechnung: Kunde, Texte, Positionen und Reisedaten werden übernommen.
- Die **Anzahlungsrechnung** entsteht nur aus der Auftragsbestätigung (Taste „Anzahlungsrechnung erstellen“), Voreinstellung 30 %.
- Die Rechnung zieht ab, was **tatsächlich eingegangen** ist (Zahlungen minus Rückzahlungen), mit Netto und Steuer je Satz.
- Vor dem Festschreiben muss die Anzahlung **geklärt** sein. Ein Kasten **Anzahlung klären** zeigt, was fehlt, und bietet die Tasten dazu: Zahlung buchen, Anzahlung stornieren, bei Teilzahlung „nur den bezahlten Betrag abziehen“.
- Ist die Anzahlung höher als die Rechnung, entsteht ein **Guthaben**, das man zurückzahlt.
- Ist die Anzahlung abgezogen, ist sie gesperrt. Erst der Storno der Rechnung gibt sie wieder frei.
- Unter „Neuer Beleg“ weist die App auf offene Aufträge des Kunden hin.

### 4b – Gefahrene Werte aus der Rückerfassung in die Rechnung
- Schon im Angebot wählt man die **Preisart**: **Festpreis** oder **nach Kilometern**. Sie geht bis in die Rechnung mit.
- Im Rechnungsentwurf zeigt der Kasten **Aus der Fahrt** Vorschläge: gefahrene Kilometer (bei „nach Kilometern“, auch weniger Kilometer senken den Preis), Zusatzleistungen, weiterberechnete Kosten. Jeder Vorschlag wird mit **Übernehmen** angenommen; nichts ändert sich von selbst.
- Bar bezahlte Zusatzleistungen erscheinen als Position und werden beim Festschreiben als Barzahlung gebucht.
- Ist die Fahrt noch nicht erfasst, hält das Festschreiben an. Wege: **Fahrt erfassen** oder **Ohne Fahrtwerte abrechnen** (kommt ins Protokoll).
- Nach dem Festschreiben stehen die Fahrtaufträge als „abgerechnet mit Rechnung …“. Der Storno macht sie wieder frei.

### 4c – Auslandsanteil (§ 3b UStG)
- Bei einer Fahrt über die Grenze bietet der Kasten „Aus der Fahrt“ an: „Fahrt ins Ausland: [km] von [km] im Ausland“ mit der Taste **Aufteilen**.
- Aus jeder Beförderungsposition werden zwei Zeilen: Inland mit dem Steuersatz, Ausland ohne Steuer. Der Nettopreis bleibt gleich.
- Die Kilometer kommen aus den Grenzständen der Rückerfassung und sind änderbar. Sonderfälle löst man von Hand im Entwurf.

### 4d – Sammelrechnung für regelmäßige Fahrten (Werksverkehr)
- **Regelmäßige Fahrten anlegen** (bei den Fahrtaufträgen): eine Maske für Kunde, Bezeichnung, Preis je Fahrt, Zeitraum, Wochentage und Abfahrtszeit. Feiertage hakt man ab. Je Termin entsteht ein Fahrtauftrag ohne Reise.
- **Fahrt entfällt** am einzelnen Fahrtauftrag, mit Rückfrage; „Fahrt findet doch statt“ nimmt es zurück.
- **Monatsrechnung** (bei den Fahrtaufträgen): Kunde und Monat wählen, alle offenen Fahrten sind angehakt, **Rechnung erstellen** macht den Entwurf mit einer Position je Bezeichnung und Preis, Leistungszeitraum ist der ganze Monat.
- Das PDF bekommt eine Seite **Anlage Fahrtenliste**. In der E-Rechnung steckt die Liste als PDF-Anhang.
- Festschreiben sperrt die Fahrten, Storno oder Löschen des Entwurfs gibt sie frei.

### Dazu
- **Rückzahlung offen:** Ist eine bezahlte Anzahlung storniert, erinnert ein blaues Feld im Rechnungsentwurf an die Rückzahlung (Taste „Rückzahlung buchen“). Es sperrt nichts.
- Hilfetexte (F1), Funktionsliste und Verkaufsargumente sind nachgezogen.

## Was bewusst noch nicht da ist
- **E-Rechnung** (XRechnung, ZUGFeRD) mit dem amtlichen Prüftool KoSIT nicht geprüft; geprüft ist sie gegen das Schema und mit Tests.
- **Steuerfragen** offen: bar bezahlte Leistungen nach § 14c UStG und der Steuersatz weiterberechneter Kosten. Die App berät nicht steuerlich; die Rechenwege stehen in der Hilfe.
- Mehrere Aufträge in einer Rechnung gibt es nicht (je Auftrag eine Rechnung), ebenso keine Rahmenverträge mit Preisstaffel oder automatisches Nachlegen regelmäßiger Fahrten.
- **Reiseleistungen nach § 25 UStG** (Marge) folgen mit Etappe 5.
