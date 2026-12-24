# Anleitung: Die Neuerungen ausprobieren

Eine Bedienungsanleitung zum Mitklicken, keine Testbeschreibung. Was neu ist, steht in `NEUES-IN-DIESEM-BRANCH.md`.
Jeder Teil steht für sich, nur Teil 3 baut auf Teil 2 auf. Rechnen Sie mit etwa 45 Minuten. Legen Sie am besten einen eigenen
Kunden an (zum Beispiel „Probe GmbH“), dann bleibt Ihre Demo-Firma sauber.

Kommen Sie nicht weiter, hilft **F1** (Hilfe zur Seite) in der Seitenleiste unten.

---

## Teil 1: Die neue Oberfläche (10 Minuten)

1. **Seitenleiste:** Links stehen alle Bereiche. Klicken Sie sich einmal durch.
2. **Alles durchsuchen:** Drücken Sie **Strg+K**, tippen Sie einen Kundennamen. Treffer sind markiert. Enter öffnet.
3. **Liste bedienen:** Öffnen Sie **Kunden**. Pfeiltaste runter, **Enter** öffnet. Ein Klick auf die Zeile öffnet ebenfalls; mit der Vorschau öffnet der Doppelklick.
4. **Formular:** Öffnen Sie einen Kunden. Oben rechts stehen die Aktionen, eine davon gefüllt. Ändern Sie ein Feld: Unten erscheint die **Speicherleiste**. Probieren Sie **Strg+S**. Ändern Sie nochmals etwas und klicken Sie auf **Zurück**: Die App fragt, ob Sie verwerfen wollen.
5. **Feld, Taste, Anzeige:** Achten Sie darauf: weißes Feld mit grauem Rand = hier tippen; runde Taste = Handlung; Text ohne Kasten = nur Anzeige.

## Teil 2: Vom Angebot bis zur Rechnung (20 Minuten)

### 2.1 Angebot mit Preisart
1. **Belege**, dann **Neuer Beleg**, Art **Angebot**.
2. Oben im Kernblock **Kunde** wählen und die **Abreise** eintragen (Pflicht). Ohne Abreise lässt sich das Angebot nicht festschreiben.
3. Eine Position anlegen, zum Beispiel „Busfahrt“, Menge 1, Preis 1000, 19 %.
4. Im Feld **Preis** stehen **Festpreis** und **Nach gefahrenen Kilometern** zur Wahl (das Fragezeichen erklärt es). Wählen Sie zuerst **Festpreis**; die zweite Wahl probieren Sie in Teil 3 mit einem zweiten Angebot.
5. **Festschreiben**. Der Beleg erscheint jetzt als **Belegblatt**, also nur zum Ansehen.

### 2.2 Auftragsbestätigung und Anzahlung
1. Auf dem Angebot oben rechts **Auftragsbestätigung erstellen**, dann **Festschreiben**. Oben zeigt der Linienplan den Stand, darunter steht unter „Nächster Schritt“ dieselbe Taste.
2. Auf der Auftragsbestätigung oben rechts **Anzahlungsrechnung erstellen** (Voreinstellung 30 %), dann **Festschreiben**. **Wichtig:** Erst die festgeschriebene Anzahlungsrechnung hat eine Nummer und den Abschnitt „Zahlungen“. Der Kasten „Nächster Schritt“ erinnert Sie, solange sie noch Entwurf ist.
3. Auf dem Belegblatt der Anzahlung **Zahlung erfassen**: Betrag 100 € buchen (bewusst nur ein Teil).
4. Vergessen Sie das Festschreiben, kommen Sie über die Auftragsbestätigung zurück: Dort steht unter „Nächster Schritt“ die Taste **Entwurf öffnen**.

### 2.3 Rechnung mit Anzahlungsabzug
1. Zurück zur Auftragsbestätigung: **Rechnung erstellen**. Es entsteht ein Entwurf mit den Positionen des Auftrags.
2. Der Kasten **Anzahlung klären** erscheint: Die Anzahlung ist erst teilweise bezahlt. **Festschreiben** ist gesperrt.
3. Zwei Wege ausprobieren:
   - **Weitere Zahlung buchen**: Bezahlen Sie den Rest, kommen Sie zurück, der Kasten ist weg.
   - Oder **Ja, nur … abziehen**: Die Rechnung zieht nur den gezahlten Betrag ab.
4. Rechts in den Summen steht der Abzug mit Netto und Steuer; darunter, was der Kunde noch zahlt.
5. **Festschreiben**. Prüfen Sie das PDF (**Drucken**).
6. Öffnen Sie nun die Anzahlungsrechnung: Sie ist gesperrt und zeigt „mit Rechnung … abgezogen“.
7. **Stornieren** Sie die Rechnung (Taste auf dem Belegblatt): Die Anzahlung ist wieder frei.

### 2.4 Rückzahlung offen
1. Anzahlungsrechnung **stornieren**, solange sie bezahlt ist (zuerst die Rechnung aus 2.3 stornieren, falls noch gültig).
2. Aus der Auftragsbestätigung erneut **Rechnung erstellen**. Oben erscheint ein **blaues Feld**: Die stornierte Anzahlung ist bezahlt, das Geld noch nicht zurückgezahlt.
3. **Rückzahlung buchen** führt zur Anzahlungsrechnung. Nach der Buchung ist das Feld weg.

### 2.5 Guthaben
Ändern Sie im Rechnungsentwurf den Preis so weit nach unten, dass er kleiner ist als die Anzahlung, und schreiben Sie fest. Die Rechnung zeigt ein **Guthaben**; die Rückzahlung buchen Sie an der Rechnung.

