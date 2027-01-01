# Plan Etappe 4d: Sammelrechnung für regelmäßige Fahrten (Werksverkehr)

Stand 2026-12-08, **gebaut**, am 2027-01-01 im Browser durchgespielt und nachgebessert (siehe `FAHRPLAN.md`); E-Rechnung nicht mit dem KoSIT-Prüftool geprüft.
Leitlinie des Nutzers: nur der Normalfall, einfach zu bedienen; Sonderfälle löst man von Hand im Entwurf.
Grundlagen: `fachlich/workflow-reisevorhaben.md` (Abschnitt G), `fachlich/rechnungen-ergebnisse.md` (Frage 15). Keine Steuerberatung.

## Ausgangslage
Fahrtaufträge entstehen heute nur aus Reise und Auftragsbestätigung. Für 22 Werksfahrten im Monat ist das nicht brauchbar.
Deshalb braucht die Sammelrechnung zuerst einen kurzen Weg, regelmäßige Fahrten anzulegen.

## Ablauf

### 1. „Regelmäßige Fahrten anlegen“ (bei den Fahrtaufträgen)
Eine Maske: Kunde, Bezeichnung (z. B. „Werksfahrt Frühschicht“), Preis je Fahrt netto, Fahrtart, Zeitraum, Wochentage,
Abfahrtszeit; wahlweise Fahrzeug und Fahrer als Vorbelegung.
Darunter die entstehenden Termine; Feiertage hakt man ab. Ergebnis: je Termin ein normaler Fahrtauftrag ohne Reise.
Fällt später eine Fahrt aus: am Fahrtauftrag „Fahrt entfällt“.

### 2. „Monatsrechnung“ (bei den Fahrtaufträgen)
Kunde und Monat wählen. Angezeigt werden alle vergangenen, noch nicht abgerechneten regelmäßigen Fahrten, alle angehakt.
„Rechnung erstellen“ legt einen Entwurf an:
- je Bezeichnung, Preis und Steuersatz eine Position, z. B. „Werksfahrt Frühschicht, 22 × 180,00 €“,
- Leistungszeitraum: Beginn und Ende des Monats,
- Hinweis auf die Anlage und im PDF die **Fahrtenliste** (Datum, Uhrzeit, Bezeichnung, Fahrzeug).

Eine Rückerfassung ist dafür nicht nötig. Festschreiben sperrt die Fahrten, Storno oder Löschen des Entwurfs gibt sie frei.
Soll die Auswahl geändert werden: Entwurf löschen und neu erstellen.

## Bewusst weggelassen (von Hand lösbar)
Rahmenvertrag mit Laufzeit und Preisstaffel, automatisches Nachlegen und Feiertagskalender, Abrechnung nach Kilometern oder
Zeit, Zusatzleistungen aus der Rückerfassung (im Entwurf als Position ergänzen), mehrere Reisen mit Auftrag und Anzahlung in
einer Rechnung (dafür bleibt je Auftrag eine Rechnung).

## Bau in Schritten
1. Datenbank und Server: Preis je Fahrt am Fahrtauftrag, Fahrten ohne Reise anlegen und absagen. Dabei Liste, Formular und
   Fahrer-PDF für Fahrten ohne Reise prüfen.
2. Maske „Regelmäßige Fahrten anlegen“.
3. Monatsrechnung mit Positionen, Sperre und Freigabe der Fahrten.
4. Fahrtenliste im PDF und als Anhang in XRechnung und ZUGFeRD.
5. Hilfe, Funktionsliste, Verkaufsargumente, Fahrplan.

Tests je Schritt, Server zuerst.
