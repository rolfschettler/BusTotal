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
 ├── Strecke 1: Hinfahrt           = Tour aus dem Archiv + Fahrzeuge (Typ × Anzahl)
 ├── Strecke 2: Fahrt vor Ort      = eigene Angaben (km, Fahrzeit) + Fahrzeuge
 ├── Strecke 3: Rückfahrt          = Tour aus dem Archiv + Fahrzeuge
 │
 └── Belege: Angebot → Auftragsbestätigung → (Anzahlung) → Rechnung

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
| **Beleg** | Angebot, Auftragsbestätigung, Anzahlungsrechnung, Rechnung (und Storno). Jeder Beleg hängt an der Reise; ein festgeschriebener ist **unveränderlich** und trägt die **Fahrtbeschreibung**, wie sie beim Festschreiben galt. | **Belege**, Linienplan oben im Beleg |

**Der rote Faden:** Sie legen eine **Reise** an und fügen ihr Strecke für Strecke hinzu: Hinfahrt, Fahrten vor Ort, Rückfahrt. Jede Strecke bearbeiten Sie in der Streckenplanung: berechnen, aus einer Vorlage übernehmen oder ohne Route eintragen. Aus den Strecken erstellen Sie das **Angebot**; ändern Sie später eine Strecke, gleicht **Angebot aktualisieren** ihre Positionen ab. Das Angebot wird zur Auftragsbestätigung und zur Rechnung, alles bleibt in **einer** Reise. Für eine **einzelne Fahrt** gibt es den **Kurzweg**: Tour berechnen, **Angebot erstellen**, dabei entsteht die Reise mit ihrer ersten Strecke. Die Seite **Reisen** zeigt zu jedem Zeitpunkt, wo die Reise steht und was als Nächstes zu tun ist.

