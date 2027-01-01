# Fahrten anlegen, durchführen und abrechnen {#fahrten}

Diese Anleitung führt Sie in der Reihenfolge durch den Alltag: **von der Streckenplanung bis zur bezahlten Rechnung**. Zu jedem Schritt steht, **wo** Sie ihn in {{app}} finden, **was** Sie tun und **was Sie danach sehen**. Jeder Schritt trägt einen Stand:

- **Verfügbar:** Sie können ihn heute so ausführen.
- **In Planung:** Der Schritt kommt mit einer späteren Ausbaustufe. Bis dahin steht dabei, wie Sie sich heute behelfen.

Die Anleitung wächst mit jeder neuen Funktion. Alle Funktionen im Überblick: [Funktionen und Vorteile](/hilfe/funktionen).

## So ist {{app}} aufgebaut {#konzept}

Bevor es an die Schritte geht, hilft ein Bild vom Ganzen. {{app}} kennt **fünf Dinge**, die aufeinander aufbauen:

```
REISE  (ein Vorgang für einen Kunden)
 │
 ├── Fahrt 1: Hin und zurück        = Festpreis oder nach Strecke, mit Bus 1 und Bus 2
 ├── Fahrt 2: Ausflug vor Ort       = mit Bus 1, zählt bei Fahrt 1 mit
 │
 ├── Belege: Angebot → Auftragsbestätigung → (Anzahlung) → Rechnung
 └── Fahrtaufträge: je Fahrt und Bus einer

TOUR-ARCHIV  (Vorlagen, in beliebig vielen Reisen verwendbar)
 └── „München – Wien“, „Wien Rundfahrt“, „Wien – München“ …
```

**Tour, Strecke und Reise unterscheiden sich so:**

- Eine **Tour** ist eine **Vorlage**: ein geplanter Weg von A nach B (mit Halten, Kilometern, Fahrzeit und Karte). Sie gehört niemandem und hat keinen Kunden, keinen Termin und keinen Preis. Sie liegt im **Tour-Archiv**, damit Sie sie immer wieder verwenden können.
- Eine **Strecke** ist die **Verwendung einer Tour in einer Reise**: Sie sagt, dass diese Tour als *Hinfahrt*, *Fahrt vor Ort* oder *Rückfahrt* gefahren wird, mit **welchen Fahrzeugen** (Typ und Anzahl) und zu **welchem Preis** (die Positionen im Angebot). Dieselbe Tour kann in vielen Reisen als Strecke vorkommen.
- Eine **Reise** ist der **Vorgang für einen Kunden**: Sie fasst alle Strecken und alle Belege (Angebot, Auftrag, Rechnung) zu einer Fahrt zusammen. Sie hat einen Kunden und einen Zeitraum.

Anders gesagt: Die Tour beantwortet **„Wie fahren wir?“**, die Strecke **„Wie, womit und für wie viel fahren wir es in dieser Reise?“** und die Reise **„Für wen, wann und mit welchen Belegen?“**.

**Ein Beispiel:** Eine Schule bucht eine Klassenfahrt nach Wien.

| | |
|---|---|
| **Reise** | für die Realschule, 10. bis 12. Mai. Sie heißt zunächst wie die erste Tour („München – Wien“); Sie nennen sie um in „Klassenfahrt Realschule Mai“. |
| **Strecke 1: Hinfahrt** | Tour „München – Wien“ aus dem Archiv, **1 Doppeldecker und 2 Kleinbusse** |
| **Strecke 2: Fahrt vor Ort** | eigene Angaben „Stadtfahrt Wien“, 40 km, **1 Kleinbus** |
| **Strecke 3: Rückfahrt** | Tour „Wien – München“, 1 Doppeldecker und 2 Kleinbusse |
| **Belege** | Angebot, daraus die Auftragsbestätigung, später die Rechnung. Alle hängen an dieser einen Reise. |

Die Touren „München – Wien“ und „Wien – München“ liegen im Archiv und stehen auch der nächsten Klassenfahrt zur Verfügung. Ändern Sie später eine Tour im Archiv, ändert das **keinen** schon festgeschriebenen Beleg.

| Begriff | Was es ist | Wo Sie es sehen |
|---|---|---|
| **Tour** | Vorlage: ein geplanter Weg mit Halten, Kilometern, Zeitplan und Karte. | Streckenplanung, **Tour-Archiv** |
| **Strecke** | Eine Tour **in einer Reise**, als Hinfahrt, Fahrt vor Ort oder Rückfahrt, mit Fahrzeugen und Preis. | Gruppen im Beleg, Detailseite der Reise |
| **Reise** | Der Vorgang für einen Kunden mit allen Strecken und Belegen. Sie legen sie mit **Neue Reise planen** an (Name, Kunde) und **planen dort Strecke für Strecke**. Sie entsteht auch von selbst mit „Angebot erstellen“ in der Streckenplanung. | Menü **Reisen**, Linienplan oben im Beleg |
| **Fahrzeuge** | Was auf einer Strecke fährt: **Typ und Anzahl**. Das konkrete Fahrzeug und die Fahrer wählt später der Disponent. | Streckenplanung, Beleg |
| **Beleg** | Angebot, Auftragsbestätigung, Anzahlungsrechnung, Rechnung (und Storno). Jeder Beleg hängt an der Reise (außer Rechnungen ohne Fahrt und Monatsrechnungen); ein festgeschriebener ist **unveränderlich** und trägt die **Fahrtbeschreibung**, wie sie beim Festschreiben galt. | **Belege**, Linienplan oben im Beleg |

