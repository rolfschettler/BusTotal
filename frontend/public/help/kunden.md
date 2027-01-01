# Kundenverwaltung {#kundenverwaltung}

Hier verwalten Sie Firmen, Schulen, Vereine, Reisebüros und Privatpersonen, für die Sie fahren. Der Bereich ist für Administrator, Disponent und Buchhaltung zugänglich.

## Kundenliste {#kundenliste}

Die Liste zeigt 20 Kunden pro Seite, sortiert nach Name.

- **Suche:** Das Suchfeld durchsucht Firmenname, Vor- und Nachname, Kundennummer, Debitorennummer, E-Mail, Ort und Postleitzahl. Die Suche startet kurz nach der letzten Eingabe. Groß- und Kleinschreibung sowie Umlaute spielen keine Rolle: „muller“ findet auch „Müller“.
- **Treffer sind gelb markiert**, direkt in der Liste. Steckt der Treffer in einem Feld, das die Liste nicht zeigt (zum Beispiel die Debitorennummer), erscheint unter dem Namen der Hinweis „Treffer in Debitorennr.“, ebenfalls markiert.
- **Art:** Die Schnellfilter über der Liste zeigen nur eine Kundenart, zum Beispiel nur Schulen.
- **Archivierte:** Mit diesem Häkchen sehen Sie statt der aktiven die [archivierten](#archivieren) Kunden.

- **Sortieren:** Ein Klick auf eine Spaltenüberschrift sortiert die ganze Liste danach, ein zweiter Klick dreht die Richtung um. Die Sortierung gilt für alle Seiten. Die sortierte Spalte ist farbig hervorgehoben und trägt einen Pfeil. Leere Felder stehen immer am Ende.
- **Vorschau und Öffnen:** Auf breiten Bildschirmen zeigt ein **Klick** auf eine Zeile rechts die Vorschau mit Kontakt, Anschrift und den neuesten Belegen; **Doppelklick**, **Enter** oder **Kunde öffnen** öffnen den Kunden. Auf schmaleren Bildschirmen öffnet schon der Klick. Mit der Tastatur: Der Cursor steht schon in der Suche, die **Pfeiltasten** wählen eine Zeile. Kommen Sie zurück, ist die Zeile markiert.
- **Archivieren:** Das **Archiv-Symbol** rechts in der Zeile [archiviert](#archivieren) den Kunden nach einer Rückfrage. In der Ansicht „Archivierte“ steht für den Administrator stattdessen ein Pfeil zum **Wiederherstellen**.
- **Aktualisieren:** Lädt die Liste neu.
- **Kopfzeile fest:** Beim Scrollen bleiben Titel, Suchleiste und Spaltenüberschriften sichtbar.


## Kunde anlegen {#kunde-anlegen}

Wählen Sie **Neuer Kunde** und füllen Sie die Stammdaten aus. Pflicht ist je nach Art:

- **Firma, Schule, Verein, Reisebüro:** der Firmen- bzw. Organisationsname
- **Privatperson:** der Nachname

Alles andere ist freiwillig. Beim Speichern vergibt das System automatisch die [Kunden- und Debitorennummer](#nummern).

Während Sie tippen, prüft die Software, ob es den Kunden schon gibt, und zeigt gegebenenfalls eine [Warnung](#dubletten).

## Kunden- und Debitorennummer {#nummern}

Jeder Kunde bekommt zwei Nummern, die Sie nicht selbst vergeben oder ändern können:

- **Kundennummer**, zum Beispiel `K-00001`: fortlaufend für alle Kunden.
- **Debitorennummer**, zum Beispiel `10000`: das Konto, unter dem der Kunde später in der Buchhaltung (DATEV) geführt wird. Die Zählung beginnt bei 10000.

Beide Nummern bleiben dauerhaft bestehen, auch wenn ein Kunde archiviert oder anonymisiert wird. Wie die Nummern aufgebaut sind, stellt der Administrator unter [Nummernkreise](/hilfe/einstellungen#nummernkreise) ein.

## Mögliche Dubletten {#dubletten}

Die Software warnt, wenn es einen ähnlichen Kunden schon gibt. Als ähnlich gilt:

- die **gleiche E-Mail-Adresse**,
- der **gleiche Firmenname** (Groß- und Kleinschreibung spielt keine Rolle) oder
- der **gleiche Vor- und Nachname mit gleicher Postleitzahl**.

Die Warnung ist ein Hinweis, kein Verbot: Sie können trotzdem speichern, wenn es wirklich ein anderer Kunde ist. Ein Klick auf den Namen in der Warnung öffnet den vorhandenen Kunden in einem neuen Tab.

## Stammdaten {#stammdaten}

Auf dem Reiter **Stammdaten** pflegen Sie:

- **Kunde:** Art, Name, Anrede.
- **Kontakt:** E-Mail, Telefon, Mobil, Webseite.
- **Rechnungsadresse:** Straße, PLZ, Ort, Land (zweistelliger Code, zum Beispiel `DE`).
- **Rechnung:** USt-IdNr. (Format `DE123456789`) und das **Zahlungsziel in Tagen**. Lassen Sie das Zahlungsziel leer, gilt der Standard Ihrer Firma aus den [Einstellungen](/hilfe/einstellungen#firmendaten). Will der Kunde Rechnungen an eine eigene Adresse, tragen Sie sie unter **E-Mail für Rechnungen** ein. Sonst gehen sie an seine E-Mail-Adresse.
- **Notizen:** interne Hinweise, die nur Ihre Mitarbeiter sehen.

Rechts neben dem Formular stehen die [Nummern](#nummern), eine mögliche [Dublette](#dubletten), **Belege anzeigen** (die Belegliste nur mit diesem Kunden) und der Datenschutz. Oben rechts stehen **Archivieren** und **Neue Fahrt** (der Kunde ist dann schon gewählt).

Speichern Sie mit **Speichern** oder mit <kbd>Strg</kbd>+<kbd>S</kbd>. **Verwerfen** nimmt Ihre Eingaben zurück. Verlassen Sie die Seite mit ungespeicherten Eingaben, fragt die Software vorher nach. Änderungen werden im [Änderungsprotokoll](/hilfe/datenschutz#protokoll) mit altem und neuem Wert festgehalten.

## E-Rechnung beim Kunden {#e-rechnung}

Unter **Rechnung** gibt es zwei Angaben für die E-Rechnung:

- **E-Rechnung statt PDF:** Kennzeichnet Kunden, die ihre Rechnungen elektronisch im Format **XRechnung** erhalten. Das gilt für Firmenkunden und öffentliche Auftraggeber (Schulträger, Kommunen, Behörden). Privatkunden brauchen es nicht.
- **Leitweg-ID / Käuferreferenz:** Öffentliche Auftraggeber nennen sie in ihrer Bestellung oder im Vertrag (Beispiel `04011000-1234512345-06`). Sie ist dort Pflicht, sonst nimmt das Rechnungsportal die Rechnung nicht an. Bei Firmenkunden tragen Sie eine Bestell- oder Referenznummer ein, wenn der Kunde eine verlangt. Erlaubt sind Buchstaben, Ziffern und die Zeichen `. _ / -`, höchstens 46 Zeichen.

Ist **E-Rechnung statt PDF** gesetzt, entsteht beim Festschreiben jeder Rechnung dieses Kunden zusätzlich die **XRechnung** (XML). Sie hängt am Beleg und lässt sich dort herunterladen, siehe [E-Rechnung](/hilfe/belege#e-rechnung).

**Was beim Kunden vorhanden sein muss:** Name und Anschrift (Straße, PLZ, Ort, Land) und entweder eine **E-Mail-Adresse** oder eine **Leitweg-ID**. Fehlt das, wird die Rechnung nicht festgeschrieben, und die Meldung nennt, was fehlt.

**Ältere Rechnungen:** Stellen Sie einen Kunden erst später auf E-Rechnung um, entsteht die XML seiner bereits festgeschriebenen Rechnungen mit **E-Rechnung erstellen** im Beleg, einmal und danach unverändert.

## Ansprechpartner {#ansprechpartner}

Beim Kunden können Sie mehrere Ansprechpartner hinterlegen, zum Beispiel die Sekretärin und den Reiseleiter eines Vereins.

- Pflicht ist nur der **Nachname**.
- Ein Ansprechpartner kann als **Hauptansprechpartner** markiert werden (Stern in der Liste). Es gibt immer höchstens einen: Markieren Sie einen anderen, verliert der bisherige die Markierung.
- Mit **Bearbeiten** und **Löschen** ändern Sie Einträge. Das Löschen müssen Sie bestätigen.

## Adressen {#adressen}

Zusätzlich zur Rechnungsadresse können Sie weitere Adressen hinterlegen, vor allem **Abholpunkte** für Busreisen.

- **Art:** Abholung, Lieferung oder Sonstige.
- **Pflichtfelder:** Straße, PLZ und Ort.
- Die Bezeichnung (zum Beispiel „Schulhof“) hilft, mehrere Adressen auseinanderzuhalten.

## Archivieren und Wiederherstellen {#archivieren}

Kunden werden nicht gelöscht, sondern **archiviert**. So bleiben sie für spätere Belege erhalten.

- **Archivieren:** Auf der Kundenseite oben rechts oder in der Liste über das Archiv-Symbol. Der Kunde verschwindet aus der Liste.
- **Archivierte ansehen:** In der Liste das Häkchen **Archivierte** setzen. Archivierte Kunden sind nur lesbar.
- **Wiederherstellen:** Nur der Administrator kann einen archivierten Kunden wieder aktivieren.

Sollen die persönlichen Daten eines Kunden wirklich entfernt werden, lesen Sie [Löschung: Anonymisieren](/hilfe/datenschutz#anonymisieren).