**Gut zu wissen:**
- Eine Änderung an einer Tour im Archiv ändert **keinen** festgeschriebenen Beleg. Beim Festschreiben wird der Stand im Beleg festgehalten.
- Belege ohne Strecke (Pauschalpreise, Zusatzleistungen) legen Sie von Hand an. Sie gehören zu keiner Reise.
- Mit der Auftragsbestätigung entsteht je Strecke und Bus ein **Fahrtauftrag**, siehe [Schritt 5](#fahrt).
- **Nach der Fahrt** tragen Sie die [Rückerfassung](#rueckerfassung) ein (Schritt 6). Die Rechnung schlägt daraus vor, was dazugehört, siehe [Aus der Fahrt](/hilfe/belege#aus-der-fahrt).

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
| 2 | Angebot erstellen, **zwei Wege** | **A:** Streckenplanung › **Angebot erstellen**. **B:** Belege › **Neuer Beleg** (ohne Strecke) | Verfügbar |
| 3 | Auftrag bestätigen | Im festgeschriebenen Angebot: **Auftragsbestätigung erstellen** | Verfügbar |
| 4 | Anzahlung verlangen (optional) | **Anzahlungsrechnung erstellen** | Verfügbar |
| 5 | Fahrt durchführen | **Fahrtaufträge**: Fahrzeug und Fahrer zuweisen, ausgeben, Fahrer-PDF drucken | Verfügbar |
| 6 | Fahrt rückerfassen | **Rückerfassung** im Fahrtauftrag: Zeiten, Kilometerstände, Zusatzleistungen, Kosten | Verfügbar |
| 7 | Rechnung schreiben | **Rechnung erstellen** aus dem Auftrag | Verfügbar |
| 8 | Zahlung erfassen | Abschnitt **Zahlungen** in der Rechnung | Verfügbar |
| 9 | Korrigieren | **Stornieren** und neu erstellen | Verfügbar |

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
| **Wo** | **Streckenplanung**, dann **Angebot erstellen** | **Belege**, dann **Neuer Beleg** |
| **Wer** | Administrator und Disponent | Administrator, Disponent und Buchhaltung |
| **Positionen** | automatisch aus Ihren Preisen (Fahrstrecke, Tagespauschale, Übernachtung, Zuschläge, Mindestpreis) | leer, Sie tragen sie selbst ein |
| **Fahrtart und Steuersatz** | einmal gewählt, gilt für alle Positionen | je Position wählen |
| **Betreff und Abreise** | werden aus Strecke und Abfahrt gefüllt (ohne Abfahrt tragen Sie die Abreise im Angebot ein) | leer |
| **Kunde** | im Beleg wählen | im Beleg wählen |

### Weg A: mit Strecke {#angebot-strecke}

**Wo:** Menü **Streckenplanung**, nach der Berechnung, dann im Beleg.

1. Wählen Sie bei der Strecke die **Fahrtart**. **Gelegenheitsverkehr** (Charter, Ausflug, Gruppenfahrt) ist vorbelegt, das ist der Normalfall. **Linienverkehr** und **Schülerfahrt** gelten nur für genehmigte Linien und Schulträger.
2. Klicken Sie oben rechts auf **Angebot erstellen**.
3. Im Fenster wählen Sie bei Bedarf einen **Zuschlag** und das Bundesland der **Feiertage** und bestätigen mit **Angebot erstellen**. {{app}} legt das Angebot als **Entwurf** an und öffnet es. Dabei entsteht automatisch eine **Reise** mit dieser Strecke (im Tour-Archiv wird dabei nichts gespeichert, das tun Sie mit **Als Vorlage speichern**). Oben im Beleg zeigt der Linienplan die Belege der Reise und den nächsten Schritt, siehe [Reise](/hilfe/belege#reise).
4. Wählen Sie im Beleg den **Kunden** (Suchfeld: Name, Nummer oder Ort).
5. Prüfen Sie die **Positionen**: Preis, Menge, **Fahrtart** und **Steuersatz** lassen sich je Position ändern. Steht oben **„Bitte prüfen“**, passt ein Satz nicht zur Fahrtart. Das ist ein Hinweis und sperrt nichts.
6. **Mehrere Strecken oder Busse?** Öffnen Sie die Reise (Klick auf den Namen der Reise oben im Beleg) und fügen dort Hinfahrt, Fahrt vor Ort und Rückfahrt hinzu, je Strecke mit einem oder mehreren Fahrzeugtypen. Danach **Angebot aktualisieren**. Siehe [Mehrere Strecken und Fahrzeugtypen](/hilfe/belege#mehrere-strecken).
7. **Speichern**, dann **Festschreiben** (nur Administrator und Buchhaltung). Das Angebot bekommt seine Nummer und ist gesperrt. Dabei hält {{app}} die **Fahrtbeschreibung** der Strecken (Halte, Kilometer, Zeiten, Fahrzeuge) unveränderlich im Beleg fest, siehe [Fahrtbeschreibung](/hilfe/belege#fahrtbeschreibung).
8. **Drucken** öffnet die Druckvorschau. Von dort drucken Sie oder speichern als PDF.

### Weg R: aus der Reise {#angebot-reise}

**Wo:** Menü **Reisen**, oben rechts **Neue Reise planen** (Administrator und Disponent). Der Weg für Reisen mit mehreren Strecken, Sie planen sie **Schritt für Schritt**:

1. **Reise anlegen:** Name („Klassenfahrt Realschule Mai“) und, wenn bekannt, der Kunde. Die Reise öffnet sich.
2. **Strecke hinzufügen:** Die Streckenplanung öffnet sich. Art wählen (Hinfahrt, Fahrt vor Ort, Rückfahrt), dann Strecke berechnen, eine **Vorlage laden** oder ohne Route die Werte eintragen (typisch für die Fahrt vor Ort). Fahrzeugtyp und Anzahl wählen Sie je Strecke. **Speichern** führt zurück zur Reise.
3. Weitere Strecken wie in Schritt 2, zum Beispiel die Rückfahrt. Von und Nach der Rückfahrt sind schon mit den vertauschten Orten der Hinfahrt belegt.
4. **Angebot erstellen** auf der Reise: Der Entwurf enthält die Positionen aller Strecken. Prüfen, Kunden wählen, **Speichern**, **Festschreiben**.
5. Ändern oder ergänzen Sie danach eine Strecke, solange das Angebot ein Entwurf ist, gleicht **Angebot aktualisieren** auf der Reise **nur diese Strecke** im Entwurf ab. Die Spalte „Angebot“ in der Streckentabelle zeigt, welche Strecken neu oder geändert sind. Unveränderte Strecken behalten alle Ihre Handänderungen.

Mehr dazu: [Mehrere Strecken und Fahrzeugtypen](/hilfe/belege#mehrere-strecken).

### Weg B: ohne Strecke {#angebot-hand}

**Wo:** Menü **Belege**, oben rechts **Neuer Beleg**.

1. Lassen Sie die **Belegart** auf *Angebot*. Wählen Sie den **Kunden** (Suchfeld: Name, Nummer oder Ort, mindestens zwei Zeichen).
2. Tragen Sie die **Abreise** ein (Pflicht), bei mehrtägigen Fahrten auch die **Rückkehr**, und den **Betreff**.
3. Legen Sie die **Positionen** an: **Bezeichnung**, **Menge**, **Einheit**, **Einzelpreis (netto)**. Mit **Position hinzufügen** kommen weitere dazu.
4. Wählen Sie je Position die **Fahrtart**. Der **Steuersatz** stellt sich passend ein ([Fahrtart und Steuersatz](/hilfe/belege#fahrtart)). Für Positionen, die keine Fahrt sind (Maut, Übernachtung), wählen Sie *Sonstiges* und den Satz von Hand.
5. **Beleg anlegen**, dann wie bei Weg A: prüfen, **Speichern**, **Festschreiben**, **Drucken**.

Das neue Angebot weist oben darauf hin, dass Sie es von Hand anlegen, und verlinkt auf „Neue Reise“ und die Streckenplanung.

### Nach beiden Wegen {#angebot-danach}

**Was Sie danach sehen:** In der Belegliste steht das Angebot mit Nummer und dem Stand „Festgeschrieben“. Bei Weg A und Weg R steht es außerdem unter **Reisen**: Dort sehen Sie die Reise mit ihren Strecken, allen Belegen, dem Stand und dem **nächsten Schritt**, siehe [Die Liste der Reisen](/hilfe/belege#reisen). Die gespeicherte Tour finden Sie unter **Tour-Archiv**. Mehr unter [Belege](/hilfe/belege) und [Fahrtart und Steuersatz](/hilfe/belege#fahrtart).

## Schritt 3: Auftrag bestätigen {#auftrag}

**Wo:** im **festgeschriebenen** Angebot, oben rechts.

1. Klicken Sie **Auftragsbestätigung erstellen**. Es entsteht ein **Entwurf** mit denselben Positionen, Kunde und Fahrtdatum werden übernommen. Der Beleg bleibt in derselben **Reise** und übernimmt die Strecken samt Fahrtbeschreibung des Angebots.
2. Prüfen Sie ihn, **speichern** und **festschreiben** Sie ihn.

**Wichtig:** Der Preis ist ein **Vorschlag**. Ihr Ablauf kann einen vorläufigen Preis vorsehen, der nach der Fahrt durch die tatsächlichen Werte ersetzt wird.

## Schritt 4: Anzahlung verlangen (optional) {#anzahlung}

Auf der Seite der Reise führt beim **Nächsten Schritt** der Link **Fordern Sie eine Anzahlung** zur Auftragsbestätigung (solange es noch keine Anzahlung gibt).

**Wo:** in der festgeschriebenen Auftragsbestätigung.

1. **Anzahlungsrechnung erstellen** (je Auftrag eine). Vorgeschlagen sind 30 % des Auftrags, je Steuersatz eine Position. Den Prozentsatz ändern Sie im Entwurf.
2. **Festschreiben** und an den Kunden schicken (Drucken).
3. Wenn die Anzahlung eingeht: Auf der Reise führt beim **Nächsten Schritt** der Link **Zahlungseingang … erfassen** direkt dorthin. Oder: In der Anzahlungsrechnung im Abschnitt **Zahlungen** **Zahlung erfassen** (siehe [Schritt 8](#zahlung)).

## Schritt 5: Fahrt durchführen {#fahrt}

**Wo:** Menü **Fahrtaufträge**. Administrator und Disponent teilen ein, die Buchhaltung darf lesen und drucken.

Sobald Sie eine **Auftragsbestätigung festschreiben**, legt {{app}} für jede Strecke und **jeden Bus** einen **Fahrtauftrag** an. Ein Doppeldecker und zwei Kleinbusse auf der Hinfahrt ergeben also drei Fahrtaufträge. Sie müssen nichts anlegen. Alle Fahrtaufträge einer Reise erreichen Sie über **Fahrtaufträge öffnen** in der Reise.

### Was ist zu tun? {#fahrten-zu-tun}

Die Liste **Fahrtaufträge** beginnt mit der Ansicht **Laufende**. Dort steht **jede Fahrt, bis ihre Rechnung bezahlt ist**, auch die regelmäßigen Fahrten. Oben stehen die **kommenden Fahrten**, die nächste zuerst, darunter Fahrten ohne Datum und dann die vergangenen, die noch offen sind. Auch ein ausgegebener Auftrag bleibt also stehen. So sieht auch eine Vertretung sofort alles, ohne Fahrtaufträge einzeln zu öffnen. Die Spalte **Nächster Schritt** nennt den Grund, die Taste darunter führt an die richtige Stelle:

| Schritt | Wann er erscheint |
|---|---|
| **Umplanen** | Bus oder Fahrer ist doppelt verplant, oder der Fahrer ist abwesend |
| **Einteilen** | Datum, Bus oder Fahrer 1 fehlt (Fahrer 2 ist freiwillig) |
| **Ausgeben** | Die Fahrt ist eingeteilt, der Fahrer hat den Auftrag noch nicht. Fehlen Abfahrt oder Rückkehr, heißt die Taste **Uhrzeiten eintragen** |
| **Rückerfassen** | Die Fahrt einer Reise ist vorbei, Zeiten und Kilometer fehlen noch |
| **Abrechnen** | Eine regelmäßige Fahrt ist vorbei und steht noch auf keiner Rechnung |
| *ohne Taste* | Der Auftrag ist beim Fahrer, die Fahrt steht bevor oder läuft. Nach der Fahrt erscheint dort **Rückerfassen** oder **Abrechnen** |
| **Rechnung erstellen**, **Rechnung festschreiben** | Die Fahrt ist rückerfasst, die Rechnung fehlt oder ist noch Entwurf |
| **Zahlung erfassen** | Die Rechnung ist festgeschrieben, aber noch nicht vollständig bezahlt. Der Disponent sieht nur den Stand |

**Regelmäßige Fahrten in einer Zeile:** Warten mehrere regelmäßige Fahrten mit gleicher Bezeichnung auf dieselbe Rechnung, stehen sie als eine Zeile da: oben die Bezeichnung, darunter zum Beispiel „25 regelmäßige Fahrten“. So verdecken sie die einzelnen Fahrten nicht. Ein Klick öffnet die Rechnung mit allen Fahrten. Wenn Sie suchen oder einen Schritt auswählen, erscheint jede Fahrt einzeln.

Farbig hinterlegt ist, was in den nächsten 7 Tagen beginnt oder schon vorbei ist. Eine Fahrt verlässt „Laufende“ erst, wenn ihre Rechnung **vollständig bezahlt** oder die Fahrt abgesagt ist. Ob Sie die Rechnung schon verschickt haben, hält {{app}} nicht fest; bis zum Zahlungseingang bleibt sie sichtbar. **Zu tun** lässt die Fahrten weg, bei denen Sie nur auf den Fahrttag oder die Zahlung warten; oben steht, wie viele das sind. **Alle** zeigt den ganzen Bestand. Die Buchhaltung sieht unter „Zu tun“ nur, was nach der Fahrt kommt.

### Der Fahrtauftrag {#fahrtauftrag}

Ein neuer Fahrtauftrag hat den Stand **Zu disponieren**: Der Fahrzeugtyp steht fest (aus dem Angebot), Fahrzeug und Fahrer sind noch offen. Oben im Fahrtauftrag zeigt eine **Ablaufleiste**, wo er steht (**Zu disponieren → Disponiert → Ausgegeben → Rückerfasst**) und was als Nächstes zu tun ist. „Rückerfasst“ setzen Sie mit der [Rückerfassung](#rueckerfassung). Alle Fahrtaufträge einer Reise stehen auch auf der Seite der Reise.

**So kommen Sie weiter:** Unter „Nächster Schritt“ steht immer **eine Taste**. Sie springt zum Feld, das noch fehlt (markiert mit „fehlt noch“), speichert, gibt den Auftrag aus oder druckt ihn.

**Ausgeben ist nicht Festschreiben:** [Festschreiben](/hilfe/belege#entwurf-und-festschreiben) macht einen Beleg gesetzlich endgültig. **Ausgeben** ist die Übergabe an den Fahrer und lässt sich korrigieren.

1. **Öffnen:** In der Liste auf die Zeile klicken. Suchen können Sie nach Strecke, Nummer, Kunde oder Fremdunternehmer, filtern nach dem Stand.
2. **Einteilung** (der Block ganz oben): zuerst die Zeiten, jeweils mit Datum und Uhrzeit, dann Fahrzeug, Fahrer und **Personen**.
   - **Abfahrt Betriebshof** (Pflicht): wann der Bus losfährt.
   - **Bereitstellung beim Kunden** (freiwillig): ab dann haben die Gäste Zugang zum Bus.
   - **Geplante Rückkehr Betriebshof** (Pflicht): ab wann Bus und Fahrer wieder frei sind.

   **Bei einer Reise mit mehreren Strecken** bleibt der Bus am Ziel. Dann fragt der Fahrtauftrag nach den Zeiten, die es wirklich gibt:

   | Strecke | Beginn | Ende |
   |---|---|---|
   | Hinfahrt | Abfahrt Betriebshof | Ankunft am Ziel |
   | Fahrt vor Ort | Abfahrt | Ende der Fahrt |
   | Rückfahrt | Abfahrt am Ziel | Rückkehr Betriebshof |

   Unter dem Feld steht der Ort aus der Streckenplanung. Die **Bereitstellung** (freiwillig) finden Sie bei der Fahrt vor Ort und der Rückfahrt unter **Weitere Angaben**. Haben Sie in der Streckenplanung eine Leerfahrt zurück zum Betriebshof geplant, bleibt es bei **Rückkehr Betriebshof**.

   Kommt der Fahrtauftrag aus einer Auftragsbestätigung, stehen die Tage der Strecke schon da, es fehlen nur die Uhrzeiten. Hat eine Fahrt vor Ort in der Reise noch kein Datum, tragen Sie es hier ein. Ohne diese Zeiten lässt sich der Auftrag nicht ausgeben. **Fahrzeug:** Wählen Sie ein **eigenes Fahrzeug** aus Ihrem Fuhrpark **oder** tragen Sie darunter unter **Weitere Angaben** einen **Fremdunternehmer** mit Kennzeichen ein, wenn ein anderes Unternehmen den Bus stellt. Beides zugleich geht nicht.
3. **Fahrer:** **Fahrer 1** steht in der Einteilung, bei Langstrecken wählen Sie unter **Weitere Angaben** zusätzlich **Fahrer 2**. Die Auswahl für Fahrzeug und Fahrer zeigt schon **vor dem Speichern**, wer frei, belegt oder abwesend ist, und folgt Abfahrt und Rückkehr. Einen Überblick über alle Fahrten gibt die [Plantafel](#plantafel).
   **Bei einer Reise mit mehreren Strecken** steht unter der Einteilung **Bus und Fahrer gelten für**. Vorgewählt ist **die ganze Reise**: Ihre Auswahl gilt dann für alle Strecken. Mit **nur diese Strecke** machen Sie eine Ausnahme, zum Beispiel wenn ein anderer Fahrer die Gruppe abholt. Mehr dazu unter [Eine Reise einteilen](#reise-einteilen).
4. **Weitere Angaben und Hinweise:** Die **Bezeichnung** kommt aus der Reise und nennt die Orte, zum Beispiel „Dresden – Königsbrück“. Sie können sie überschreiben, auch bei der Strecke selbst (Stift in der Reise). Die **Abfahrt beim Kunden** (freiwillig) steht unter **Weitere Angaben**. Die **Personenzahl** im Block **Einteilung** ist ein freier Text: „20“ oder „ca. 20 Pers.“ gehen beide. Unter „Für den Fahrer“ stehen Treffpunkt und Besonderheiten, sie kommen ins Fahrer-PDF. Die interne Notiz steht **nicht** im PDF.
5. **Zu- und Ausstiege** (optional): Steigen unterwegs an weiteren Orten Gäste zu oder aus (Werksfahrten, Vereinsfahrten mit Abholung, Ausstiege bei der Rückreise), tragen Sie mit **Zu- oder Ausstieg hinzufügen** je Ort die **Art** (Zustieg oder Ausstieg), den **Ort**, die **Uhrzeit** und, wenn bekannt, die **Personenzahl** dort ein. Das geht von Hand und ist von der Streckenplanung unabhängig. Sie stehen im Fahrer-PDF in der Reihenfolge, in der Sie sie eingetragen haben.
6. **Speichern.** Sind Fahrzeug und Fahrer (oder ein Fremdunternehmer) eingetragen, steht der Auftrag auf **Disponiert**.
7. **An Fahrer ausgeben:** Nehmen Sie diese Taste erst, wenn der Fahrer den Auftrag bekommen soll. Eine Rückfrage zeigt Termin, Fahrzeug und Fahrer zur Kontrolle. Mit **Jetzt ausgeben** bekommt der Auftrag seine **Nummer** (FA-Jahr-Nummer, fortlaufend). Es wird nichts verschickt: Drucken Sie ihn und geben Sie ihn dem Fahrer. Die Taste ist erst möglich, wenn der Auftrag disponiert und gespeichert ist.
8. **Drucken:** Die Taste **Drucken** öffnet die Druckvorschau mit der **Fahrer-Fassung**. Sie zeigt **keine Preise**: Auftraggeber, Termin, die geplanten Zeiten, Personen, Fahrzeug, Fahrer, Hinweise, die Zu- und Ausstiege und die Strecke mit Halten und Teilstrecken. Der **Auftraggeber** steht auch auf dem Erfassungsblatt. Auf der letzten Seite steht ein **Erfassungsblatt** zum Ausfüllen unterwegs: Zeiten und Kilometerstände, **Grenzübertritte**, **Zusatzleistungen**, **unvorhergesehene Kosten** (Maut, Parken), Notizen und Unterschrift. **Datum und Ort** sind schon eingetragen, soweit sie aus dem Auftrag bekannt sind, Uhrzeiten und Kilometerstände trägt der Fahrer ein. Bei den **Grenzübertritten** steht je Land eine Zeile mit **km-Stand Einfahrt**, **km-Stand Ausfahrt** und **km im Ausland** (der Unterschied).

**Gelber Kasten „Bitte prüfen“:** {{app}} weist darauf hin, wenn etwas nicht zusammenpasst. Das sind **nur Hinweise**, Sie können trotzdem so einteilen. Geprüft wird:
- Das Fahrzeug ist **schon eingesetzt**, ebenso ein **Fahrer**, auch als Fahrer 2. Es zählen die Uhrzeiten von Abfahrt und Rückkehr am Betriebshof: Zwei Fahrten **nacheinander** am selben Tag sind in Ordnung. Liegen weniger als **30 Minuten** dazwischen, sagt der Hinweis, dass es knapp ist. Fehlen bei einer Fahrt die Uhrzeiten, zählt der ganze Tag.
- Bus oder Fahrer sind zwischen Hinfahrt und Rückfahrt **mit einer anderen Reise unterwegs**.
- **Fristen** von Fahrzeug oder Fahrer (zum Beispiel HU, Fahrerkarte, Code 95), die abgelaufen sind oder **vor dem Ende der Fahrt ablaufen**.
- Ein Fahrer ist in dieser Zeit **abwesend** (Urlaub, krank, Schulung).
- Die **Führerscheinklasse** passt nicht zum Fahrzeug. Für Busse bis 17 Sitzplätze genügt D1, sonst braucht der Fahrer D oder DE.
- Das Fahrzeug hat **weniger Sitzplätze** als Fahrgäste vorgesehen sind, oder es ist ein anderer **Typ** als gebucht.

Die **Lenk- und Ruhezeiten** der Fahrer über mehrere Fahrten prüft {{app}} hier noch nicht.

**Nach dem Ausgeben** lassen sich Fahrzeug, Fahrer und Termine nur noch mit einer **Begründung** ändern (Feld „Begründung“ unten im Formular). Die Änderung steht im Änderungsprotokoll. Hinweise für den Fahrer und die interne Notiz können Sie jederzeit ändern.

**Zu früh ausgegeben?** Mit **Ausgabe zurücknehmen** (mit Begründung, Administrator und Disponent) ist der Auftrag wieder frei änderbar und steht erneut auf **Disponiert**. Er **behält seine Nummer** und bekommt sie beim nächsten Ausgeben wieder, so entsteht keine Lücke. Hat der Fahrer den Auftrag schon, informieren Sie ihn: Ein jetzt gedrucktes PDF trägt „AUSGABE ZURÜCKGENOMMEN“. Ein Fahrtauftrag mit Nummer wird nie gelöscht. Das **PDF** wird bei jedem Druck neu aus dem aktuellen Stand erzeugt.

**„Fahrtaufträge prüfen“:** Steht dieser Hinweis in der Reise oder oben im Beleg, passt die Zahl der Busse in der Auftragsbestätigung nicht zur Zahl der Fahrtaufträge, zum Beispiel weil ein Bus dazukam oder wegfiel. {{app}} ändert vorhandene Fahrtaufträge dann nicht von selbst. Prüfen Sie in der Liste, ob einer fehlt oder überzählig ist.

**Abgesagte Reise:** Wird die Reise [abgesagt](/hilfe/belege#reise-absagen), tragen ihre noch nicht rückerfassten Fahrtaufträge den Stand **Abgesagt**. Sie lassen sich nicht mehr ändern oder ausgeben und belegen Fahrzeug und Fahrer nicht mehr. In der Liste finden Sie sie über den Filter „Abgesagt“.

### Die Plantafel {#plantafel}

**Wo:** Menü **Plantafel**. Administrator und Disponent teilen ein, die Buchhaltung sieht die Busse.

Die Plantafel zeigt **einen Kalendermonat**: je Bus eine Zeile, je Tag eine Spalte, jede Fahrt als Balken. Mit **Fahrer** oben schalten Sie auf die Fahrer um, dort stehen auch **Urlaub, Krankheit und Schulung**. Mit **Zurück**, **Heute** und **Weiter** blättern Sie, oder Sie wählen ein Datum. Der Monat ist breiter als der Bildschirm: Schieben Sie die Tafel mit dem Balken am unteren Rand zur Seite, die Namen bleiben links stehen. Beim Öffnen steht die Tafel beim heutigen Tag. Klicken Sie links eine Fahrt an, rollt die Tafel zu ihrem Datum.

**Ein Tag mit Uhrzeiten:** Mit **Tag** oben oder einem Klick auf einen Tag im Kopf der Tafel sehen Sie einen einzelnen Tag von 0 bis 24 Uhr. Jeder Balken ist so lang wie die Fahrt, von der Abfahrt bis zur Rückkehr am Betriebshof. So erkennen Sie freie Lücken sofort. Bei den Bussen stehen **Fahrer 1 und Fahrer 2** im Balken, bei den Fahrern der Bus und der Kollege (**mit …**). Eine Fahrt mit zwei Fahrern steht bei beiden. Ein **Pfeil** am Rand heißt: Die Fahrt begann an einem früheren Tag oder geht am nächsten weiter. Ein **blasser Balken** über den ganzen Tag heißt: Abfahrt oder Rückkehr ist noch nicht eingetragen. Der senkrechte Strich zeigt die aktuelle Uhrzeit. Eingeteilt wird genauso wie in der Ansicht **Monat**.

**Links steht, was noch einzuteilen ist**, die früheste Fahrt zuerst. Fahrten **ohne Datum** stehen darunter für sich: Sie haben noch keinen Tag auf der Tafel und lassen sich nicht ziehen. Klicken Sie die Fahrt an und tragen Sie rechts Abfahrt und Rückkehr am Betriebshof ein, dann steht sie oben bei den Fahrten zum Einteilen. Ganz unten sehen Sie, ob vor oder nach der gezeigten Zeit noch Fahrten offen sind; ein Klick springt dorthin.

**So teilen Sie ein:**
1. **Ziehen:** Ziehen Sie die Fahrt mit der Maus auf die Zeile des Busses oder Fahrers. Während Sie ziehen, steht an jeder Zeile **frei**, **knapp**, **belegt** oder **abwesend**. **Es zählt nur die Zeile, nicht der Tag:** Eine gestrichelte Vorschau zeigt, wo die Fahrt landet, nämlich immer an ihrem eigenen Datum.
2. **Oder anklicken:** Rechts öffnet sich die Einteilung. Wählen Sie **Bus**, **Fahrer 1** und **Fahrer 2** und speichern Sie. Freie stehen in der Auswahl zuerst.

### Eine Reise einteilen {#reise-einteilen}

Fahren Bus und Fahrer zum Ziel, bleiben dort, machen einen Ausflug und kommen Tage oder Wochen später zurück, dann ist das **ein Eintrag** auf der Plantafel, auch wenn es mehrere Fahrtaufträge sind. Eine einfache Fahrt teilen Sie ein wie bisher.

1. **Einmal einteilen:** Ziehen Sie den Eintrag auf einen Bus und danach auf einen Fahrer. Beides gilt für alle Strecken. **Frei** heißt hier: in der ganzen Zeit frei, auch an den Tagen, an denen der Bus nur steht.
2. **Tafel lesen:** Der Balken reicht vom ersten bis zum letzten Tag. An den **gestreiften** Tagen steht der Bus vor Ort.
3. **Zeiten eintragen:** Jede Strecke hat eigene Zeiten. Klicken Sie den Eintrag an und öffnen Sie rechts unter **Strecken der Reise** den jeweiligen Fahrtauftrag. Dort geben Sie ihn auch aus.

**Bleibt der Bus, oder fährt er nach Hause?** Rechts unter **Strecken der Reise** steht zwischen zwei Strecken **Bus bleibt vor Ort**. Fährt er in der Zwischenzeit zurück, klicken Sie auf **Bus fährt nach Hause …**. Dann werden daraus zwei Einträge: Das Abholen teilen Sie für sich ein, auch mit einem anderen Bus und Fahrer. Dazwischen ist der Bus frei. Tragen Sie danach die **Rückkehr** und die neue **Abfahrt am Betriebshof** ein. Der Preis im Auftrag ändert sich dadurch nicht. Ist eine der beiden Strecken schon ausgegeben, nehmen Sie zuerst die Ausgabe zurück.

**Nur eine Strecke anders:** Öffnen Sie den Fahrtauftrag dieser Strecke, wählen Sie **nur diese Strecke** und dann Bus oder Fahrer. Auf der Tafel steht sie danach als eigener Balken, und in der Liste **Strecken der Reise** steht zum Beispiel **anderer Fahrer**.

**Ein Ausflug kommt später dazu:** Er übernimmt Bus und Fahrer der Reise von selbst.

**Zweiter Fahrer:** Fahrer 2 ist freiwillig, ohne ihn gilt die Fahrt als eingeteilt. Schalten Sie oben auf **Fahrer 2**. Links stehen dann alle Fahrten, die nur einen Fahrer haben. Ziehen Sie eine davon auf einen Fahrer, dann wird er **Fahrer 2**. Oder zeigen Sie in der Tafel mit der Maus auf eine Fahrt, klicken Sie auf **+ Fahrer 2** und wählen Sie ihn rechts aus.

**Umplanen:** Ziehen Sie den Balken auf eine andere Zeile. Ist der Fahrtauftrag schon **ausgegeben**, fragt {{app}} nach einer Begründung. Nehmen Sie Bus oder Fahrer ganz heraus, steht die Fahrt wieder links unter **Noch einzuteilen**, auch wenn sie schon ausgegeben war. Rückerfasste Fahrten lassen sich nicht verschieben.

**Gut zu wissen:**
- **Ein eingetragenes Datum** lässt sich hier nicht verschieben, denn es gehört zum Auftrag des Kunden. Sie ändern es im Fahrtauftrag.
- **Überschneidung:** Im Balken stehen **Beginn und Ende**, so sehen Sie, ob Fahrten nacheinander liegen. Ist ein Bus oder Fahrer zur selben Zeit doppelt verplant oder abwesend, wird der Balken **rot**, und am Anfang der Zeile steht zum Beispiel **Überschneidung 21.12.** Rot ist immer nur, was in dieser Ansicht liegt: bei **Busse** der Bus, bei **Fahrer** der Fahrer. Das rote Zeichen am Balken sehen Sie in beiden Ansichten; ist der Balken selbst nicht rot, liegt es an der anderen Ansicht. Am Umschalter **Busse** und **Fahrer** steht ein rotes Zeichen mit der Zahl der Busse oder Fahrer, bei denen es klemmt. Wechseln Sie in diese Ansicht und ziehen Sie dort eine der Fahrten auf eine andere Zeile. Steht dort nichts, passen die Fahrten nacheinander.
- **Unterwegs:** Steht ein Bus oder Fahrer gerade am Ziel einer Reise, wird eine andere Fahrt in dieser Zeit rot, und an der Zeile steht **Unterwegs**. Fährt er zwischendurch nach Hause, stellen Sie das an der Reise um (siehe [Eine Reise einteilen](#reise-einteilen)).
- **Mehrere Fahrten am selben Tag:** Ist der Bus von der ersten Fahrt zurück, bevor die nächste beginnt, ist er frei. **Knapp** heißt: weniger als 30 Minuten dazwischen. Fehlt die Uhrzeit der Rückkehr, bekommen Sie nur einen Hinweis und prüfen selbst, ob die Zeit reicht.
- **Warndreieck:** Etwas anderes ist zu prüfen, zum Beispiel eine abgelaufene Frist oder wenig Zeit zwischen zwei Fahrten. Klicken Sie auf die Fahrt, rechts steht der Grund. Sie können trotzdem so einteilen.
- **Zwei Personen teilen gleichzeitig ein:** Wer später speichert, bekommt eine Meldung und sieht den neuen Stand. Es wird nichts überschrieben.
- **Lenk- und Ruhezeiten** über mehrere Fahrten prüft die Plantafel noch nicht.

### Regelmäßige Fahrten (Werksverkehr) {#regelmaessige-fahrten}

Für Fahrten, die sich wiederholen, brauchen Sie weder Reise noch Angebot.

**Wo:** in der Liste der Fahrtaufträge die Taste **Regelmäßige Fahrten** (Administrator und Disponent).

1. **Kunde**, **Bezeichnung**, **Preis je Fahrt netto** und **Fahrtart** eintragen. Schreiben Sie die Strecke in die Bezeichnung, zum Beispiel „Werksfahrt Bahnhof – Werk 2, Frühschicht“: So steht sie auf der Rechnung und in der Fahrtenliste.
2. **Von**, **Bis** und die **Wochentage** wählen, dazu die Uhrzeiten: **Abfahrt Betriebshof** und **Rückkehr Betriebshof** (Pflicht), **Bereitstellung** und **Abfahrt beim Kunden** (freiwillig, die Abfahrt steht in der Fahrtenliste zur Rechnung). Eine Uhrzeit, die früher liegt als die Abfahrt am Betriebshof, gilt für den nächsten Tag (Nachtschicht). Darunter erscheinen die Termine; Feiertage und Ferien haken Sie ab.
3. Wenn Sie möchten, **Fahrzeug** und **Fahrer 1** für alle Termine vorbelegen.
4. **Fahrten anlegen:** Je Termin entsteht ein eigener Fahrtauftrag, den Sie wie jeden anderen ändern, ausgeben und drucken. Ein Termin, den es schon gibt, wird nicht doppelt angelegt.

**Eine Fahrt fällt aus:** Öffnen Sie den Fahrtauftrag und wählen Sie **Fahrt entfällt**. Sie wird dann nicht berechnet. Mit **Fahrt findet doch statt** nehmen Sie das zurück.

**Abrechnen:** am Monatsende mit der [Monatsrechnung](/hilfe/belege#monatsrechnung). Eine Rückerfassung ist dafür nicht nötig.

## Schritt 6: Fahrt rückerfassen {#rueckerfassung}

**Wo:** im Fahrtauftrag die Taste **Rückerfassung**, in der Liste der Fahrtaufträge das Symbol mit dem Haken oder auf der Seite der Reise der Link **Rückerfassung**. In der Ansicht **Zu tun** zeigt der Schritt **Rückerfassen** alle Fahrten, bei denen das noch fehlt. Eintragen dürfen Administrator, Disponent und Buchhaltung. Der Auftrag muss mindestens **Disponiert** sein.

Unter **Nächster Schritt** steht eine Taste: **Fehlendes eintragen** springt zum ersten leeren Feld, danach **Speichern** und zuletzt **Rückerfassung abschließen**.

Der Fahrer bringt das ausgefüllte **Erfassungsblatt** zurück, Sie tippen es von oben nach unten ab:

1. **Zeiten und Kilometer:** Datum und Ort sind vorbelegt. Unter der Uhrzeit steht die **geplante** Zeit aus dem Fahrtauftrag (Abfahrt Betriebshof, Bereitstellung, Abfahrt beim Kunden, Rückkehr), Sie tragen die **tatsächliche** ein. Lief es wie geplant, klicken Sie auf die geplante Zeit, dann steht sie im Feld. Bei der Bereitstellung ist kein km-Stand nötig. Bei Strecken einer Reise gibt es nur die passenden Zeilen, bei der Fahrt vor Ort zum Beispiel keine zum Betriebshof. Die **erste Zeile** ist der Anfang, die **letzte** das Ende der Fahrt. Mit **Zeile** fügen Sie eine Zwischenstation ein. **Strecke bis hier** sagt, ob der Bus leer oder mit Fahrgästen gefahren ist. Darunter stehen die gefahrenen und die geplanten Kilometer.
2. **Personen tatsächlich.**
3. **Grenzübertritte:** je Land eine Zeile mit km-Stand bei Ein- und Ausfahrt und woher die Angabe stammt.
4. **Zusatzleistungen** (Sonderfahrt, Wartezeit): Betrag brutto, bar bezahlt oder auf Rechnung, Steuersatz.
5. **Kosten unterwegs** (Maut, Parken, Fähre): Betrag, Beleg-Nummer, ob Sie sie an den Kunden weiterberechnen. **Reisevorleistung** ist je nach Art vorbelegt.
6. **Notizen.**

**Speichern** geht beliebig oft. **Rückerfassung abschließen** speichert, zeigt eine Kurzfassung zur Kontrolle und schließt den Auftrag ab. Dafür nötig sind nur der **km-Stand am Anfang und am Ende** (bei Fremdunternehmern nicht) und vollständige Grenzzeilen. Hatte der Auftrag noch keine Nummer, bekommt er sie jetzt. Vor dem Beginn der Fahrt geht das nicht, und ein km-Stand am Ende darf nicht kleiner sein als am Anfang.

**Gelber Kasten „Bitte prüfen“:** nur Hinweise, zum Beispiel wenn die gefahrenen Kilometer stark von der Planung abweichen oder eine Barzahlung ohne Betrag eingetragen ist.

**Fehler nach dem Abschließen?** Mit **Rückerfassung zurücknehmen** (mit Begründung) steht der Auftrag wieder auf **Ausgegeben**, Ihre Eingaben bleiben und lassen sich ändern. Alle Änderungen stehen im Änderungsprotokoll.

Die **Rechnung** übernimmt diese Angaben auf Wunsch, auch den [Auslandsanteil](/hilfe/belege#auslandsanteil), siehe [Aus der Fahrt](/hilfe/belege#aus-der-fahrt). Eine Quittung für Barzahlungen erstellt die Software noch nicht.

## Schritt 7: Rechnung schreiben {#rechnung}

**Wo:** in der festgeschriebenen Auftragsbestätigung mit **Rechnung erstellen**, mit und ohne Reise. Eine Anzahlung wird dabei abgezogen, siehe [Rechnung mit Anzahlung](/hilfe/belege#schlussrechnung). Nur was zu keinem Auftrag gehört, legen Sie unter **Belege › Neuer Beleg** an, siehe [Folgebelege und Rechnung](/hilfe/belege#rechnung-nach-ab).

1. Prüfen Sie die übernommenen Positionen und ergänzen Sie die tatsächlichen Werte und Zusatzleistungen.
2. Die **Abreise** ist Pflicht (bei mehrtägigen Fahrten mit **Rückkehr**). Auf der Rechnung steht sie als **Leistung**.
3. **Festschreiben:** Die Software prüft die Pflichtangaben und nennt, was fehlt. Danach bekommt die Rechnung ihre Nummer. Fehlt etwas, wird keine Nummer verbraucht.
4. **Drucken** oder als PDF an den Kunden.
5. **Hat der Kunde E-Rechnung statt PDF**, steht nach dem Festschreiben in der rechten Spalte **E-Rechnung (XML)**: Das ist die Datei, die Sie dem Kunden schicken (E-Mail oder Rechnungsportal). Was dafür beim Kunden und in den Firmendaten stehen muss, steht unter [E-Rechnung](/hilfe/belege#e-rechnung). Fehlt etwas, wird nicht festgeschrieben und die Meldung nennt es.

**Regelmäßige Fahrten** rechnen Sie gesammelt mit der [Monatsrechnung](/hilfe/belege#monatsrechnung) ab.

## Schritt 8: Zahlung erfassen {#zahlung}

**Wo:** in der festgeschriebenen Rechnung oder Anzahlungsrechnung, Abschnitt **Zahlungen** (Administrator und Buchhaltung).

1. Klicken Sie **Zahlung erfassen**.
2. **Datum** des Zahlungseingangs auf dem Konto, **Betrag** (vorbelegt mit dem offenen Betrag), **Zahlungsart** und **Verwendungszweck** eintragen, **Buchen**.
3. Der Zahlstand springt auf **Bezahlt** oder **Teilweise bezahlt**. In der Belegliste steht er unter „Festgeschrieben“.

**Offene Posten finden:** Die Belegliste zeigt je Rechnung **offen**, **teilweise bezahlt** oder **überfällig** mit dem offenen Betrag. Sortieren Sie nach **Datum**, um die ältesten Rechnungen zu sehen.

**Falsch gebucht?** Buchung **stornieren** (mit Grund) und neu buchen. Details unter [Zahlungen](/hilfe/belege#zahlungen).

## Schritt 9: Korrigieren {#korrigieren}

- **Entwurf falsch:** einfach ändern oder **Entwurf löschen**.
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
