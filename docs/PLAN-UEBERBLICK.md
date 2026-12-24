# Plan: Überblick – zu tun, erledigt, nachfassen

Stand 2026-12-09, **gebaut (Schritt 5 am 2026-12-24 abgeschlossen), im Browser geprüft am 2026-12-24.** Vorgabe des Nutzers (mit „SEHR WICHTIG“): Der Aufbau des Programms dient in der Hauptsache dazu,
dem Benutzer **jederzeit** zu zeigen:
1. was noch **zu tun** ist,
2. was schon **erledigt** ist,
3. was **nachgefasst** werden muss (hat der Kunde auf das Angebot reagiert? hat er bezahlt?).

Leitlinie des Nutzers bleibt: nur der Normalfall, einfach zu bedienen; Sonderfälle von Hand. Keine Steuerberatung.

## Was heute da ist (im Code geprüft)
- **Vorgangsliste** (`/belege`): eine Zeile je Fahrt mit Angebot, Auftrag, Fahrtauftrag, Rechnung und „Nächster Schritt“. Töne: erledigt, zu tun,
  überfällig, Info (`process-row.ts`). Ansichten Laufende, Abgeschlossen, Abgesagt, Alle.
- **Zahlungen:** Zahlstand, „überfällig“ und „offen X €“ an Rechnung und Anzahlung.
- **Belege mit Reise:** Linienplan und Kasten „Nächster Schritt“. **Ohne Reise** nur die Hinweise vom 2026-12-09 (Entwurf offen, Stand der Anzahlung).

## Was fehlt (belegt)
1. **Angebot nachfassen:** Es gibt kein „wartet seit N Tagen auf den Kunden“, keine Gültigkeit am Angebot und keine Stelle, an der man die
   Reaktion des Kunden (zugesagt, abgesagt, Rückfrage) oder einen Kontakt festhält. Ein Angebot steht nur als „vorhanden“ da.
2. **Startseite:** Kacheln für Fristen von Fahrern und Fahrzeugen, schnelle Aktionen, letzte Kunden. Keine Übersicht „Das ist heute zu tun“.
3. **Zahlungen vorausschauend:** „überfällig“ gibt es, „bald fällig“ nicht.
4. **Vorgangsliste:** Sie trennt nicht nach „ich bin dran“ und „der Kunde ist dran“. Beides steht als „Nächster Schritt“ oder gar nicht da.
5. **Belege ohne Reise:** keine durchgehende Orientierung (kein Linienplan, kein Kasten).

## Konzept

### Drei Gruppen, überall gleich benannt
| Gruppe | Bedeutung | Beispiele |
|---|---|---|
| **Zu tun** | Ich bin dran. | Angebot festschreiben, Auftrag bestätigen, Fahrt einteilen, Fahrt erfassen, Rechnung erstellen, Zahlung buchen |
| **Nachfassen** | Der Kunde ist dran, und es dauert. | Angebot ohne Antwort, Anzahlung oder Rechnung nicht bezahlt (überfällig oder bald fällig) |
| **Erledigt** | Nichts mehr zu tun. | bezahlte Rechnung nach der Fahrt, abgelehntes Angebot (mit Vermerk) |

Jeder Vorgang gehört in genau **eine** Gruppe. Die Regel steht an **einer** Stelle im Server (`ProcessList`, Spalte `attention`), die Oberfläche
liest sie nur ab. So stimmen Liste, Startseite und Zähler immer überein.

### Angebot: Antwort des Kunden festhalten
- Das Angebot ist festgeschrieben und bleibt unverändert (GoBD). Die Reaktion steht deshalb **neben** dem Beleg, nicht darin: kleine Tabelle
  `contact_notes` (Beleg, Datum, Art: Telefon, E-Mail, persönlich; Ergebnis; Notiz; Benutzer).
- Ergebnis je Eintrag: **Rückfrage / noch offen**, **Kunde sagt zu**, **Kunde sagt ab**.
  - „sagt zu“ führt zur Taste „Auftragsbestätigung erstellen“ (der Kasten sagt es).
  - „sagt ab“ nimmt das Angebot aus „Zu tun“ und „Nachfassen“; es steht unter „Erledigt“ mit „Angebot abgelehnt am …“.
