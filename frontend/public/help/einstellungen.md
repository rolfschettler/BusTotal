# Einstellungen {#einstellungen}

Die Einstellungen gelten für Ihre ganze Firma. Administrator, Disponent und Buchhaltung dürfen sie ansehen, **ändern darf sie nur der Administrator**. Für Disponent und Buchhaltung sind die Felder grau und es gibt keine Schaltflächen zum Speichern. Fahrer sehen die Einstellungen nicht.

## Firmendaten {#firmendaten}

Auf dem Reiter **Firmendaten** pflegen Sie Name, Rechtsform, Geschäftsführer, Handelsregister, Adresse, Kontakt, Steuernummer, USt-IdNr. und Bankverbindung. Diese Angaben erscheinen später auf Ihren Belegen.

Weitere Angaben:

- **Bundesland:** Das Land Ihres Betriebssitzes. Es bestimmt, welche Feiertage die [Preisfindung](/hilfe/einstellungen#preise-zuschlaege) erkennt, denn Feiertage gelten nicht in jedem Land. Ohne Angabe werden nur Samstag und Sonntag erkannt.
- **Zahlungsziel (Tage):** Der Standard für alle Kunden, die kein eigenes Zahlungsziel haben (Voreinstellung 14 Tage).
- **Briefkopf und Fußzeile:** Freie Texte für Belege, zum Beispiel Hinweise oder Geschäftsbedingungen.
- **USt-IdNr.:** zwei Großbuchstaben als Länderkürzel, danach Ziffern oder Buchstaben, zum Beispiel `DE123456789`.
- **Für die E-Rechnung** brauchen Sie in den Firmendaten zusätzlich **Telefon**, **E-Mail**, **IBAN** und entweder die USt-IdNr. oder die Steuernummer. Die XRechnung nennt Telefon und E-Mail als Kontakt des Rechnungsstellers. Fehlt eines davon, wird eine Rechnung an einen E-Rechnungs-Kunden nicht festgeschrieben, die Meldung nennt das Fehlende. **Handelsregister** (zum Beispiel „Amtsgericht Hamburg, HRB 12345“) und **Geschäftsführung** sind für die Prüfung keine Pflicht, gehören bei einer GmbH aber auf jede Rechnung (§ 35a GmbHG). {{app}} druckt sie in die Fußzeile des PDFs und nennt sie in der E-Rechnung als rechtliche Angabe. Prüfdienste warnen, wenn die Registernummer fehlt. Siehe [E-Rechnung](/hilfe/belege#e-rechnung).

Speichern Sie mit **Speichern** am Ende der Seite. Bei einem Fehler markiert die Seite das betroffene Feld rot.

### IBAN und BIC {#iban}

- Die **IBAN** darf mit oder ohne Leerzeichen eingegeben werden. Die Software prüft die Prüfziffer und lehnt Tippfehler ab. Gespeichert wird sie ohne Leerzeichen und in Großbuchstaben.
- Die **BIC** hat 8 oder 11 Stellen und wird in Großbuchstaben eingegeben, zum Beispiel `COBADEFFXXX`.

## Erscheinungsbild {#erscheinungsbild}

Hier gestalten Sie die Oberfläche in den Farben und mit dem Logo Ihrer Firma. Die Änderung gilt nach dem Speichern für alle Ihre Benutzer, auch auf der Anmeldeseite.

### Markenfarbe {#markenfarbe}

Wählen Sie die Farbe über den Farbwähler oder tragen Sie den Farbcode ein, zum Beispiel `#1d4e89`. Die **Vorschau** zeigt, wie Knöpfe und Links aussehen werden. Die Farbe färbt das Firmenzeichen in der Seitenleiste, den aktiven Menüpunkt, Knöpfe und Links.

Die Schrift auf der Markenfarbe wird **automatisch schwarz oder weiß**, je nachdem, was besser lesbar ist. Sie können also auch helle Farben wie Gelb wählen.

### Logo {#logo}

Mit **Logo hochladen …** wählen Sie eine Bilddatei. Das Logo erscheint oben auf der Startseite und auf der Anmeldeseite.

- Erlaubt sind **PNG, JPG und WebP** bis **1 MB**.
- SVG-Dateien sind aus Sicherheitsgründen nicht erlaubt.
- Das Dateiformat wird am Inhalt geprüft, nicht am Dateinamen. Eine umbenannte Textdatei wird abgelehnt.
- Ein neues Logo ersetzt das alte. Mit **Entfernen** nehmen Sie es wieder heraus.

Das Logo wird sofort gespeichert, Sie müssen nicht zusätzlich auf **Speichern** klicken.

## Steuersätze {#steuersaetze}

Ihre Firma startet mit **19 %** (Regelsteuersatz), **7 %** (ermäßigt) und **0 %** (steuerfrei).

- Mit **Speichern** in der Zeile ändern Sie Bezeichnung, Satz oder Aktiv-Kennzeichen.
- Neue Sätze legen Sie in der letzten Zeile mit **Anlegen** an.
- Sätze werden nicht gelöscht, sondern auf **inaktiv** gestellt.

Wenn später Rechnungen erstellt werden, behalten sie den Steuersatz, der bei der Rechnung galt. Eine spätere Änderung hier verändert bereits geschriebene Rechnungen nicht.

## Nummernkreise {#nummernkreise}

Ein Nummernkreis legt fest, wie fortlaufende Nummern aussehen, zum Beispiel für Rechnungen. Es gibt Kreise für Kundennummer, Debitorennummer, Angebot, Auftrag, Auftragsbestätigung, Rechnung und Gutschrift. Für jeden Kreis stellen Sie ein:

| Feld | Bedeutung |
|---|---|
| Präfix | Kürzel vor der Nummer, zum Beispiel `RE`. Erlaubt sind Buchstaben, Ziffern und Bindestrich. |
| Jahr | Ob das Jahr in der Nummer steht. |
| Stellen | Mit wie vielen Stellen die Zahl aufgefüllt wird (`00001` hat 5 Stellen). |
| Neu im Jahr | Ob die Zählung zum Jahreswechsel wieder bei 1 beginnt. |
| Nächste Nr. | Die Zahl, die als Nächstes vergeben wird. |
| Vorschau | So sieht die nächste Nummer aus, zum Beispiel `RE-2026-00001`. |

### Regeln für lückenlose Nummern {#nummern-regeln}

Belegnummern müssen nach den Grundsätzen ordnungsmäßiger Buchführung (GoBD) fortlaufend und ohne Lücken vergeben werden. Deshalb gilt:

- Die **nächste Nummer kann nur erhöht, nie verkleinert werden.** Sonst könnten Nummern doppelt vergeben werden. Versuchen Sie es trotzdem, erscheint ein Hinweis mit der kleinstmöglichen Zahl.
- Eine Nummer wird **nur dann verbraucht, wenn der Beleg wirklich gespeichert wurde.** Scheitert das Speichern, bleibt die Nummer frei.
- Zwei Benutzer, die gleichzeitig einen Beleg anlegen, erhalten nie dieselbe Nummer.

> Ändern Sie Präfix, Jahr oder Stellen nur zu Beginn eines Geschäftsjahres und bevor Belege dieser Art existieren. Bereits vergebene Nummern ändern sich dadurch nicht.

## Betriebshöfe {#betriebshoefe}

Der Reiter **Betriebshöfe** enthält die Standorte Ihrer Firma, von denen aus Fahrten starten und enden. Eine Firma kann mehrere haben. Nur der Administrator kann sie ändern.

- **Anlegen:** Name und Adresse eintragen (Straße, Postleitzahl, Ort) und **Anlegen** wählen. Die Software sucht die Adresse einmal und speichert den Ort mit seinen Koordinaten. Darunter steht „Gespeichert: …“. Wird kein Ort gefunden, erscheint eine Meldung und nichts wird gespeichert. Passen mehrere Orte oder ist die Hausnummer nicht bekannt, erscheinen die Treffer unter der Adresse: Mit einem Klick auf den richtigen wird gespeichert. Ihre Adresse bleibt so stehen, wie Sie sie geschrieben haben.
- **Standard:** Genau ein Betriebshof ist der Standard. Er ist in der [Streckenplanung](/hilfe/strecken#betriebshof) vorgewählt. Der erste angelegte Betriebshof ist automatisch der Standard. Mit **Als Standard** wechseln Sie. Wird der Standard gelöscht, übernimmt der nächste.
- **Ändern:** Ändern Sie nur den Namen, wird nichts neu gesucht. Ändern Sie die Adresse, wird der neue Ort gesucht.
- **Dieselbe Adresse nie zweimal:** Eine Adresse, die schon einmal gesucht wurde, wird nicht erneut beim Adressdienst angefragt, auch nicht bei einem anderen Betriebshof.

## Dienste {#dienste}

Unter **Dienste** (nur Administratoren) tragen Sie den Zugangsschlüssel für den Routing- und Adressdienst ein, den die Streckenplanung nutzt.

- **Eigener Schlüssel:** Ihre Firma hat ein eigenes Kontingent und teilt es mit niemandem. Läuft der Schlüssel ab oder ist das Kontingent erschöpft, betrifft das nur Ihre Firma, und Sie beheben es hier selbst.
- **Ohne eigenen Schlüssel** gilt als Rückfall der allgemeine Schlüssel des Servers. Den teilen sich mehrere Firmen, das Kontingent kann dann schneller erschöpft sein.
- **Verbindung prüfen** schickt eine kleine Anfrage und sagt, ob der Schlüssel funktioniert, oder nennt die Ursache. Das zählt eine Anfrage vom Kontingent.
- Der Schlüssel wird verschlüsselt gespeichert und nie wieder angezeigt, nur seine letzten vier Zeichen. Er steht auch nicht im Änderungsprotokoll.
- Einen Schlüssel erhalten Sie kostenlos bei openrouteservice.org (Konto, Dashboard, Token).

## E-Mail {#e-mail}

Im Reiter **E-Mail** richtet der Administrator das Postfach ein, über das {{app}} Belege und Fahrtaufträge verschickt. Die Angaben finden Sie beim Anbieter Ihres Postfachs, meist unter „SMTP“ oder „Postausgang“.

- **Absenderadresse und Absendername** sieht der Empfänger. Antworten kommen an diese Adresse.
- **Server und Port:** Port 465 oder 587. {{app}} sendet nur verschlüsselt.
- **Benutzername und Passwort** des Postfachs. Das Passwort wird verschlüsselt gespeichert und nie wieder angezeigt. Ändern Sie Server oder Benutzername, geben Sie es neu ein.
- **Kopie jeder Mail an:** Ihr Archivpostfach. Dort finden Sie jede verschickte Mail mit Anhang wieder. Der Empfänger sieht diese Adresse nicht. Bleibt das Feld leer, gibt es keine Kopie.

Nach dem Speichern klicken Sie auf **Testmail senden …**. Ein Fenster fragt, an welche Adresse sie gehen soll. Nehmen Sie eine, deren Mails Sie lesen können. Eine Kopie geht an das Archivpostfach. Die Testmail geht auch hinaus, wenn der Versand an Kunden und Fahrer auf dem Server noch ausgeschaltet ist. Sehen Sie in beiden nach, auch im Spam-Ordner.

> **Die Absenderadresse muss auch Mails empfangen können.** Dorthin kommen die Antworten Ihrer Kunden und die Meldung, wenn eine Mail nicht zugestellt wurde.

> **Microsoft 365 und Google:** Das normale Passwort genügt dort oft nicht. Fragen Sie den Betreuer Ihres Postfachs, ob die Anmeldung mit Benutzername und Passwort für den Versand (SMTP) eingeschaltet ist oder ob Sie ein App-Passwort brauchen.

> **Versand ausgeschaltet?** Steht oben, dass der Versand auf diesem Server noch ausgeschaltet ist, kann ihn nur der Betreiber einschalten. Nach dem Zurückspielen einer Sicherung in eine andere Firma fehlt das Passwort mit Absicht, damit von dort nichts an echte Kunden geht.

### Texte der Mails {#e-mail-texte}

Unter **Texte** wählen Sie, zu welcher Mail der Text gehört, zum Beispiel Angebot oder Rechnung, und ändern **Betreff** und **Text**. Angaben wie Nummer oder Anrede fügen Sie mit den Tasten darunter ein. Beim Senden steht dort der richtige Wert. Fehlt er, entfällt die ganze Zeile: Eine bezahlte Rechnung nennt zum Beispiel keine Fälligkeit mehr.

Die **Signatur** steht unter jeder Mail. Lassen Sie sie leer, nimmt {{app}} Gruß, Name und Adresse aus den [Firmendaten](#firmendaten).

## Dieser PC {#dieser-pc}

Hier legen Sie fest, in welchem Ordner **E-Rechnungen** (XML und ZUGFeRD) auf diesem PC landen. Jeder Benutzer kann das für seinen Arbeitsplatz einstellen.

1. Klicken Sie auf **Ordner wählen …** und wählen Sie einen Ordner, zum Beispiel „E-Rechnungen“ unter „Dokumente“. Auch ein Netzlaufwerk geht.
2. Fragt der Browser, ob er den Ordner bearbeiten darf, erlauben Sie es.

Ab dann legt die Taste **XML herunterladen** in der [Rechnung](/hilfe/belege#e-rechnung) die Datei dort ab, ohne weitere Auswahl.

- **Gilt nur hier:** Die Wahl gehört zu diesem PC und diesem Browser. An einem anderen PC wählen Sie den Ordner einmal neu.
- **Rückfrage des Browsers:** Nach einem Neustart kann der Browser noch einmal um Erlaubnis fragen. Wählen Sie „Bei jedem Besuch zulassen“, wenn er es anbietet.
- **Ordner nicht erreichbar:** Dann liegt die Datei im Download-Ordner, und unter der Taste steht der Grund. Es geht nie eine Datei verloren.
- **Nur Chrome und Edge:** Andere Browser können das nicht, dort bleibt es beim Download-Ordner.

## Preise {#preise}

Der Reiter **Preise** legt fest, wie die Software beim [Angebot aus der Streckenplanung](/hilfe/strecken#angebot-aus-tour) die Positionen vorschlägt. Alle Preise sind netto, ein Preis von **0** schaltet den Bestandteil aus. Nur der Administrator kann sie ändern.

- **Preis je km:** wird mit den Kilometern der Tour multipliziert.
- **Leerfahrt (%):** Zu diesem Anteil werden Leerkilometer (Anfahrt und Rückfahrt zum Betriebshof) berechnet. 100 heißt: voll, 0: gar nicht.
- **Stundensatz:** je Stunde Lenkzeit laut Planung und je Fahrer.
- **Tagespauschale:** je Bus und Tag von der Abfahrt bis zur Rückkehr, auch bei zwei Fahrern nur einmal. Tage, an denen der Bus am Ziel steht, zählen mit. Auch die Wartezeit des Fahrers am Ziel ist damit abgegolten. Wollen Sie sie extra berechnen, fügen Sie im Angebot mit **Position hinzufügen** eine eigene Position ein.
- **Übernachtung:** je Nacht und Fahrer (Nächte = Tage minus eins).
- **Mindestpreis:** Liegt die Summe darunter, kommt eine Position „Mindestpreis-Ausgleich“ dazu.
- **Steuersatz je Fahrtart:** siehe unten.

### Steuersatz je Fahrtart {#preise-steuersatz}

Unter **Steuersatz je Fahrtart** stehen drei Sätze. Welche Fahrtart welchen Satz bekommt, erklärt [Fahrtart und Steuersatz](/hilfe/belege#fahrtart).

- **Regelsatz (%):** für Gelegenheitsverkehr (Charter, Ausflug, Gruppenfahrt, Mietbus) und Sonstiges. Standard 19.
- **Linienverkehr (%):** für genehmigten Linienverkehr, nur bis 50 km. Standard 7.
- **Schulfahrten (%):** für Schüler- und Schulträgerfahrten, nur bis 50 km. Standard 7.

Die Sätze sind die **Vorbelegung**: Wählt jemand im Beleg die Fahrtart, stellt sich der Satz ein. Im Beleg lässt er sich je Position ändern. Gerechnet wird mit dem Satz der Position, nicht mit dieser Einstellung. Rechnungen behalten den Satz, der bei der Rechnung galt.

### Zuschläge für Wochenende und Feiertage {#preise-zuschlaege}

Unter **Zuschläge für Wochenende und Feiertage** tragen Sie je einen Prozentsatz für **Samstag**, **Sonntag** und **Feiertag** ein. Beim [Angebot aus der Streckenplanung](/hilfe/strecken#angebot-aus-tour) setzt die Software die Zuschläge selbst, sobald die Tour einen Starttermin hat.

- **So wird gerechnet:** Die Summe der Positionen wird gleichmäßig auf die Kalendertage der Tour verteilt (vom Starttag bis zum Endtag). Jeder Samstag, Sonntag oder Feiertag bekommt seinen Satz auf diesen Tagesanteil. Beispiel: 1.000 € auf drei Tage, ein Sonntag mit 50 % ergibt 166,67 € Zuschlag.
- **Je Art eine Position:** „Zuschlag Samstag“, „Zuschlag Sonntag“ und „Zuschlag Feiertag“ mit den betroffenen Tagen in der Beschreibung.
- **Nie doppelt:** Trifft auf einen Tag mehr als ein Satz zu (ein Feiertag auf einem Sonntag), gilt nur der höchste.
- **Feiertage nach Bundesland:** Sie gelten je Land verschieden (zum Beispiel Fronleichnam, Allerheiligen oder der Reformationstag). Maßgeblich ist das Bundesland aus den [Firmendaten](/hilfe/einstellungen#firmendaten). In der Streckenplanung können Sie es für eine Tour ändern, etwa bei einer Fahrt, die in einem anderen Land liegt.
- **Nicht erkannt:** Feiertage, die nur in Teilen eines Landes gelten (zum Beispiel Mariä Himmelfahrt in Bayern oder das Augsburger Friedensfest). Tragen Sie dafür den Zuschlag von Hand ein.
- **Zusammen mit dem Zuschlag von Hand:** Der Prozentzuschlag aus der Streckenplanung rechnet auf die Summe vor den Tageszuschlägen und kommt zusätzlich.
- **Tag in deutscher Zeit:** Maßgeblich ist der Kalendertag in Deutschland, nicht der in UTC.

### Preise je Fahrzeugtyp {#preise-fahrzeugtyp}

Ein Doppeldecker kostet mehr als ein Minibus. Darum können Sie unter **Preise je Fahrzeugtyp** für jeden Typ (Reisebus, Doppeldeckerbus, Midibus, Minibus, Sonstiges) eigene Werte für Preis je km, Stundensatz, Tagespauschale, Übernachtung und Mindestpreis eintragen.

- **Leeres Feld:** Es gilt der Standardpreis darüber. Er steht grau im Feld („Standard: 1.80“).
- **0:** schaltet den Bestandteil für diesen Typ aus, auch wenn der Standardpreis etwas anderes sagt.
- **Leerfahrt (%) und die Steuersätze je Fahrtart** gelten für alle Typen gleich.
- Welcher Typ gilt, richtet sich nach dem Fahrzeug, das in der Streckenplanung gewählt ist. **Ohne Fahrzeug** gelten die Standardpreise.
- Ein Typ, bei dem alle Felder leer sind, hat keine eigenen Preise. Das Kennzeichen „eigene Preise“ an der Überschrift zeigt, welche Typen abweichen.

> Das ist eine Vorlage zum Ausprobieren, **nicht das endgültige Kalkulationsschema**. Welche Bestandteile Ihr Betrieb abrechnet und mit welchen Sätzen, stimmen Sie mit Ihrer Kalkulation und Ihrem Steuerberater ab. Ein Preis, der zu doppelten Positionen führt (zum Beispiel Preis je km und Stundensatz gleichzeitig), ist Ihre Entscheidung.
