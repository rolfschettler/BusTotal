# Plan: Plantafel für Busse und Fahrer

Stand 2026-12-24, **gebaut und im Browser geprüft.** Vom Nutzer vor Etappe 5 (Reiseleistungen, § 25 UStG) gezogen.
Leitlinie: nur der Normalfall, einfach zu bedienen; Sonderfälle von Hand. Hinweise warnen, sie sperren nicht.

## Was vorher da war (im Code geprüft)
- Fahrzeug, Fahrer 1 und 2 oder Fremdunternehmer werden im einzelnen Fahrtauftrag zugewiesen (`TripOrderService::assign`).
- Danach meldet `warnings()`: schon eingesetzt, abwesend, Frist läuft ab, Führerscheinklasse, zu wenig Sitzplätze, anderer Fahrzeugtyp.
- Abwesenheiten der Fahrer gibt es mit Zeitraum und Art.

## Was fehlte
1. Keine Übersicht, welcher Bus und welcher Fahrer wann frei ist.
2. „Belegt“ und „abwesend“ erscheinen erst **nach** dem Speichern (Vorgabe des Nutzers vom 2026-11-29: schon in der Auswahl).
3. Die Prüfung rechnet in ganzen Tagen. Frühschicht und Spätschicht mit demselben Bus gelten als doppelt belegt, obwohl beides geht.
4. Zwei Benutzer können gleichzeitig denselben Bus vergeben, ohne es zu merken.

## Konzept
**Neue Seite „Plantafel“** in der Seitenleiste, bei den Fahrtaufträgen. Administrator und Disponent planen, Buchhaltung sieht nur die Busse (Fahrer und Abwesenheiten sind Personendaten).

- **Oben:** Zeitraum mit Zurück, Heute, Weiter; Umschalter **Busse | Fahrer**.
- **Links:** „Noch einzuteilen“, alle offenen Fahrten des Zeitraums, die früheste zuerst. Fahrten ohne Datum stehen am Ende.
- **Mitte:** je Bus oder Fahrer eine Zeile, je Tag eine Spalte. Eine Fahrt ist ein Balken über ihre Tage, mit Titel und Abfahrtszeit.
  Mehrere Fahrten am Tag stehen untereinander. Wochenenden sind hinterlegt, Abwesenheiten der Fahrer sind als Balken zu sehen.
- **Stand am Balken:** Bus oder Fahrer fehlt, eingeteilt, ausgegeben, erledigt; ein Zeichen, wenn es einen Hinweis gibt. Nie nur durch Farbe.
- **Einteilen:** Fahrt aus der Liste auf die Zeile ziehen. Oder Fahrt anklicken: Rechts öffnet sich „Einteilung“ mit Bus, Fahrer 1, Fahrer 2 und
  den Hinweisen. In der Auswahl steht vorher, wer frei, belegt oder abwesend ist; Freie zuerst.
- **Umplanen:** Balken auf eine andere Zeile ziehen. Ein ausgegebener Fahrtauftrag fragt wie heute nach der Begründung.
- Das Datum lässt sich auf der Tafel **nicht** verschieben: Es gehört zum Auftrag des Kunden.
- Die bessere Auswahl gilt auch im Formular des Fahrtauftrags.

## Annahmen (Empfehlung, bis der Nutzer anders entscheidet)
1. **Zeitraum (geändert durch den Nutzer, 2026-12-26):** ein Kalendermonat mit waagerechtem Scrollen statt zwei Wochen ab Montag, umschaltbar auf **einen Tag mit Uhrzeiten**, Balken in echter Länge.
2. **Busse und Fahrer:** ein Umschalter statt zwei Tafeln untereinander, damit die Zeilen lesbar bleiben.
3. **Mehrere Fahrten am selben Tag (geändert durch den Nutzer, 2026-12-24):** Abfahrt und geplante Rückkehr am Betriebshof sind Pflicht im
   Fahrtauftrag. Kennen beide Fahrten diese Zeiten, zählt die Uhrzeit: Überschneidung ist „belegt“, unter 30 Minuten Abstand „knapp“ (Annahme),
   sonst frei. Fehlen Zeiten, zählen die Tage; haben zwei eintägige Fahrten verschiedene Abfahrtszeiten, bleibt es ein Hinweis.
4. **Warnen statt sperren**, wie bisher.

## Bau in Schritten
1. **Verfügbarkeit im Server:** eine Regel „frei, belegt, abwesend“ je Bus und Fahrer für einen Zeitraum, Tests zuerst; `warnings()` nutzt dieselbe Regel.
2. **Auswahl im Fahrtauftrag:** belegt und abwesend vor dem Speichern sichtbar, folgt Beginn und Ende.
3. **Plantafel ansehen:** Schnittstelle für den Zeitraum, Seite mit Bussen, Fahrern, Abwesenheiten und „Noch einzuteilen“.
4. **Einteilen:** Seitenfeld „Einteilung“, danach Ziehen mit der Maus; gleichzeitiges Einteilen durch zwei Benutzer erkennen.
5. **Hilfe, Funktionsliste, Verkaufsargumente, Fahrplan.**

Jeder Schritt endet mit Tests und Build; Browser-Prüfung nur auf Anweisung.

## Bewusst nicht enthalten
- **Lenk- und Ruhezeiten je Woche** (Fahrer-Zeitkonto): eigener Schritt danach, Grundlage `fachlich/lenk-ruhezeiten.md`. Bis dahin sagt die
  Plantafel ausdrücklich, dass sie diese Zeiten nicht prüft.
- Automatische Vorschläge, Werkstatt-Zeiten der Busse, Fahrerportal, Bedienung am Handy.