**Der rote Faden:** Sie legen eine **Reise** an und fügen ihr Strecke für Strecke hinzu: Hinfahrt, Fahrten vor Ort, Rückfahrt. Jede Strecke bearbeiten Sie in der Streckenplanung: berechnen, aus einer Vorlage übernehmen oder ohne Route eintragen. Aus den Strecken erstellen Sie das **Angebot**; ändern Sie später eine Strecke, gleicht **Angebot aktualisieren** ihre Positionen ab. Das Angebot wird zur Auftragsbestätigung und zur Rechnung, alles bleibt in **einer** Reise. Für eine **einzelne Fahrt** nehmen Sie [Neue Fahrt](#neue-fahrt): eine Seite ausfüllen, die Reise entsteht im Hintergrund. Brauchen Sie dafür einen Preisvorschlag, berechnen Sie die Tour und wählen **Angebot erstellen**. Die Seite **Reisen** zeigt zu jedem Zeitpunkt, wo die Reise steht und was als Nächstes zu tun ist.

**Gut zu wissen:**
- Eine Änderung an einer Tour im Archiv ändert **keinen** festgeschriebenen Beleg. Beim Festschreiben wird der Stand im Beleg festgehalten.
- Auch eine mit **Neue Fahrt** angelegte Fahrt (Pauschalpreis) bekommt eine Reise mit einer Strecke. Sie müssen die Reise nie selbst anlegen. So stehen auch diese Fahrten auf der Plantafel.
- Mit der Auftragsbestätigung entsteht **je Fahrt und Bus ein Fahrtauftrag**, siehe [Schritt 5](#fahrt).
- **Nach der Fahrt** tragen Sie die [Rückerfassung](#rueckerfassung) ein (Schritt 6). Leistungen und Kosten für den Kunden stehen danach von selbst in der Rechnung, siehe [Rückerfassung und Rechnung](/hilfe/belege#aus-der-fahrt).

## Vorbereitung: einmal einrichten {#einrichten}

Bevor Sie das erste Angebot schreiben, richtet der **Administrator** diese Dinge einmal ein. Danach brauchen Sie sie im Alltag nicht mehr anzufassen.

1. **Firmendaten** (Einstellungen › Firmendaten): Name, Anschrift, **Steuernummer oder USt-IdNr.**, Bankverbindung und Logo. Ohne Steuernummer lässt sich keine Rechnung festschreiben. Siehe [Einstellungen](/hilfe/einstellungen#firmendaten).
2. **Preise** (Einstellungen › Preise): Preis je km, Leerfahrt in Prozent, Stundensatz, Tagespauschale, Übernachtung und Mindestpreis. Daraus schlägt {{app}} beim Angebot die Positionen vor. Ein Preis von 0 schaltet den Bestandteil aus. Siehe [Preise](/hilfe/einstellungen#preise).
3. **Steuersatz je Fahrtart** (Einstellungen › Preise, Abschnitt „Steuersatz je Fahrtart“):
   - **Regelsatz** (Standard 19 %) für Charter, Ausflug, Gruppenfahrt, Mietbus und Sonstiges,
   - **Linienverkehr** (Standard 7 %) nur für genehmigten Linienverkehr,
   - **Schulfahrten** (Standard 7 %) nur für Schüler- und Schulträgerfahrten.

   Die beiden ermäßigten Sätze gelten nur innerhalb einer Gemeinde oder bis 50 km. Die Sätze sind die **Vorbelegung**: Wählt später jemand im Beleg die Fahrtart, stellt sich der passende Satz ein. Siehe [Steuersatz je Fahrtart](/hilfe/einstellungen#preise-steuersatz) und [Fahrtart und Steuersatz](/hilfe/belege#fahrtart).
4. **Zuschläge** für Samstag, Sonntag und Feiertag (ebenfalls unter Preise) und bei Bedarf **Preise je Fahrzeugtyp**.
5. **Betriebshof** (Einstellungen › Betriebshöfe), damit die Streckenplanung Leerfahrten rechnet.
6. **Fahrzeuge** mit Maßen und Gewicht, **Fahrer** und **Kunden** anlegen. Bei Kunden, die E-Rechnungen erhalten, setzen Sie **E-Rechnung statt PDF** und tragen bei öffentlichen Auftraggebern die **Leitweg-ID** ein ([Kunde](/hilfe/kunden#e-rechnung)). Für die E-Rechnung braucht die Firma außerdem **Telefon, E-Mail und IBAN** in den Firmendaten.
7. **Nummernkreise** prüfen (Einstellungen › Nummernkreise): So sehen die Nummern der Rechnungen aus.

**Wie Sie sehen, ob es passt:** Die Einrichtungs-Checkliste auf der Startseite zeigt, was noch fehlt. Sie verschwindet, wenn alles erledigt ist.

## Der Weg im Überblick {#ueberblick}

| Schritt | Was | Wo | Stand |
|---|---|---|---|
| 0 | Einmal einrichten | **Einstellungen**, Fuhrpark, Fahrer, Kunden | Verfügbar |
| 1 | Tour planen und im Tour-Archiv speichern | Menü **Streckenplanung** (Archiv: **Tour-Archiv**, Überblick: **Reisen**) | Verfügbar |
| 2 | Angebot erstellen, **zwei Wege** | **A:** Streckenplanung › **Angebot erstellen**. **B:** [Neue Fahrt](#neue-fahrt) (ohne Strecke, auch gleich als Auftrag) | Verfügbar |
| 3 | Auftrag bestätigen | Im festgeschriebenen Angebot: **Auftragsbestätigung erstellen** | Verfügbar |
| 4 | Anzahlung verlangen (optional) | **Anzahlungsrechnung erstellen** | Verfügbar |
| 5 | Fahrt durchführen | **Fahrtaufträge**: Ziel und Uhrzeiten eintragen, Bus und Fahrer einteilen, ausgeben, Fahrer-PDF drucken | Verfügbar |
| 6 | Fahrt rückerfassen | **Rückerfassung** im Fahrtauftrag: Zeiten, Kilometerstände, Zusatzleistungen, Kosten | Verfügbar |
| 7 | Rechnung schreiben | **Rechnung erstellen** aus dem Auftrag | Verfügbar |
| 8 | Zahlung erfassen | Abschnitt **Zahlungen** in der Rechnung | Verfügbar |
| 9 | Ändern und korrigieren | **Angebot bearbeiten**, Auftrag **Stornieren und neu**, Rechnung **Stornieren** | Verfügbar |

## Neue Fahrt: der schnellste Weg {#neue-fahrt}

**Wo:** die Taste **Neue Fahrt** oben rechts auf den Seiten **Fahrtaufträge**, **Reisen**, **Belege** und **Plantafel**, außerdem beim Kunden (er ist dann schon gewählt).

1. Tragen Sie **Kunde**, **Abholort**, **Ziel**, **Abreise** und **Rückkehr** ein, dazu **Fahrzeugtyp** und **Anzahl Busse**. Bei einer Tagesfahrt folgt die Rückkehr von selbst der Abreise. **Umfang** sagt, ob der Bus die Gäste auch zurückbringt. Geht die Fahrt ins **Ausland**, setzen Sie das Häkchen: Die [Rückerfassung](#rueckerfassung) mit den Kilometerständen an der Grenze ist dann Pflicht, sonst lässt sich die Rechnung nicht festschreiben.
2. Wählen Sie darunter, **wie abgerechnet wird**. Ohne diese Wahl lässt sich die Fahrt nicht anlegen. Das gilt von Anfang an und lässt sich später nicht umstellen:
   - **Festpreis:** Der Preis ist vereinbart, egal wie viele Kilometer es werden.
   - **Nach Strecke:** Sie planen den Weg, daraus entsteht der vorläufige Preis. Berechnet werden die **gefahrenen** Kilometer. Weiter geht es mit [Fahrt nach Strecke](#nach-strecke).
3. Nur beim Festpreis: Beantworten Sie die Frage **Hat der Kunde schon zugesagt?**
   - **Nein:** Mit **Angebot erstellen** öffnet sich das Angebot als Entwurf. Der Preis darf noch fehlen, Sie tragen ihn dann dort ein.
   - **Ja:** Mit **Auftrag anlegen** wird die Auftragsbestätigung gleich festgeschrieben, und der Fahrtauftrag öffnet sich. Der Preis ist dafür Pflicht.
4. Der **Festpreis** gilt netto für alle Busse zusammen. Die **Fahrtart** bestimmt den Steuersatz.

**Was Sie danach sehen:** Nach einer Zusage gibt es **je Bus einen Fahrtauftrag**. Dort tragen Sie Uhrzeiten, Bus und Fahrer ein. Den Link zur Auftragsbestätigung für den Kunden finden Sie oben auf der Seite.

**Was dann feststeht:** Eine Fahrt mit Festpreis bleibt eine Fahrt mit Festpreis. Es gibt dazu keine geplante und keine weitere Strecke. Bis zur Zusage ändern Sie alles im Entwurf des Angebots. Danach sind im Fahrtauftrag Abholort, Ziel und Reisetage vereinbart; Uhrzeiten, Bus und Fahrer tragen Sie frei ein. Der Bus darf am Abend vor der Abreise losfahren und am Tag nach der Rückkehr zurück sein.

**Wann ein anderer Weg besser passt:** Fahrten, die sich wiederholen, legen Sie als [Regelmäßige Fahrten](#regelmaessige-fahrten) an.

### Fahrt nach Strecke {#nach-strecke}

Wählen Sie unter **Neue Fahrt** die Abrechnung **Nach Strecke**, öffnet sich nach **Weiter zur Strecke** die Fahrt. Jeder Bus hat dort eine eigene Zeile und seine **eigene Strecke**.

1. **Strecke planen:** Sie planen die Strecke für **Bus 1**. Abholort, Ziel und Tage sind schon eingetragen. **Strecke berechnen**, prüfen, **Speichern**.
2. **Mehrere Busse:** **Strecke kopieren** übernimmt die Strecke auf die anderen Busse, ohne neue Berechnung. Fährt ein Bus anders, ändern Sie danach seine Strecke mit dem **Stift** in seiner Zeile. Die anderen Busse bleiben, wie sie sind. Fährt ein Bus mehr mit, tragen Sie ihn im selben Fenster unter **Zusätzliche Busse** ein.
3. **Angebot erstellen**, oder **Ohne Angebot bestätigen**, wenn der Kunde schon zugesagt hat. Der Preis steht je Bus im Beleg und ist **vorläufig**. Ein Satz im Beleg sagt das dem Kunden.
4. Mit dem Festschreiben des Auftrags bekommt jeder Bus **einen Fahrtauftrag** mit seiner Strecke.
5. Nach der Fahrt ist die [Rückerfassung](#rueckerfassung) **für jeden Bus Pflicht**. Ohne sie lässt sich die Rechnung nicht festschreiben.
6. Die Rechnung rechnet je Bus mit den gefahrenen Kilometern, siehe [Festpreis oder nach Kilometern](/hilfe/belege#preisart).

Eine weitere Strecke gibt es bei einer einzelnen Fahrt nicht. Was unterwegs dazukommt, tragen Sie in der Rückerfassung als Zusatzleistung ein.

## Schritt 1: Tour planen {#tour-planen}

**Wo:** Menü **Streckenplanung** (Administrator und Disponent).

1. Tragen Sie **Von** und **Nach** ein, bei Bedarf **Über**-Orte. Wählen Sie **Fahrzeugtyp** und **Anzahl** der Busse und die **Abfahrt**.
2. Klicken Sie **Strecke berechnen**.
3. Sie sehen Strecke, Leerfahrt, Lenkzeit, Gesamtdauer, Fahrtage und den Zeitplan mit Pausen und Ruhezeiten. Warnungen weisen auf Probleme hin.
4. **Als Vorlage speichern** (freiwillig): Die Taste oben rechts legt die Tour im Tour-Archiv ab. Ein Fenster fragt nach dem Namen, „Von – Nach“ ist vorgeschlagen. Eine Tour, die Sie schon einmal geplant haben, laden Sie oben rechts mit **Vorlage laden**, ohne neu zu berechnen, oder öffnen sie im Menü unter **Tour-Archiv**. Alle Reisen mit Stand und Betrag stehen unter **Reisen**.
5. **Nächster Schritt:** **Angebot erstellen** (siehe Schritt 2).

**Tipp:** Orte suchen Sie wie in OpenStreetMap („Ulm Hbf“, nicht „Ulm Hauptbahnhof“). Mehr unter [Streckenplanung](/hilfe/strecken).

## Schritt 2: Angebot erstellen {#angebot}

Ein Angebot entsteht auf **drei Wegen**. Alle führen in dasselbe Beleg-Formular, das Ergebnis ist ein gleichwertiger Beleg. **Weg R** ist der Weg für Reisen mit mehreren Strecken: Er steht unten bei [Weg R: aus der Reise](#angebot-reise). Die Tabelle vergleicht die beiden anderen:

| | **Weg A: mit Strecke** | **Weg B: ohne Strecke** |
|---|---|---|
| **Wann** | Fahrt mit bekannter Strecke, Sie wollen einen Preisvorschlag | Pauschalpreis, Zusatzleistung oder eine Fahrt, die Sie nicht berechnen müssen |
| **Wo** | **Neue Fahrt** mit **Nach Strecke**, oder **Streckenplanung**, dann **Angebot erstellen** | **Neue Fahrt** mit **Festpreis** |
| **Abrechnung** | nach gefahrenen Kilometern, der Preis im Angebot ist vorläufig | zum vereinbarten Preis |
| **Wer** | Administrator und Disponent | Administrator, Disponent und Buchhaltung |
| **Positionen** | automatisch aus Ihren Preisen (Fahrstrecke, Tagespauschale, Übernachtung, Zuschläge, Mindestpreis) | eine Position mit Ihrem Preis, weitere ergänzen Sie im Angebot |
| **Fahrtart und Steuersatz** | einmal gewählt, gilt für alle Positionen | einmal gewählt, je Position änderbar |
| **Betreff und Abreise** | werden aus Strecke und Abfahrt gefüllt (ohne Abfahrt tragen Sie die Abreise im Angebot ein) | aus Ziel und Abreise |
| **Kunde** | im Beleg wählen | auf der Seite **Neue Fahrt** wählen |

### Weg A: mit Strecke {#angebot-strecke}

**Wo:** Menü **Streckenplanung**, nach der Berechnung, dann im Beleg. Steht der Kunde schon fest, geht es auch mit **Neue Fahrt** und **Nach Strecke**, siehe [Fahrt nach Strecke](#nach-strecke). Beides ergibt dasselbe: eine einzelne Fahrt, abgerechnet nach gefahrenen Kilometern.

1. Wählen Sie den **Fahrzeugtyp** (Pflicht) und setzen Sie bei einer Fahrt ins **Ausland** das Häkchen. Wählen Sie dann die **Fahrtart**. **Gelegenheitsverkehr** (Charter, Ausflug, Gruppenfahrt) ist vorbelegt, das ist der Normalfall. **Linienverkehr** und **Schülerfahrt** gelten nur für genehmigte Linien und Schulträger.
2. Klicken Sie oben rechts auf **Angebot erstellen**.
3. Im Fenster wählen Sie bei Bedarf einen **Zuschlag** und das Bundesland der **Feiertage** und bestätigen mit **Angebot erstellen**. {{app}} legt das Angebot als **Entwurf** an und öffnet es. Dabei entsteht automatisch eine **Reise** mit dieser Strecke (im Tour-Archiv wird dabei nichts gespeichert, das tun Sie mit **Als Vorlage speichern**). Oben im Beleg zeigt der Linienplan die Belege der Reise und den nächsten Schritt, siehe [Reise](/hilfe/belege#reise).
4. Wählen Sie im Beleg den **Kunden** (Suchfeld: Name, Nummer oder Ort).
5. Prüfen Sie die **Positionen**: Preis, Menge, **Fahrtart** und **Steuersatz** lassen sich je Position ändern. Steht oben **„Bitte prüfen“**, passt ein Satz nicht zur Fahrtart. Das ist ein Hinweis und sperrt nichts.
6. **Ein Bus fährt anders oder kommt dazu?** Öffnen Sie die Reise (Klick auf ihren Namen oben im Beleg). Dort ändern Sie die Strecke eines Busses mit dem **Stift** oder klicken auf **Auf weiteren Bus kopieren**. Danach **Angebot aktualisieren**.
7. **Speichern**, dann **Festschreiben** (nur Administrator und Buchhaltung). Das Angebot bekommt seine Nummer und ist gesperrt. Dabei hält {{app}} die **Fahrtbeschreibung** der Strecken (Halte, Kilometer, Zeiten, Fahrzeuge) unveränderlich im Beleg fest, siehe [Fahrtbeschreibung](/hilfe/belege#fahrtbeschreibung).
8. **Drucken** öffnet die Druckvorschau. Von dort drucken Sie oder speichern als PDF.

### Weg R: aus der Reise {#angebot-reise}

**Wo:** Menü **Reisen**, oben rechts **Neue Reise planen** (Administrator und Disponent). Dieser Weg ist für **mehrere Fahrten mit einer Rechnung**, siehe [Reise: Fahrten sammeln](#reise-sammeln).

### Reise: Fahrten sammeln {#reise-sammeln}

Eine Reise ist eine **Sammlung einzelner Fahrten**: zum Beispiel die Hin- und Rückfahrt und ein Ausflug am Reiseziel. Alle stehen in **einem** Angebot, **einem** Auftrag und **einer** Rechnung.

1. **Neue Reise planen:** Name („Klassenfahrt Realschule Mai“) und, wenn bekannt, der Kunde. **Weiter zur ersten Fahrt**.
2. **Fahrt eintragen:** Art der Fahrt, Abholort, Ziel, Tage, Busse und wie abgerechnet wird: **Festpreis** oder **Nach Strecke**. Jede Fahrt hat ihre eigene Abrechnung, beides darf in einer Reise vorkommen. Nach Strecke geht es gleich mit der [Streckenplanung](#nach-strecke) weiter.
3. **Weitere Fahrten:** auf der Reise oben rechts **Fahrt hinzufügen**.
4. **Angebot erstellen** auf der Reise, oder **Ohne Angebot bestätigen**, wenn der Kunde schon zugesagt hat.

| Art der Fahrt | Wann | Fahrtaufträge |
|---|---|---|
| **Hin und zurück** | Der Bus bringt die Gäste hin und wieder zurück, auch mit Tagen dazwischen. | einer je Bus |
| **Nur hin** und **Nur zurück** | Der Bus fährt zwischendurch nach Hause, oder ein anderer holt die Gäste ab. | je Richtung einer |
| **Ausflug vor Ort** | Eine Fahrt am Reiseziel. | immer ein eigener |

**Welcher Bus fährt?** „Bus 1“ ist in der ganzen Reise derselbe Bus. Fährt den Ausflug ein anderer, tragen Sie bei **Anzahl weiterer Busse** eine 1 ein. Davon hängt die Abrechnung ab:

- **Ausflug mit dem Bus der Hin- und Rückfahrt:** Er wird mit ihr abgerechnet. Beim Festpreis ist er enthalten, nach Strecke zählen seine Kilometer dort mit. Der Fahrtauftrag des Ausflugs ist nur eine **Anweisung für den Fahrer**. Zeiten, Kilometer und Kosten erfassen Sie im Fahrtauftrag der Hin- und Rückfahrt.
- **Ein anderer Bus fährt die Gäste:** Er steht nicht am Reiseziel, sondern kommt vom Betriebshof. {{app}} macht daraus deshalb eine Fahrt **Hin und zurück** wie jede andere, mit **Abfahrt Betriebshof** und **Rückkehr Betriebshof**, eigenem Preis und eigener Rückerfassung. Nach Strecke wird die Anfahrt mit geplant und abgerechnet. Dasselbe gilt für den Bus der Hin- und Rückfahrt, wenn der Tag außerhalb seiner Reisetage liegt.
- **Hin und zurück getrennt**, und der Bus bleibt dazwischen am Ziel: Der Ausflug hat einen eigenen Preis und eine eigene Rückerfassung.

**Ändern:** Bis der Kunde zusagt, ändern Sie jede Fahrt mit dem **Stift** und entfernen sie mit dem **Papierkorb**. Danach **Angebot aktualisieren**. Nach der Zusage geht es nur noch mit [Stornieren und neu](/hilfe/belege#aendern). Ob eine Fahrt Festpreis oder nach Strecke ist, lässt sich nicht wechseln: Entfernen Sie die Fahrt und legen Sie sie neu an.

**Rechnung:** Sie kommt, wenn alle Fahrtaufträge mit Pflicht zur Rückerfassung erfasst sind (nach Strecke und ins Ausland). Festpreise stehen wie vereinbart darin, nach Strecke zählen die gefahrenen Kilometer.

### Weg B: ohne Strecke {#angebot-hand}

**Wo:** die Taste **Neue Fahrt**, Abrechnung **Festpreis**, siehe [Neue Fahrt](#neue-fahrt).

1. Füllen Sie die Seite aus, lassen Sie die Frage auf **Nein, er bekommt zuerst ein Angebot** und klicken Sie **Angebot erstellen**.
2. Der Entwurf öffnet sich mit einer Position „Fahrt nach …“. Ändern Sie bei Bedarf **Betreff** und **Bezeichnung**.
3. Mit **Position hinzufügen** kommen weitere Positionen dazu: **Bezeichnung**, **Menge**, **Einheit**, **Einzelpreis (netto)**.
4. Prüfen Sie je Position die **Fahrtart**. Der **Steuersatz** stellt sich passend ein ([Fahrtart und Steuersatz](/hilfe/belege#fahrtart)). Für Positionen, die keine Fahrt sind (Maut, Übernachtung), wählen Sie *Sonstiges* und den Satz von Hand.
5. Dann wie bei Weg A: prüfen, **Speichern**, **Festschreiben**, **Drucken**. Ohne Preis lässt sich das Angebot nicht festschreiben.

### Nach beiden Wegen {#angebot-danach}

**Was Sie danach sehen:** In der Belegliste steht das Angebot mit Nummer und dem Stand „Festgeschrieben“. Außerdem steht es unter **Reisen**: Dort sehen Sie die Reise mit ihren Strecken, allen Belegen, dem Stand und dem **nächsten Schritt**, siehe [Die Liste der Reisen](/hilfe/belege#reisen). Die gespeicherte Tour finden Sie unter **Tour-Archiv**. Mehr unter [Belege](/hilfe/belege) und [Fahrtart und Steuersatz](/hilfe/belege#fahrtart).

## Schritt 3: Auftrag bestätigen {#auftrag}

**Wo:** auf der Reise oder im **festgeschriebenen** Angebot, beim **Nächsten Schritt**.

1. Klicken Sie **Auftragsbestätigung erstellen**. Es entsteht ein **Entwurf** mit denselben Positionen, Kunde und Fahrtdatum werden übernommen. Der Beleg bleibt in derselben **Reise** und übernimmt die Strecken samt Fahrtbeschreibung des Angebots.
2. Prüfen Sie ihn, **speichern** und **festschreiben** Sie ihn. Das darf auch der Disponent. Dabei entstehen die Fahrtaufträge.

**Kommt später etwas dazu**, zum Beispiel ein Ausflug, klicken Sie auf **Stornieren und neu** und fügen die Strecke auf der Reise hinzu, solange der neue Auftrag noch ein Entwurf ist, siehe [Wenn sich etwas ändert](/hilfe/belege#aendern).

**Wichtig:** Bei einer Fahrt **nach Strecke** ist der Preis vorläufig, die Rechnung richtet sich nach den gefahrenen Kilometern. Ein **Festpreis** bleibt, wie er vereinbart ist.

## Schritt 4: Anzahlung verlangen (optional) {#anzahlung}

**Wo:** in der festgeschriebenen Auftragsbestätigung.

1. Oben rechts **Anzahlungsrechnung erstellen** (eine je Reise). Vorgeschlagen sind 30 % des Auftrags, je Steuersatz eine Position. Den Prozentsatz ändern Sie im Entwurf.
2. **Festschreiben** und an den Kunden schicken (Drucken).
3. Wenn die Anzahlung eingeht: Sind die Fahrtaufträge ausgegeben, führt der **Nächste Schritt** mit **Zahlung erfassen** dorthin. Sonst: In der Anzahlungsrechnung im Abschnitt **Zahlungen** **Zahlung erfassen** (siehe [Schritt 8](#zahlung)).

## Schritt 5: Fahrt durchführen {#fahrt}

**Wo:** Menü **Fahrtaufträge**. Administrator und Disponent teilen ein, die Buchhaltung darf lesen und drucken.

Sobald Sie eine **Auftragsbestätigung festschreiben**, legt {{app}} für **jeden Bus einen Fahrtauftrag** an. Darin stehen alle Strecken, die dieser Bus fährt: Hinfahrt, Ausflug und Rückfahrt sind also **ein** Auftrag. Ein Doppeldecker und zwei Kleinbusse ergeben drei. Sie müssen nichts anlegen. Alle Fahrtaufträge stehen auch auf der Seite der Reise.

### Was ist zu tun? {#fahrten-zu-tun}

Die Liste **Fahrtaufträge** beginnt mit der Ansicht **Laufende**. Dort steht **jede Fahrt, bis ihre Rechnung bezahlt ist**, auch die regelmäßigen Fahrten. Oben stehen die **kommenden Fahrten**, die nächste zuerst, darunter Fahrten ohne Datum und dann die vergangenen, die noch offen sind. Auch ein ausgegebener Auftrag bleibt also stehen. So sieht auch eine Vertretung sofort alles, ohne Fahrtaufträge einzeln zu öffnen. Die Spalte **Nächster Schritt** nennt den Grund, die Taste darunter führt an die richtige Stelle:

| Schritt | Wann er erscheint |
|---|---|
| **Umplanen** | Bus oder Fahrer ist doppelt verplant, der Fahrer ist abwesend oder der Bus gesperrt |
| **Datum, Ziel** oder **Uhrzeiten eintragen** | Genau das fehlt der Fahrt noch. Daneben steht, welche Uhrzeit offen ist, zum Beispiel „Abfahrt Betriebshof“. |
| **Disponieren** | Die Eckdaten stehen fest, die Dispo teilt Bus und Fahrer 1 ein (Fahrer 2 ist freiwillig) |
| **An Fahrer ausgeben** | Alles ist geplant, der Fahrer hat den Auftrag noch nicht. Ist die Fahrt vorbei, heißt der Schritt **Rückerfassen** |
| **Rückerfassen** | Die Reise ist vorbei, Zeiten und Kilometer fehlen noch |
| **Abrechnen** | Eine regelmäßige Fahrt ist vorbei und steht noch auf keiner Rechnung |
| *ohne Taste* | Der Auftrag ist beim Fahrer, die Fahrt steht bevor oder läuft. Nach der Fahrt erscheint dort **Rückerfassen** oder **Abrechnen** |
| **Bus 2 rückerfassen** oder **Bus 2 öffnen** | Dieser Bus ist fertig, ein anderer derselben Fahrt noch nicht. Die Taste führt dorthin |
| **Nächste Fahrt rückerfassen** | Derselbe Bus hat in der Reise noch eine Fahrt, zum Beispiel die Rückfahrt |
| **Rechnung erstellen** | Die Fahrt ist rückerfasst, die Rechnung fehlt noch. Bei mehreren Bussen heißt die Taste zum Beispiel **Rechnung für beide Busse erstellen** und kommt erst, wenn alle rückerfasst sind |
| **Rechnung öffnen** | Die Rechnung ist noch Entwurf. Die Taste öffnet sie nur; **Festschreiben** klicken Sie dort, nachdem Sie sie geprüft haben |
| **Rechnung öffnen** (noch nicht verschickt) | Die Rechnung ist festgeschrieben, das Häkchen **An den Kunden verschickt** fehlt noch |
| **Zahlung erfassen** | Die Rechnung ist verschickt, aber noch nicht vollständig bezahlt. Der Disponent sieht nur den Stand |

**Regelmäßige Fahrten in einer Zeile:** Warten mehrere regelmäßige Fahrten mit gleicher Bezeichnung auf dieselbe Rechnung, stehen sie als eine Zeile da: oben die Bezeichnung, darunter zum Beispiel „25 regelmäßige Fahrten“. So verdecken sie die einzelnen Fahrten nicht. Ein Klick öffnet die Rechnung mit allen Fahrten. Wenn Sie suchen oder einen Schritt auswählen, erscheint jede Fahrt einzeln.

Farbig hinterlegt ist, was in den nächsten 7 Tagen beginnt oder schon vorbei ist. Eine Fahrt verlässt „Laufende“ erst, wenn ihre Rechnung **vollständig bezahlt** oder die Fahrt abgesagt ist. Ob Sie die Rechnung schon verschickt haben, hält {{app}} nicht fest; bis zum Zahlungseingang bleibt sie sichtbar. **Zu tun** lässt die Fahrten weg, bei denen Sie nur auf den Fahrttag oder die Zahlung warten; oben steht, wie viele das sind. **Alle** zeigt den ganzen Bestand. Die Buchhaltung sieht unter „Zu tun“ nur, was nach der Fahrt kommt.

### Der Fahrtauftrag {#fahrtauftrag}

**Ein Bus, eine Reise, ein Fahrtauftrag.** Er durchläuft als Ganzes vier Stände:

| Stand | Was er bedeutet | Was Sie tun |
|---|---|---|
| **Zu planen** | „Noch einzutragen“: Ziel oder Uhrzeiten sind offen. „Noch zu disponieren“: Bus oder Fahrer sind offen. | eintragen, dann einteilen |
| **Geplant** | Alles ist vollständig. | **An Fahrer ausgeben** |
| **Ausgegeben** | Der Auftrag hat eine Nummer, der Fahrer hat ihn. | nach der Fahrt **Rückerfassen** |
| **Rückerfasst** | Zeiten und Kilometer sind eingetragen. | **Rechnung erstellen** |

Oben im Fahrtauftrag steht dieser Ablauf, darunter der **nächste Schritt** mit **einer Taste**. Sie springt zum Feld, das noch fehlt, speichert, gibt den Auftrag aus oder druckt ihn. Liste, Plantafel und Reise zeigen denselben Stand und denselben Schritt.

Felder mit **Stern** sind Pflicht. **Gelb** heißt: Ein Eintrag ist wahrscheinlich sinnvoll, zum Beispiel Bus und Fahrer. **Rot** heißt: Hier stimmt etwas nicht, der Grund steht darunter.

**Ausgeben ist nicht Festschreiben:** [Festschreiben](/hilfe/belege#entwurf-und-festschreiben) macht einen Beleg gesetzlich endgültig. **Ausgeben** ist die Übergabe an den Fahrer und lässt sich korrigieren.

1. **Ziel und Termine:** Haben Sie in der Streckenplanung eine **Abfahrt** eingetragen, sind auch die Uhrzeiten vorgeschlagen, mit Pausen und Aufenthalten. Die Abfahrt zur Rückfahrt kennt das Programm nur, wenn am Ziel ein **Aufenthalt** geplant ist. Planen Sie neu und ändern den Auftrag, ziehen die Vorschläge mit, Ihre eigenen Eingaben bleiben. Oben steht der **Betriebshof**, an dem der Bus losfährt und zu dem er zurückkommt. Vorbelegt ist der geplante, sonst Ihr Standard-Betriebshof. Alle Strecken stehen untereinander. Haben Sie die Strecke geplant, sind **Bereitstellungsort** (freiwillig: wohin der Bus zum Einsteigen kommt) und **Ziel** schon da und ziehen mit, wenn Sie neu planen. Was Sie von Hand eintragen, bleibt. Je nach Strecke gibt es diese Zeiten:

   | Strecke | Beginn | Ende |
   |---|---|---|
   | einzelne Fahrt | Abfahrt Betriebshof | Rückkehr Betriebshof |
   | Hinfahrt, der Bus bleibt | Abfahrt Betriebshof | Ankunft am Ziel |
   | Ausflug vor Ort | Abfahrt vor Ort | Rückkehr vor Ort |
   | Rückfahrt | Abfahrt am Ziel | Rückkehr Betriebshof |

   Pflicht sind **Ziel**, Beginn und Ende. **Bereitstellung** und **Abfahrt beim Kunden** sind freiwillig, ebenso die **Ankunft am Ziel** (meist geschätzt, sie steht deshalb mit „ca.“ auf dem Blatt für den Fahrer) und die Rückfahrt der Gäste: **Abfahrt zur Rückfahrt**, die geschätzte **Ankunft nach der Rückfahrt** und **Ausstieg nach der Rückfahrt** (leer: wieder am Bereitstellungsort). Sie tragen **Von** und **Bis** einmal ein, darunter nur noch Uhrzeiten. Eine Uhrzeit, die früher liegt als die Abfahrt, gilt für den **nächsten Tag**; der Tag steht dann darunter. Die Tage kommen aus der Reise. Haben Sie bei einer Strecke eine Abfahrtszeit geplant, stehen Uhrzeiten als **Vorschlag** schon da, soweit sie sich aus der Planung ergeben. Bitte prüfen Sie sie. Weichen Ihre Uhrzeiten von der geplanten Strecke ab, steht die berechnete Zeit unter dem Feld. **Rot** heißt: zu knapp, siehe [Abgleich](/hilfe/belege#abgleich).
2. **Einteilung durch die Dispo:** Bus und Fahrer dürfen offen bleiben, bis sie feststehen. Eingeteilt wird **hier im Auftrag** oder auf der [Plantafel](/hilfe/fahrten#plantafel): Oben rechts öffnet **Auf der Plantafel disponieren** die Tafel beim Tag dieser Fahrt. **Eigenes Fahrzeug**, **Fahrer 1** und **Personen** stehen in jedem Fahrtauftrag. Bleibt der Bus am Ziel, gelten Bus und Fahrer für **alle** seine Fahrten, siehe [Umdisponieren](#umdisponieren). Die Auswahl zeigt schon **vor dem Speichern**, wer frei, belegt, abwesend oder gesperrt ist. **Frei** heißt: in der ganzen Zeit frei, auch an den Tagen, an denen der Bus am Ziel steht. Stellt ein anderes Unternehmen den Bus, tragen Sie es unter **Weitere Angaben** bei **Fremdunternehmer** ein, dort steht auch **Fahrer 2**. Die Personenzahl ist ein freier Text: „20“ oder „ca. 20 Pers.“ gehen beide.
3. **Weitere Angaben und Hinweise:** Die **Bezeichnung** kommt aus der Reise, Sie können sie überschreiben. Der **Ansprechpartner beim Kunden** mit **Telefon** kommt aus dem Kundenstamm, Sie können ihn für diese Fahrt ändern. Unter „Für den Fahrer“ stehen Treffpunkt und Besonderheiten, sie kommen ins Fahrer-PDF. Die interne Notiz steht **nicht** im PDF.
4. **Zu- und Ausstiege** (freiwillig): Steigen unterwegs an weiteren Orten Gäste zu oder aus, tragen Sie mit **Zu- oder Ausstieg hinzufügen** Strecke, Art, Ort, Uhrzeit und Personenzahl ein. Sie stehen im Fahrer-PDF bei ihrer Strecke.
5. **Speichern.** Das geht erst, wenn alle Felder mit Stern ausgefüllt sind. Fehlt eines, wird es rot. Sind auch Bus und Fahrer eingetragen, steht der Auftrag auf **Geplant**.
6. **An Fahrer ausgeben:** Nehmen Sie diese Taste erst, wenn der Fahrer den Auftrag bekommen soll. Eine Rückfrage zeigt Termin, Zeiten, Bus und Fahrer zur Kontrolle. Mit **Jetzt ausgeben** bekommt der Auftrag seine **Nummer** (FA-Jahr-Nummer, fortlaufend). Es wird nichts verschickt: Drucken Sie ihn und geben Sie ihn dem Fahrer.
7. **Drucken** (immer oben rechts, sobald alles geplant ist): Die Druckvorschau zeigt die **Fahrer-Fassung ohne Preise**: ganz oben **Fahrzeug und Fahrer**, dann **Ziel**, Abfahrt und Rückkehr, direkt darunter je Strecke Zu- und Ausstiege und Halte, dann die Hinweise und zuletzt Auftraggeber und Personen. Am Ende steht ein **Erfassungsblatt** zum Ausfüllen unterwegs: je Strecke Zeiten und Kilometerstände, dazu **Grenzübertritte**, **Zusatzleistungen**, **unvorhergesehene Kosten** (Maut, Parken), Notizen und Unterschrift.

**Gelber Kasten „Bitte prüfen“:** {{app}} weist darauf hin, wenn etwas nicht zusammenpasst. Das sind **nur Hinweise**, Sie können trotzdem so einteilen. Geprüft wird:
- Das Fahrzeug ist **schon eingesetzt**, ebenso ein **Fahrer**, auch als Fahrer 2. Es zählt die Zeit vom ersten Beginn bis zum letzten Ende: Zwei Fahrten **nacheinander** am selben Tag sind in Ordnung. Liegen weniger als **30 Minuten** dazwischen, sagt der Hinweis, dass es knapp ist. Fehlen bei einer Fahrt die Uhrzeiten, zählt der ganze Tag.
- **Fristen** von Fahrzeug oder Fahrer (zum Beispiel HU, Fahrerkarte, Code 95), die abgelaufen sind oder **vor dem Ende der Fahrt ablaufen**.
- Ein Fahrer ist in dieser Zeit **abwesend** (Urlaub, krank, Schulung), oder der Bus ist [gesperrt](/hilfe/fuhrpark#sperren), zum Beispiel wegen der Werkstatt.
- Die **Führerscheinklasse** passt nicht zum Fahrzeug. Für Busse bis 17 Sitzplätze genügt D1, sonst braucht der Fahrer D oder DE.
- Bei einer Fahrt nach Strecke passt die **Zahl der Fahrer** nicht zum Auftrag: Es ist nur einer berechnet, aber zwei sind eingeteilt, oder umgekehrt. Der Preis ändert sich durch das Einteilen nicht. Soll der Kunde den zweiten Fahrer bezahlen, fügen Sie ihn in der Rechnung als eigene Position hinzu.
- Der Bus **bleibt am Ziel**, aber seine Fahrten sind mit **verschiedenen Bussen oder Fahrern** eingeteilt. Das gibt es nur bei älteren Einteilungen oder wenn eine der Fahrten schon rückerfasst ist. Wählen Sie bei einer der Fahrten Bus oder Fahrer neu, dann sind alle offenen Fahrten wieder gleich.
- Die **Uhrzeiten innerhalb einer Reise** widersprechen sich, obwohl der Bus am Ziel bleibt: Ein Ausflug beginnt, bevor der Bus am Ziel ankommt, er endet erst nach der Abfahrt zur Rückfahrt, oder zwei Ausflüge überschneiden sich. Der Hinweis steht bei beiden Fahrten, auf der Plantafel sind beide rot. Hier hilft kein anderer Bus: Berichtigen Sie die Uhrzeiten. Sind Hin- und Rückfahrt **ein** Auftrag, tragen Sie dort **Ankunft am Ziel** und **Abfahrt zur Rückfahrt** ein. Sonst zählen nur Abfahrt und Rückkehr am Betriebshof.
- Das Fahrzeug hat **weniger Sitzplätze** als Fahrgäste vorgesehen sind, oder es ist ein anderer **Typ** als gebucht.

Die **Lenk- und Ruhezeiten** der Fahrer über mehrere Fahrten prüft {{app}} hier noch nicht.

#### Umdisponieren: Der Bus bleibt am Ziel {#umdisponieren}

Bleibt der Bus am Reiseziel, gehören Hinfahrt, Ausflüge und Rückfahrt zusammen. **Bus und Fahrer sind bei allen diesen Fahrten immer gleich.** Ändern Sie eine davon, im Fahrtauftrag oder auf der Plantafel, ändern sich alle. Über der Auswahl steht dann „Bus und Fahrer gelten für alle 3 Fahrten“.

- **Die Tage dazwischen zählen mit:** Bus und Fahrer sind von der Hinfahrt bis zur Rückfahrt **durchgehend belegt**. Die Plantafel zeigt diese Zeit gestreift mit „unterwegs“. Planen Sie dort trotzdem eine andere Fahrt oder eine Werkstatt ein, steht eine Überschneidung da.
- **Frei** ist ein Bus oder Fahrer nur, wenn er in der **ganzen** Zeit frei ist.
- **Hat der Fahrer einen der Aufträge schon**, nennt ein Fenster vor dem Speichern, welche Sie neu drucken müssen.
- **Uhrzeiten, Personen und Hinweise** gehören nur zur einzelnen Fahrt. **Rückerfasste** Fahrten bleiben unverändert.
- **Kommt der Bus zwischendurch heim**, teilen Sie jede Fahrt für sich ein.

Soll den Ausflug oder die Rückfahrt ein **anderer Bus** fahren, legen Sie das schon in der Reise fest: bei **Anzahl weiterer Busse**, siehe [Welcher Bus fährt?](#reise-sammeln).

**Nach dem Ausgeben** können Sie weiter alles ändern. Betrifft es Fahrzeug, Fahrer, Orte oder Termine, erinnert ein Fenster beim **Speichern** daran, dass der Fahrer den Auftrag schon hat: neu drucken und den Fahrer informieren.

**Zu früh ausgegeben?** Mit **Ausgabe zurücknehmen** (Administrator und Disponent, bis zum letzten Fahrttag) ist der Auftrag wieder frei änderbar und steht erneut auf **Geplant**. Er **behält seine Nummer** und bekommt sie beim nächsten Ausgeben wieder, so entsteht keine Lücke. Hat der Fahrer den Auftrag schon, informieren Sie ihn: Ein jetzt gedrucktes PDF trägt „AUSGABE ZURÜCKGENOMMEN“. Ein Fahrtauftrag mit Nummer wird nie gelöscht. Das **PDF** wird bei jedem Druck neu aus dem aktuellen Stand erzeugt.

**Der Auftrag des Kunden ändert sich:** Mit dem Festschreiben des [geänderten Auftrags](/hilfe/belege#aendern) ziehen die Fahrtaufträge nach. Bus, Fahrer und Zeiten der übrigen Strecken bleiben. Ist der Fahrtauftrag schon ausgegeben, behält er seine Nummer, und der nächste Schritt sagt, dass Sie ihn neu drucken und den Fahrer informieren müssen. Fehlen für eine neue Strecke die Uhrzeiten, steht er wieder auf **Zu planen**.

**Abgesagte Reise:** Wird die Reise [abgesagt](/hilfe/belege#reise-absagen), tragen ihre noch nicht rückerfassten Fahrtaufträge den Stand **Abgesagt**. Sie lassen sich nicht mehr ändern oder ausgeben und belegen Fahrzeug und Fahrer nicht mehr. In der Liste finden Sie sie über den Filter „Abgesagt“.

### Die Plantafel {#plantafel}

**Wo:** Menü **Plantafel**. Administrator und Disponent teilen ein, die Buchhaltung sieht die Busse.

Die Plantafel zeigt **einen Kalendermonat**: je Bus eine Zeile, je Tag eine Spalte, jede Fahrt als Balken. Mit **Fahrer** oben schalten Sie auf die Fahrer um, dort stehen auch **Urlaub, Krankheit und Schulung**. Ist ein Bus [gesperrt](/hilfe/fuhrpark#sperren), steht in seiner Zeile ein **schraffierter Balken** mit dem Grund, zum Beispiel **Werkstatt**. Mit **Zurück**, **Heute** und **Weiter** blättern Sie, oder Sie wählen ein Datum. Der Monat ist breiter als der Bildschirm: Schieben Sie die Tafel mit dem Balken am unteren Rand zur Seite, die Namen bleiben links stehen. Beim Öffnen steht die Tafel beim heutigen Tag. Klicken Sie links eine Fahrt an, rollt die Tafel zu ihrem Datum.

**Ein Tag mit Uhrzeiten:** Mit **Tag** oben oder einem Klick auf einen Tag im Kopf der Tafel sehen Sie einen einzelnen Tag von 0 bis 24 Uhr. Jeder Balken ist so lang wie der Einsatz an diesem Tag. So erkennen Sie freie Lücken sofort. Bei den Bussen stehen **Fahrer 1 und Fahrer 2** im Balken, bei den Fahrern der Bus und der Kollege (**mit …**). Eine Fahrt mit zwei Fahrern steht bei beiden. Ein **Pfeil** am Rand heißt: Die Fahrt begann an einem früheren Tag oder geht am nächsten weiter. Ein **blasser Balken** über den ganzen Tag heißt: Abfahrt oder Rückkehr ist noch nicht eingetragen. Der senkrechte Strich zeigt die aktuelle Uhrzeit. Eingeteilt wird genauso wie in der Ansicht **Monat**.

**Links unter „Noch zu planen“ steht, was noch fehlt**, die früheste Fahrt zuerst: Bus, Fahrer oder Uhrzeiten. Fahrten **ohne Datum** stehen darunter für sich: Sie haben noch keinen Tag auf der Tafel und lassen sich nicht ziehen. Klicken Sie die Fahrt an und tragen Sie rechts die Uhrzeiten ein. Dann steht sie oben. Ganz unten sehen Sie, ob vor oder nach der gezeigten Zeit noch Fahrten offen sind; ein Klick springt dorthin.

**So teilen Sie ein:**
1. **Ziehen:** Ziehen Sie die Fahrt mit der Maus auf die Zeile des Busses oder Fahrers. Während Sie ziehen, steht an jeder Zeile **frei**, **knapp**, **belegt**, **abwesend** oder **gesperrt**. **Es zählt nur die Zeile, nicht der Tag:** Eine gestrichelte Vorschau zeigt, wo die Fahrt landet, nämlich immer an ihrem eigenen Datum.
2. **Oder anklicken:** Rechts öffnet sich die Einteilung. Wählen Sie **Bus**, **Fahrer 1** und **Fahrer 2** und speichern Sie. Freie stehen in der Auswahl zuerst.

3. **Uhrzeiten:** Fehlen sie noch, öffnen Sie den Fahrtauftrag und tragen sie dort ein. Erst dann ist die Fahrt **Geplant**.

**Eine Hin- und Rückfahrt mit Tagen dazwischen** ist **ein Balken** vom ersten bis zum letzten Tag. An den **gestreiften** Tagen steht der Bus am Ziel. Ein **Ausflug vor Ort** ist ein eigener Fahrtauftrag und ein eigener Balken. Sind **Hinfahrt und Rückfahrt getrennt** und bleibt der Bus am Ziel, steht dazwischen ein gestreifter Balken **unterwegs**: Bus und Fahrer sind dort belegt. Setzen Sie eine dieser Fahrten um, wandern die anderen mit, siehe [Umdisponieren](#umdisponieren).

**Zweiter Fahrer:** Fahrer 2 ist freiwillig, ohne ihn gilt die Fahrt als eingeteilt. Schalten Sie oben auf **Fahrer 2**. Links stehen dann alle Fahrten, die nur einen Fahrer haben. Ziehen Sie eine davon auf einen Fahrer, dann wird er **Fahrer 2**. Oder zeigen Sie in der Tafel mit der Maus auf eine Fahrt, klicken Sie auf **+ Fahrer 2** und wählen Sie ihn rechts aus.

**Umplanen:** Ziehen Sie den Balken auf eine andere Zeile. Ist der Fahrtauftrag schon **ausgegeben**, erinnert ein Fenster daran, den Fahrer zu informieren und neu zu drucken. Nehmen Sie Bus oder Fahrer ganz heraus, steht die Fahrt wieder links unter **Noch zu planen**, auch wenn sie schon ausgegeben war. Rückerfasste Fahrten lassen sich nicht verschieben.

**Gut zu wissen:**
- **Ein eingetragenes Datum** lässt sich hier nicht verschieben, denn es gehört zum Auftrag des Kunden. Sie ändern es im Fahrtauftrag.
- **Überschneidung:** Im Balken stehen **Beginn und Ende**, so sehen Sie, ob Fahrten nacheinander liegen. Ist ein Bus oder Fahrer zur selben Zeit doppelt verplant, abwesend oder gesperrt, wird der Balken **rot**, und am Anfang der Zeile steht zum Beispiel **Überschneidung 21.12.** Ein Klick auf diesen Text führt zum Tag und öffnet rechts die Fahrt mit dem Grund. Steht dahinter zum Beispiel **+1**, führt der nächste Klick zum nächsten Tag. Rot ist immer nur, was in dieser Ansicht liegt: bei **Busse** der Bus, bei **Fahrer** der Fahrer. Das rote Zeichen am Balken sehen Sie in beiden Ansichten; ist der Balken selbst nicht rot, liegt es an der anderen Ansicht. Am Umschalter **Busse** und **Fahrer** steht ein rotes Zeichen mit der Zahl der Busse oder Fahrer, bei denen es klemmt. Wechseln Sie in diese Ansicht und ziehen Sie dort eine der Fahrten auf eine andere Zeile. Steht dort nichts, passen die Fahrten nacheinander.
- **Mehrere Fahrten am selben Tag:** Ist der Bus von der ersten Fahrt zurück, bevor die nächste beginnt, ist er frei. **Knapp** heißt: weniger als 30 Minuten dazwischen. Fehlt die Uhrzeit der Rückkehr, bekommen Sie nur einen Hinweis und prüfen selbst, ob die Zeit reicht.
- **Warndreieck:** Etwas anderes ist zu prüfen, zum Beispiel eine abgelaufene Frist oder wenig Zeit zwischen zwei Fahrten. Klicken Sie auf die Fahrt, rechts steht der Grund. Sie können trotzdem so einteilen.
- **Zwei Personen teilen gleichzeitig ein:** Wer später speichert, bekommt eine Meldung und sieht den neuen Stand. Es wird nichts überschrieben.
- **Lenk- und Ruhezeiten** über mehrere Fahrten prüft die Plantafel noch nicht.

### Anderer Bus für einen Teil der Reise {#abtrennen}

Das legen Sie **vor der Zusage** auf der Reise fest, siehe [Reise: Fahrten sammeln](#reise-sammeln):

- **Ein anderer Bus holt die Gruppe ab, oder der Bus fährt zwischendurch nach Hause:** Tragen Sie **Nur hin** und **Nur zurück** als zwei Fahrten ein.
- **Ein anderer Bus fährt den Ausflug:** Nehmen Sie beim Ausflug den Haken bei „Bus 1“ heraus und tragen Sie bei **Anzahl weiterer Busse** eine 1 ein. Seine Fahrt beginnt und endet dann am Betriebshof.

Bus und Fahrer teilen Sie danach in jedem Fahrtauftrag für sich ein.

### Regelmäßige Fahrten (Werksverkehr) {#regelmaessige-fahrten}

Für Fahrten, die sich wiederholen, brauchen Sie weder Reise noch Angebot.

**Wo:** in der Liste der Fahrtaufträge die Taste **Regelmäßige Fahrten** (Administrator und Disponent).

1. **Kunde**, **Bezeichnung**, **Bereitstellungsort** (freiwillig), **Ziel**, **Preis je Fahrt netto** und **Fahrtart** eintragen. Schreiben Sie die Strecke in die Bezeichnung, zum Beispiel „Werksfahrt Bahnhof – Werk 2, Frühschicht“: So steht sie auf der Rechnung und in der Fahrtenliste.
2. **Von**, **Bis** und die **Wochentage** wählen, dazu die Uhrzeiten: **Abfahrt Betriebshof** und **Rückkehr Betriebshof** (Pflicht), **Bereitstellung** und **Abfahrt beim Kunden** (freiwillig, die Abfahrt steht in der Fahrtenliste zur Rechnung), dazu die geschätzte **Ankunft am Ziel**. Fahren die Gäste auch zurück, tragen Sie **Abfahrt zur Rückfahrt**, **Ankunft nach der Rückfahrt** und **Ausstieg** ein, ebenfalls freiwillig. Eine Uhrzeit, die früher liegt als die Abfahrt am Betriebshof, gilt für den nächsten Tag (Nachtschicht). Darunter erscheinen die Termine; Feiertage und Ferien haken Sie ab.
3. Wenn Sie möchten, **Fahrzeug** und **Fahrer 1** für alle Termine vorbelegen.
4. **Fahrten anlegen:** Je Termin entsteht ein eigener Fahrtauftrag, den Sie wie jeden anderen ändern, ausgeben und drucken. Ein Termin, den es schon gibt, wird nicht doppelt angelegt.

**Eine Fahrt fällt aus:** Öffnen Sie den Fahrtauftrag und wählen Sie **Fahrt entfällt**. Sie wird dann nicht berechnet. Mit **Fahrt findet doch statt** nehmen Sie das zurück.

**Abrechnen:** am Monatsende mit der [Monatsrechnung](/hilfe/belege#monatsrechnung). Eine Rückerfassung ist dafür nicht nötig.

## Schritt 6: Fahrt rückerfassen {#rueckerfassung}

**Wo:** im Fahrtauftrag die Taste **Rückerfassung**, in der Liste der Fahrtaufträge das Symbol mit dem Haken, oder auf der Reise und in den Belegen der **Nächste Schritt**. In der Ansicht **Zu tun** zeigt der Schritt **Rückerfassen** alle Fahrten, bei denen das noch fehlt. Eintragen dürfen Administrator, Disponent und Buchhaltung. Bus und Fahrer müssen eingetragen sein. Sie können ab dem **ersten Fahrttag** eintragen und zwischendurch speichern; abgeschlossen wird einmal am Ende. Vorher nennen Fahrtauftrag, Reise und Belege unter **Nächster Schritt** den Tag, ab dem es geht.

Unter **Nächster Schritt** steht eine Taste: **Fehlende Pflichtfelder zeigen** markiert sie rot und springt zum ersten, danach **Speichern** und zuletzt **Rückerfassung abschließen**.

Der Fahrer bringt das ausgefüllte **Erfassungsblatt** zurück, Sie tippen es von oben nach unten ab:

1. **Zeiten und Kilometer**, für jede Strecke der Reise ein Abschnitt: Datum und Ort sind vorbelegt. Unter der Uhrzeit steht die **geplante** Zeit aus dem Fahrtauftrag (Abfahrt Betriebshof, Bereitstellung, Abfahrt beim Kunden, Ankunft am Ziel, Abfahrt und Ankunft der Rückreise, Rückkehr), Sie tragen die **tatsächliche** ein. Lief es wie geplant, klicken Sie auf die geplante Zeit, dann steht sie im Feld. Bei der Bereitstellung ist kein km-Stand nötig. Fahren die Gäste mit zurück, gibt es die Zeile **Ankunft Rückreise**: Mit ihrem km-Stand rechnet {{app}} den leeren Weg zum Betriebshof heraus. Die **erste Zeile** ist der Anfang, die **letzte** das Ende der Strecke. Kilometer zwischen zwei Strecken, während der Bus am Ziel steht, zählen nicht zur Beförderung. Mit **Zeile** fügen Sie eine Zwischenstation ein. **Strecke bis hier** sagt, ob der Bus leer oder mit Fahrgästen gefahren ist. Darunter stehen die gefahrenen und die geplanten Kilometer.
2. **Personen tatsächlich.**
3. **Grenzübertritte:** je Land eine Zeile mit km-Stand bei Ein- und Ausfahrt und woher die Angabe stammt.
4. **Zusatzleistungen** (Sonderfahrt, Wartezeit): Betrag brutto, bar bezahlt oder auf Rechnung, Steuersatz.
5. **Kosten unterwegs** (Maut, Parken, Fähre): Betrag und Beleg-Nummer. **An Kunden weiterberechnen** ist vorgewählt, nur bei Treibstoff und Reparatur nicht. Übernehmen Sie Kosten selbst, nehmen Sie das Häkchen weg. Nur angehakte Kosten kommen auf die Rechnung; vor dem Abschließen steht dort, wie viele es nicht sind. **Reisevorleistung** ist je nach Art vorbelegt.
6. **Notizen.**

**Speichern** geht beliebig oft. **Rückerfassung abschließen** speichert, zeigt eine Kurzfassung zur Kontrolle und schließt den Auftrag ab. Hatte der Auftrag noch keine Nummer, bekommt er sie jetzt. Ein km-Stand am Ende darf nicht kleiner sein als am Anfang.

Wurde die Rechnung schon **ohne Rückerfassung festgeschrieben** und ist die Rechnung **ganz bezahlt**, ist die Rückerfassung **freiwillig**: {{app}} verlangt sie dann nicht mehr. Nachtragen können Sie sie weiterhin, an der Rechnung ändert das nichts.

**Pflichtfelder** haben einen Stern:

- **km-Stand am Anfang und am Ende** jeder Strecke (bei Fremdunternehmern nicht),
- bei einer Fahrt **nach Strecke** mit einem **Fremdunternehmer**: die **Gefahrenen Kilometer**. Fragen Sie das Unternehmen danach, sie kommen in die Rechnung. Nennt es die km-Stände, tragen Sie diese ein, dann gelten sie,
- bei einem Grenzübertritt **Land** und **km-Stand bei Ein- und Ausfahrt**,
- bei einer **Fahrt ins Ausland** mindestens ein Grenzübertritt und der km-Stand dort, wo die Gäste **ein- und aussteigen**: Für den Auslandsanteil zählen nur die Kilometer mit Fahrgästen,
- bei einer Zusatzleistung die **Leistung** und der **Betrag**,
- bei Kosten unterwegs der **Betrag**.

Ist der letzte Fahrttag erreicht und fehlt davon etwas, wird das Feld **rot** und oben steht, was fehlt. Ihre Eingaben sind trotzdem gespeichert, nur abschließen lässt sich die Rückerfassung noch nicht. Während der Fahrt können Sie ohne Fehlermeldung zwischendurch speichern.

**Gelber Kasten „Bitte prüfen“:** nur Hinweise, zum Beispiel wenn die gefahrenen Kilometer stark von der Planung abweichen oder am Anfang oder Ende die Uhrzeit fehlt. Abschließen geht trotzdem.

**Fehler nach dem Abschließen?** Mit **Rückerfassung zurücknehmen** steht der Auftrag wieder auf **Ausgegeben**, Ihre Eingaben bleiben und lassen sich ändern.

Die **Rechnung** enthält diese Angaben von selbst, auch den [Auslandsanteil](/hilfe/belege#auslandsanteil), siehe [Rückerfassung und Rechnung](/hilfe/belege#aus-der-fahrt). Eine Quittung für Barzahlungen erstellt die Software noch nicht.

## Schritt 7: Rechnung schreiben {#rechnung}

**Wo:** nach der Fahrt direkt im **Fahrtauftrag** mit **Rechnung erstellen**: vor der Rückerfassung oben rechts, danach als nächster Schritt. Der Entwurf öffnet sich sofort. Fahren mehrere Busse, gibt es **eine** Rechnung für alle, und die Taste erscheint erst, wenn jeder Bus rückerfasst ist (wer bei einer Fahrt mit Festpreis im Inland auf die Rückerfassung verzichtet, erstellt die Rechnung aus der Auftragsbestätigung); sie steht dann bei jedem Fahrtauftrag unter **Gehört zu**. Es geht auch auf der Reise oder in der festgeschriebenen Auftragsbestätigung. Eine Anzahlung wird dabei abgezogen, siehe [Rechnung mit Anzahlung](/hilfe/belege#schlussrechnung). Nur was zu keinem Auftrag gehört, legen Sie unter **Belege › Rechnung ohne Fahrt** an, siehe [Folgebelege und Rechnung](/hilfe/belege#rechnung-nach-ab).

1. Prüfen Sie die übernommenen Positionen und ergänzen Sie die tatsächlichen Werte und Zusatzleistungen.
2. Die **Abreise** ist Pflicht (bei mehrtägigen Fahrten mit **Rückkehr**). Auf der Rechnung steht sie als **Leistung**.
3. **Festschreiben:** Die Software prüft die Pflichtangaben und nennt, was fehlt. Danach bekommt die Rechnung ihre Nummer. Fehlt etwas, wird keine Nummer verbraucht.
4. **An den Kunden schicken:** Das PDF ist mit dem Festschreiben schon entstanden, Sie öffnen es mit **Drucken**. {{app}} verschickt nichts, das machen Sie selbst. Setzen Sie danach rechts das Häkchen [An den Kunden verschickt](/hilfe/belege#verschickt). Siehe [Was danach von selbst fertig ist](/hilfe/belege#fertige-dateien).
5. **Hat der Kunde E-Rechnung statt PDF**, ist mit dem Festschreiben auch die E-Rechnung fertig. Rechts steht **XML herunterladen**: Das ist die Datei, die Sie dem Kunden schicken (E-Mail oder Rechnungsportal). Was dafür beim Kunden und in den Firmendaten stehen muss, steht unter [E-Rechnung](/hilfe/belege#e-rechnung). Fehlt etwas, wird nicht festgeschrieben und die Meldung nennt es.

**Regelmäßige Fahrten** rechnen Sie gesammelt mit der [Monatsrechnung](/hilfe/belege#monatsrechnung) ab.

## Schritt 8: Zahlung erfassen {#zahlung}

**Wo:** in der festgeschriebenen Rechnung oder Anzahlungsrechnung, Abschnitt **Zahlungen** (Administrator und Buchhaltung).

1. Klicken Sie **Zahlung erfassen**.
2. **Datum** des Zahlungseingangs auf dem Konto, **Betrag** (vorbelegt mit dem offenen Betrag), **Zahlungsart** und **Verwendungszweck** eintragen, **Zahlung speichern**.
3. Der Zahlstand springt auf **Bezahlt** oder **Teilweise bezahlt**. In der Belegliste steht er unter „Festgeschrieben“.

**Offene Posten finden:** Die Belegliste zeigt je Rechnung **offen**, **teilweise bezahlt** oder **überfällig** mit dem offenen Betrag. Sortieren Sie nach **Datum**, um die ältesten Rechnungen zu sehen.

**Falsch gebucht?** Buchung **stornieren** (mit Grund) und neu buchen. Details unter [Zahlungen](/hilfe/belege#zahlungen).

## Schritt 9: Korrigieren {#korrigieren}

- **Entwurf falsch:** einfach ändern oder **Entwurf löschen**.
- **Angebot oder Auftrag ändert sich:** **Angebot bearbeiten** oder **Stornieren und neu**, siehe [Wenn sich etwas ändert](/hilfe/belege#aendern).
- **Festgeschriebene Rechnung falsch:** **Stornieren**. Es entsteht eine **Stornorechnung** mit negativen Beträgen und dem Verweis auf die Rechnung. Danach schreiben Sie die richtige Rechnung neu. Eine festgeschriebene Rechnung lässt sich nie ändern (GoBD).
- **Bereits Geld erhalten:** Nach dem Storno **Rückzahlung** buchen, wenn Sie das Geld zurückgeben.

## Wenn etwas nicht klappt {#probleme}

| Problem | Ursache und Lösung |
|---|---|
| **„In den Einstellungen sind noch keine Preise hinterlegt“** beim Angebot aus der Tour | Der Administrator trägt unter **Einstellungen › Preise** mindestens einen Preis ein. |
| **„Bitte prüfen“ oben im Beleg** | Satz und Fahrtart passen nicht zusammen, zum Beispiel ermäßigt bei Charter. Satz oder Fahrtart ändern, oder bewusst lassen. Es sperrt nichts. |
| **Festschreiben geht nicht** | Die Meldung nennt, was fehlt: Kunde, Anschrift, Steuernummer der Firma, Leistungsdatum. Unter **Einstellungen › Firmendaten** ergänzen. |
| **Zahlung höher als offen** | Es lässt sich nicht mehr buchen, als offen ist. Prüfen Sie, ob schon eine Zahlung gebucht ist, und ob Sie die Schlussrechnung (nach Abzug) oder die Anzahlungsrechnung meinen. |
| **Zahlung nicht erfassbar** | Nur Administrator und Buchhaltung dürfen buchen, und nur bei festgeschriebenen Rechnungen und Anzahlungsrechnungen. |

## Was noch kommt {#kommt}

Diese Anleitung wird mit jeder Ausbaustufe ergänzt. Geplant sind in dieser Reihenfolge:

1. **Reiseleistungen nach § 25 UStG** (Marge).
2. **Voranmeldungsbericht**, Datenexport, DATEV, Aufbewahrung.

**E-Rechnung** läuft als eigene Spur und wird eingeplant, sobald die Pflicht für Ihr Unternehmen feststeht.