## Teil 3: Fahrten, Rückerfassung und Auslandsanteil (15 Minuten)

Dafür brauchen Sie eine **Reise** mit Strecke und eine festgeschriebene Auftragsbestätigung. Am einfachsten über **Streckenplanung**: Strecke planen, als Angebot übernehmen, Angebot und Auftragsbestätigung festschreiben.

1. **Fahrtaufträge:** Mit der Auftragsbestätigung entsteht je Strecke und Bus ein Fahrtauftrag. Öffnen Sie ihn, weisen Sie **Fahrzeug und Fahrer** zu. Der Linienplan oben zeigt den Stand.
2. **Rückerfassung** (Taste in der Liste oder im Fahrtauftrag): Tragen Sie Zeiten und Kilometerstände ein. Probieren Sie eine **Zusatzleistung** (zum Beispiel Maut) und eine **Barzahlung**. Für den Auslandsteil: erfassen Sie einen **Grenzübertritt** mit Kilometerständen. Danach mit **Fahrt erledigt …** abschließen.
3. Aus der Auftragsbestätigung **Rechnung erstellen**. Im Kasten **Aus der Fahrt** stehen Vorschläge:
   - Zusatzleistungen und Kosten: **Übernehmen** setzt sie als Position in die Rechnung. Probieren Sie, die Position danach zu ändern oder zu löschen.
   - Bei **nach Kilometern**: Die Menge der Fahrstrecke wird durch die gefahrenen Kilometer ersetzt, auch nach unten.
   - Bei Grenzübertritt: **Fahrt ins Ausland … Aufteilen**. Die Kilometer lassen sich ändern. Jede Beförderungsposition wird zu Inland (mit Steuer) und Ausland (ohne Steuer), der Nettopreis bleibt gleich.
4. Fehlt die Rückerfassung, ist **Festschreiben** gesperrt. Probieren Sie **Ohne Fahrtwerte abrechnen**.
5. **Festschreiben**. Der Fahrtauftrag zeigt jetzt „abgerechnet mit Rechnung …“ und lässt sich nicht mehr ändern. **Stornieren** macht ihn wieder frei.

## Teil 4: Werksverkehr und Monatsrechnung (10 Minuten)

1. **Fahrtaufträge**, oben **Regelmäßige Fahrten anlegen**.
2. Kunde wählen, Bezeichnung „Werksfahrt Frühschicht“, Preis je Fahrt 180 €, Zeitraum zum Beispiel zwei Wochen, **Mo bis Fr**, Abfahrt 05:30.
3. Unten stehen die Termine. Hängen Sie einen Feiertag ab. Dann **N Fahrten anlegen** (Strg+S): Je Termin entsteht ein Fahrtauftrag, ohne Reise.
4. Öffnen Sie einen davon und drücken Sie **Fahrt entfällt …**, bestätigen Sie. Ein roter Hinweis „Entfällt“ erscheint; **Fahrt findet doch statt** nimmt es zurück.
5. Zurück in der Fahrtauftragsliste: **Monatsrechnung**. Kunde und Monat wählen. Alle offenen Fahrten sind angehakt, die entfallene fehlt.
6. **Rechnung erstellen**: Es entsteht ein Entwurf mit **einer** Position („8 Fahrten × 180,00 €“) und dem Hinweis auf die Anlage. Leistungszeitraum ist der ganze Monat.
7. **Festschreiben**, dann **Drucken**: Das PDF hat zwei Seiten, die zweite ist die **Anlage Fahrtenliste**.
8. **Stornieren** gibt die Fahrten wieder frei; sie erscheinen wieder in der Monatsrechnung.

## Teil 5: Überblick und Nachfassen (10 Minuten)

1. Öffnen Sie die **Startseite**. Die Kachel **Überblick** zeigt links *Zu tun* und rechts *Nachfassen*, jeweils mit Zahl und den dringendsten Vorgängen. **Alle anzeigen** öffnet die Vorgangsliste in der passenden Ansicht.
2. Öffnen Sie ein **festgeschriebenes Angebot**. Unter dem Beleg steht **Kunde und Nachfassen**. Drücken Sie **Kontakt eintragen**, wählen Sie *Telefon* und *Noch offen*, lassen Sie **Nachfassen am** leer und tragen Sie ein. In der Vorgangsliste steht beim Angebot „Kontakt …, nachfassen …“ (nach 7 Tagen).
3. Tragen Sie einen weiteren Kontakt mit **Kunde sagt zu** ein: Der Vorgang erscheint unter **Zu tun** („Auftragsbestätigung erstellen“).
4. Tragen Sie bei einem anderen Angebot **Kunde sagt ab** ein: Der Vorgang verschwindet aus *Laufende* und steht unter **Abgeschlossen**. Eine spätere Zusage öffnet ihn wieder.
5. Eine festgeschriebene Anzahlungs- oder Rechnung ohne Zahlung erscheint unter **Nachfassen**, sobald sie in 3 Tagen fällig oder überfällig ist (rote Marke „überfällig“).

## Das sollten Sie dabei bemerken

- Die App sagt bei jedem Hindernis, **was fehlt** und **welche Taste** weiterhilft. Finden Sie eine Stelle, an der das nicht so ist, ist das ein Fehler: bitte notieren.
- Nichts ändert sich von selbst: Vorschläge gelten erst nach **Übernehmen** oder **Aufteilen**.
- Festgeschriebenes lässt sich nie ändern. Korrekturen laufen über **Stornieren** und eine neue Rechnung.
