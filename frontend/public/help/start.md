# Erste Schritte {#erste-schritte}

Willkommen bei {{app}}, der Verwaltung für Ihr Busunternehmen. Diese Hilfe erklärt, was die Software heute kann. Neue Funktionen werden hier ergänzt, sobald es sie gibt. Wie Sie eine Fahrt vom Angebot bis zur bezahlten Rechnung bearbeiten, zeigt [So entstehen die Belege](#belegkette), ausführlich steht es unter [Fahrten anlegen, durchführen und abrechnen](/hilfe/fahrten). Einen Überblick über alles, was die Software kann und was geplant ist, finden Sie unter [Funktionen und Vorteile](/hilfe/funktionen).

## Die Startseite {#startseite}

Sie öffnet sich nach dem Anmelden. Zurück kommen Sie jederzeit mit **Was steht an?**, dem ersten Punkt im Menü links.

Die Startseite begrüßt Sie und zeigt Kacheln, die zu Ihrer [Rolle](/hilfe/anmeldung#rollen) passen. Jeder Benutzer mit derselben Rolle sieht dieselbe Anordnung. Mit jedem neuen Bereich der Software kommen weitere Kacheln dazu.

| Kachel | Wer sieht sie | Inhalt |
|---|---|---|
| Schnellzugriff | Administrator, Disponent, Buchhaltung | Suchfeld für Kunden und der Knopf **Neuer Kunde**. Mit **Suchen** landen Sie in der [Kundenliste](/hilfe/kunden#kundenliste), schon mit Ihrem Suchbegriff. |
| Was steht an? | Administrator, Disponent, Buchhaltung | **Eine Liste zum Abarbeiten**, Reisen, Fahrten und Belege zusammen. Jede Zeile nennt Termin, Bezeichnung, Nummer und Grund, die Taste führt an die richtige Stelle. Siehe [Die Arbeitsliste](#arbeitsliste). |
| Einrichtung | Administrator | Eine Checkliste, was für eine startklare Firma noch fehlt. |
| Daten auf den PC sichern | Administrator | Erscheint 7 Tage nach der letzten [Datensicherung](/hilfe/datensicherung#erinnerung) auf einen PC. |
| Fällige Fristen im Fuhrpark | Administrator, Disponent | Abgelaufene und in 30 Tagen fällige Prüffristen der Fahrzeuge (HU, SP, Tacho, Wartung), die dringendsten zuerst. Die Kachel erscheint nur, wenn es etwas zu tun gibt. Mehr unter [Fristen](/hilfe/fuhrpark#fristen). |
| Fällige Fristen beim Personal | Administrator, Disponent | Abgelaufene und in 30 Tagen fällige Nachweise der Fahrer (Führerschein, P-Schein, Fahrerkarte, Code 95, Untersuchung), die dringendsten zuerst. Die Kachel erscheint nur, wenn es etwas zu tun gibt. Mehr unter [Fristen](/hilfe/fahrer#fristen). |
| Zuletzt bearbeitete Kunden | Administrator, Disponent, Buchhaltung | Die fünf zuletzt angelegten oder geänderten Kunden mit Direktlink. Archivierte Kunden erscheinen hier nicht. |
| Ihre Einsätze | Fahrer | Hier erscheinen künftig Ihre Fahrten. Bis dahin steht dort ein Hinweis. |

### Die Einrichtungs-Checkliste {#einrichtung}

Die Software erkennt selbst, welche Punkte erledigt sind, Sie müssen nichts abhaken:

1. Firmenname und Adresse eingetragen
2. Steuernummer oder USt-IdNr. eingetragen
3. Bankverbindung (IBAN) eingetragen
4. Logo hochgeladen
5. Ersten Kunden angelegt

Offene Punkte sind Verweise: Ein Klick führt Sie an die richtige Stelle, das Fragezeichen daneben erklärt sie. Sobald **alle** Punkte erledigt sind, verschwindet die Kachel.

### Die Arbeitsliste „Was steht an?“ {#arbeitsliste}

Arbeiten Sie die Liste von oben nach unten ab. Ist ein Punkt erledigt, verschwindet er, oder der nächste Schritt steht da.

- **Oben:** alles zu Reisen und Fahrten des gewählten Zeitraums, der nächste Termin zuerst. Rechts oben wählen Sie **1 Woche**, **1 Monat** oder **3 Monate**. Die Liste beginnt immer mit einer Woche. Ist alles geplant, steht dort „Beim Fahrer“ und ab wann Sie die Fahrt rückerfassen können. Ab dem ersten Fahrttag führt die Taste **Rückerfassen** direkt dorthin.
- **Darunter:** was liegen geblieben ist, unabhängig vom Zeitraum, das Älteste zuerst. Zum Beispiel geplante Reisen ohne Angebot (auch wenn sie erst in vielen Monaten stattfinden), Fahrten ohne Rückerfassung, fehlende Rechnungen, Entwürfe, Angebote ohne Antwort und überfällige Zahlungen. Fahrten ohne Datum stehen am Ende.
- **Spätere Fahrten** stehen nicht in der Liste, unten steht nur ihre Anzahl. Sind Fahrten darunter, die **umzuplanen** sind (doppelt verplant, abwesend oder gesperrt), steht das rot daneben, mit dem Weg dorthin. Sie erscheinen von selbst, wenn ihr Termin näher rückt.
- **Ganz unten:** gestellte Rechnungen, die noch nicht fällig sind. 3 Tage vor der Fälligkeit rücken sie nach oben.
- **Nichts geht verloren:** Eine Reise steht von der Planung bis zur bezahlten Rechnung in der Liste. Bekommt der Kunde nach einer Absage oder einem Storno Geld zurück, steht der Betrag da, bis Sie die Rückzahlung erfasst haben. Ist gerade nichts zu tun und der Termin liegt nach dem gewählten Zeitraum, wird sie unten mitgezählt. Jede Fahrt bis zur Bezahlung finden Sie unter [Fahrtaufträge](/hilfe/fahrten#fahrten-zu-tun).

## So entstehen die Belege {#belegkette}

Drei Sätze genügen: **Jede Fahrt ist eine Reise. Jeder Bus der Reise hat einen Fahrtauftrag. Jeder Beleg entsteht aus dem vorigen.**

| Schritt | So entsteht er | Wie oft |
|---|---|---|
| **1. Reise** | **Neue Reise planen**, **Angebot erstellen** in der Streckenplanung oder ein Angebot von Hand (die Reise entsteht dann im Hintergrund) | eine je Fahrt |
| **2. Angebot** | aus den Strecken der Reise | eines gilt, ein neues ersetzt das alte |
| **3. Auftragsbestätigung** | aus dem Angebot. Hat der Kunde schon am Telefon zugesagt, auch gleich aus der Reise | eine gilt; ändert sich etwas, wird sie storniert und neu angelegt |
| **4. Fahrtauftrag** | von selbst, sobald Sie die Auftragsbestätigung festschreiben | einer je Fahrt und Bus |
| **5. Anzahlungsrechnung** | aus der Auftragsbestätigung, freiwillig | eine |
| **6. Rechnung** | aus der Auftragsbestätigung, nach der Rückerfassung | eine, eine bezahlte Anzahlung wird abgezogen |
| **7. Stornorechnung** | mit **Stornieren** an einer Rechnung oder Anzahlungsrechnung | eine je Beleg |

**Wo stehe ich?** Auf der Reise und oben in jedem Beleg steht derselbe Ablauf, darunter genau **ein nächster Schritt** mit seiner Taste und alle Belege der Reise:

`Strecken → Angebot → Auftrag → Fahrtauftrag → Rückerfassung → Rechnung → Bezahlt`

Der Balken hat zwei farbige Bereiche: **Vor der Fahrt** (bis zum Fahrtauftrag) und **Nach der Fahrt** (ab der Rückerfassung).

**Ändert sich etwas?** Im Entwurf ändern Sie es direkt. Danach heißt die Taste **Angebot bearbeiten** oder, wenn der Kunde schon zugesagt hat, **Stornieren und neu**. Siehe [Wenn sich etwas ändert](/hilfe/belege#aendern).

**Zwei Wege brauchen keine Reise:** [regelmäßige Fahrten](/hilfe/fahrten#regelmaessige-fahrten) mit ihrer Monatsrechnung und eine Rechnung ohne Fahrt, zum Beispiel eine Stornogebühr.

## Aufbau der Oberfläche {#aufbau}

- **Seitenleiste (links):** Oben steht der Firmenname (ein Klick darauf führt wie der Menüpunkt **Was steht an?** zur Startseite), darunter **Alles durchsuchen** und das Menü, unten die Hilfe und Ihr Benutzermenü mit **Handbuch** und **Abmelden**.
- **Menü:** Es ist nach dem Arbeitsablauf geordnet: **Reisen**, **Belege**, **Fahrtaufträge**, **Streckenplanung** und **Tour-Archiv** (wie alles zusammenhängt: [So ist die Software aufgebaut](/hilfe/fahrten#konzept)), darunter **Kunden**, **Fahrzeuge**, **Fahrer**, darunter **Benutzer**, **Datensicherung** und **Einstellungen**. Der aktuelle Bereich ist hervorgehoben. Welche Einträge Sie sehen, hängt von Ihrer [Rolle](/hilfe/anmeldung#rollen) ab.
- **Arbeitsbereich (rechts daneben):** Hier erscheint die gewählte Seite. Nur dieser Bereich scrollt.

Die Farbe der Oberfläche und das Logo stellt der Administrator unter [Einstellungen](/hilfe/einstellungen#erscheinungsbild) ein.

## Listen und Formulare bedienen {#bedienung}

**In jeder Liste:**

- Ein **Klick auf eine Zeile** öffnet den Datensatz.
- Der Cursor steht schon in der Suche. Die **Pfeiltasten** wählen eine Zeile, **Enter** öffnet sie.
- Die Symbole **rechts** in der Zeile sind weitere Aktionen, zum Beispiel Drucken oder Archivieren.
- Kommen Sie zurück, steht die Liste wie vorher und die Zeile ist markiert.

**In jedem Formular:**

- **Zurück** steht oben links.
- Sobald Sie etwas ändern, erscheint unten eine dunkle Leiste mit **Speichern** (oder <kbd>Strg</kbd>+<kbd>S</kbd>) und **Verwerfen**.
- Alle Tasten stehen **oben rechts**, zum Beispiel **Drucken** oder **Archivieren**. Bei Reisen, Belegen und Fahrtaufträgen steht die eine Taste, die jetzt dran ist, farbig gefüllt im Kasten **Nächster Schritt**.
- Verlassen Sie die Seite mit ungespeicherten Eingaben, fragt die Software vorher nach.
- Weitere Angaben und seltene Aktionen stehen, wo es sie gibt, in der **rechten Spalte**.

## Alles durchsuchen {#alles-durchsuchen}

**Alles durchsuchen** in der Seitenleiste (oder <kbd>Strg</kbd>+<kbd>K</kbd>) findet Kunden, Reisen, Belege und Fahrtaufträge an einer Stelle. Geben Sie mindestens zwei Zeichen ein; gesucht wird wie in den Listen. Die **Pfeiltasten** wählen einen Treffer, **Enter** öffnet ihn. Je Bereich erscheinen höchstens fünf Treffer.

## Hilfe aufrufen {#hilfe-aufrufen}

Zu jeder Seite gibt es passende Hilfe, die Sie auf drei Wegen erreichen:

1. **Hilfe (F1)** unten in der Seitenleiste oder die Taste <kbd>F1</kbd>: Ein Fenster am rechten Rand zeigt den Text zur aktuellen Seite. Die Seite bleibt dabei bedienbar. Wechseln Sie die Seite oder den Reiter, folgt das Hilfefenster.
2. **Kleine Fragezeichen neben schwierigen Feldern** (zum Beispiel bei der IBAN): Sie öffnen die Hilfe direkt an der passenden Stelle.
3. **Handbuch im Benutzermenü** (unten links auf Ihren Namen klicken): Die vollständige Hilfe mit Themenliste und Suche.

Im Hilfefenster bringt Sie **Im Handbuch öffnen** auf die große Hilfeseite, genau an dieselbe Stelle.

**Welche Version läuft hier?** Auf der Hilfeseite steht links unter den Themen die **Version**, zum Beispiel „Programm: 60.11, Datenbank: 60“. Die Zahl vor dem Punkt ist der Stand der Datenbank, den das Programm braucht. Die Zahl dahinter zählt die Programmänderungen seitdem. Je höher, desto neuer. Steht darunter **Programm und Datenbank passen zusammen**, ist alles in Ordnung. Sonst steht dort, was nicht passt. Nennen Sie die Version, wenn Sie ein Problem melden.

> Tipp: Über die Suche auf der Hilfeseite finden Sie Begriffe in allen Themen, zum Beispiel „Dublette“ oder „Debitor“.