- **Wiedervorlage:** Bei jedem Eintrag steht „Nachfassen am“ (Voreinstellung heute + 7 Tage). Ohne Eintrag gilt: 7 Tage nach dem Festschreiben.
  Ist der Tag erreicht, wandert das Angebot in **Nachfassen**.

### Zahlungen
- **Nachfassen**, sobald eine Anzahlung oder Rechnung überfällig ist **oder in 3 Tagen fällig wird** („fällig am …“, „seit 4 Tagen überfällig“).
- Zahlungseingang bucht der Nutzer wie bisher; damit verschwindet der Vorgang aus „Nachfassen“.

### Wo es zu sehen ist
1. **Startseite:** eine Kachel „Überblick“ mit drei Zählern (Zu tun, Nachfassen, Überfällige Zahlungen) und je den ältesten fünf Vorgängen. Klick
   führt in die gefilterte Vorgangsliste. Je Rolle nur, was die Rolle tun darf (Disponent: planen; Buchhaltung: buchen und Zahlungen; Administrator: alles).
2. **Vorgangsliste:** zwei neue Ansichten **Zu tun** und **Nachfassen**; in der Spalte „Nächster Schritt“ steht bei Nachfassen eine auffällige
   Marke („Angebot seit 9 Tagen ohne Antwort“, „Rechnung seit 4 Tagen überfällig“). Gefiltert wird auf dem Server.
3. **Beleg:** Kasten ganz oben wie der Kasten „Anzahlung“ von heute: große Schrift, Stand, Taste. Beim Angebot zusätzlich der Verlauf der Kontakte
   und die Taste **Kontakt eintragen**.
4. **Belege ohne Reise:** dieselbe Kette wie bei der Reise (Angebot, Auftrag, Anzahlung, Rechnung) mit Kasten „Nächster Schritt“, damit jeder
   Beleg gleich geführt wird.

## Entscheidungen (offen, mit Empfehlung)
1. **Wann gilt ein Angebot als unbeantwortet?** Empfehlung: 7 Tage nach dem Festschreiben oder nach dem letzten Kontakt; keine Einstellung dafür,
   der Nutzer setzt je Fall „Nachfassen am“. (Alternative: Einstellung je Firma. Das widerspricht „keine Extra-Einstellungen“.)
2. **Gültigkeit am Angebot** („gültig bis“ auf dem PDF)? Empfehlung: nicht jetzt. Es ist eine eigene Entscheidung mit rechtlicher Seite.
3. **Kontakt festhalten:** einfache Notizen mit Datum, Art und Ergebnis (Empfehlung) oder nur ein Feld „Stand: offen/zugesagt/abgesagt“.
4. **„Bald fällig“:** feste 3 Tage vor Fälligkeit (Empfehlung) oder je Firma.
5. **Abgelehntes Angebot:** unter „Erledigt“ mit Vermerk (Empfehlung), später wieder aufmachbar („Kunde meldet sich doch“).

## Bewusst nicht enthalten
Mahnwesen mit Mahnstufen und Mahnbriefen, Versand von Angeboten und Erinnerungen per E-Mail oder Push, Kalenderanbindung, Auswertung der
Erfolgsquote, mehrere Wiedervorlagen je Angebot, Wiedervorlage für Fahrtaufträge.

## Bau in Schritten
1. **Gruppen im Server:** Regel `attention` je Vorgang (Zu tun, Nachfassen, Erledigt) mit Tests zuerst; Filter in der Abfrage (mit Index), Zähler für die Startseite.
2. **Kontakte am Angebot:** Migration `contact_notes`, Eintragen und Lesen, Wirkung auf die Gruppe. Rechte: Administrator, Disponent, Buchhaltung.
3. **Vorgangsliste:** Ansichten „Zu tun“ und „Nachfassen“, Marken in der Spalte „Nächster Schritt“.
4. **Startseite:** Kachel „Überblick“.
5. **Beleg:** Kasten und Verlauf am Angebot; Kette und Kasten für Belege ohne Reise.
6. **Hilfe, Funktionsliste, Verkaufsargumente, Fahrplan**, Anleitung ergänzen.

Jeder Schritt endet mit Tests und Build; Browser-Prüfung nur auf Anweisung.
