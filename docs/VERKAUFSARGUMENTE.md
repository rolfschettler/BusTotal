# Verkaufsargumente

Überlegungen hinter den Funktionen, als Stoff für die Funktionsliste (`frontend/public/help/funktionen.md`) und für den Vertrieb.
Je Eintrag: das Problem im Betrieb, was die Software tut, der Nutzen. Nur Gebautes als verfügbar nennen; keine steuerlichen
Zusagen (die Software ersetzt keine Beratung). Der Produktname steht hier bewusst nicht (`UMBENENNUNG.md`).

## Abrechnung nach der Fahrt (Etappe 4b, festgehalten 2026-12-08)

### Festpreis oder nach Kilometern, schon im Angebot
- **Problem:** Manche Kunden bekommen einen festen Preis, andere zahlen, was gefahren wurde. Nach der Fahrt weiß oft niemand mehr, was
  vereinbart war.
- **Lösung:** Die Wahl wird im Angebot getroffen, steht auf Angebot und Auftragsbestätigung und geht bis in die Rechnung mit.
- **Nutzen:** Kein Streit über den Preis, keine Nachfrage im Büro. „Nach Kilometern“ gilt fair in beide Richtungen: mehr gefahren wird
  berechnet, weniger gefahren wird dem Kunden gutgeschrieben, immer zum vereinbarten Kilometerpreis.

### Nichts von unterwegs geht verloren
- **Problem:** Sonderfahrten, Wartezeiten und ausgelegte Parkgebühren stehen auf dem Zettel des Fahrers und fehlen auf der Rechnung.
- **Lösung:** Die Rückerfassung schlägt jede dieser Leistungen im Rechnungsentwurf vor, mit einer Taste übernommen.
- **Nutzen:** Vollständig abgerechnete Fahrten, ohne Abschreiben und Nachrechnen. Die Entscheidung bleibt beim Büro: Nichts wird von
  selbst berechnet.

### Nichts wird doppelt abgerechnet
- **Problem:** Eine Leistung landet auf zwei Rechnungen, oder bar Bezahltes wird noch einmal verlangt.
- **Lösung:** Zum Auftrag gibt es genau eine Rechnung. Jeder Fahrtauftrag zeigt, mit welcher Rechnung er abgerechnet ist; bar an den
  Fahrer Gezahltes steht als „bereits bar bezahlt“ auf der Rechnung; Anzahlungen werden nach dem tatsächlichen Eingang abgezogen.
- **Nutzen:** Korrekte Rechnungen und weniger Reklamationen.

### Erst erfassen, dann abrechnen
- **Problem:** Die Rechnung geht raus, bevor der Zettel des Fahrers im Büro ist.
- **Lösung:** Fehlt die Rückerfassung, hält die Software das Festschreiben an und bietet beide Wege an: Fahrt erfassen oder bewusst ohne
  Fahrtwerte abrechnen.
- **Nutzen:** Keine vergessenen Nachberechnungen, trotzdem bleibt die Rechnung vorab möglich.

### Fahrt ins Ausland mit einem Klick (4c)
- **Problem:** Den Auslandsanteil rechnet man mit Zettel und Taschenrechner, oder man zahlt Steuer auf die ganze Fahrt.
- **Lösung:** Aus den Grenzständen des Fahrers entsteht ein Vorschlag; „Aufteilen“ trennt Inland und Ausland auf den Cent.
- **Nutzen:** Wenige Sekunden statt Nebenrechnung, nachvollziehbar auf der Rechnung.

### Werksverkehr ohne Strichliste (4d)
- **Problem:** Tägliche Fahrten stehen im Kalender, am Monatsende wird gezählt, nachgefragt und von Hand eine Liste getippt.
- **Lösung:** Fahrten für Wochen in einer Maske anlegen, ausgefallene streichen, am Monatsende Kunde und Monat wählen. Die Rechnung
  trägt die Fahrtenliste als Anlage, auch in der E-Rechnung.
- **Nutzen:** Die Monatsrechnung in einer Minute, für den Kunden nachprüfbar, keine Fahrt vergessen oder doppelt berechnet.

## Aus früheren Etappen
- **Anzahlung und Endrechnung (4a):** Abgezogen wird nur, was wirklich eingegangen ist; die Software führt per Taste zur Lösung, wenn
  eine Anzahlung noch offen ist, und weist bei „Rechnung ohne Fahrt“ auf Aufträge hin, die noch nicht abgerechnet sind.

## Überblick: zu tun, erledigt, nachfassen (festgehalten 2026-12-09)

### Nichts geht verloren
- **Problem:** Angebote bleiben liegen, weil niemand nachfasst; Rechnungen werden erst bemerkt, wenn sie lange überfällig sind.
- **Lösung:** Die Startseite zeigt mit Zahlen, was zu tun ist und was nachzufassen ist. Ein Angebot ohne Antwort meldet sich nach 7 Tagen von selbst, bei naher Abfahrt sofort,
  Zahlungen 3 Tage vor Fälligkeit. Kontakte mit dem Kunden (Telefon, E-Mail, persönlich) werden am Angebot festgehalten, mit Wiedervorlage.
- **Nutzen:** Der Chef sieht morgens in einer Minute, wo er dran ist und wo der Kunde. Absagen schließen den Vorgang mit Begründung ab.

### Mit zwei Klicks beim Kunden (festgehalten 2027-01-01)
- **Problem:** PDF speichern, Mailprogramm öffnen, Adresse suchen, Datei anhängen, abhaken. Dabei geht die falsche Datei hinaus, oder die Rechnung bleibt liegen.
- **Lösung:** Belege und Fahrtaufträge gehen direkt aus dem Programm, über das Postfach des Unternehmens, mit dem richtigen Anhang samt E-Rechnung. Eine Kopie landet im Archivpostfach.
- **Nutzen:** Am Beleg steht, wann er an wen ging. Das Angebot meldet sich von selbst zum Nachfassen, und der Fahrer hat nach einer Änderung sofort den neuen Stand.

## Plantafel (festgehalten 2026-12-24)

### Doppelbelegungen sehen, bevor sie entstehen
- **Problem:** Wer mit Kalender oder Tabelle plant, merkt oft erst am Morgen der Fahrt, dass der Bus zweimal vergeben oder der Fahrer im
  Urlaub ist.
- **Lösung:** Ein ganzer Monat auf einer Tafel, je Bus oder Fahrer eine Zeile. Schon beim Ziehen und in jeder Auswahl steht, wer frei, belegt
  oder abwesend ist. Offene Fahrten stehen in einer eigenen Liste daneben.
- **Nutzen:** Keine vergessene Fahrt, weniger Telefonate, und auch zwei Personen können gleichzeitig planen, ohne sich zu überschreiben.
  Die Entscheidung bleibt beim Disponenten: Die Software weist hin, sie sperrt nicht. (Lenk- und Ruhezeiten je Woche prüft sie noch nicht.)
