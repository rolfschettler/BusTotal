# Ablauf: wiederkehrende Fahrten, einzelne Fahrten, Reisen

Stand 2026-12-30. Festgelegt mit dem Auftraggeber. Der Umbau läuft (`PLAN-ABLAUF.md`). Was im Programm noch abweicht, steht in Abschnitt 7.
Umbauplan: `../PLAN-ABLAUF.md`.
Weicht eine andere Unterlage ab (`workflow-reisevorhaben.md`, `../PLAN-FAHRTAUFTRAG.md`), gilt diese hier. Pflichtangaben für den Fahrer: `fahrtauftrag.md`.

**[entschieden]** = Vorgabe des Auftraggebers. **[Vorschlag]** = von Claude ergänzt, noch nicht bestätigt.

## 1. Grundsätze
1. **[entschieden]** Die Art einer Fahrt steht von Anfang an fest und wechselt nie.
2. **[entschieden]** Nach der Zusage ist nur erlaubt, was den Ablauf nicht bricht. Im Zweifel: **Storno und neu**.
3. **[Vorschlag]** Das Programm vermutet nichts, was die Zusage oder die Sperrzeiten betrifft. Fehlt eine Angabe, fragt es vor der Zusage danach.
4. **[entschieden]** Eine geplante Strecke gehört **immer zu genau einem Fahrtauftrag**, ein Fahrtauftrag zu genau einem Bus.

Zusage = festgeschriebene Auftragsbestätigung.

### Fahrt, Fahrtauftrag, Strecke
- **[entschieden]** Eine Fahrt mit zwei Bussen hat zwei Fahrtaufträge und zwei Strecken. Eine Strecke lässt sich auf den weiteren Bus **kopieren**.
- **[Vorschlag]** Die Kopie ist danach eigenständig: Eine Änderung an einem Bus ändert den anderen nie.
- **[Vorschlag]** Der Fahrtauftrag entsteht schon beim Planen, nicht erst mit der Zusage, denn das Angebot braucht die Strecke für den Preis. Bis zur Zusage ist er vorläufig: Er sperrt nichts, steht nicht in der Dispo und lässt sich nicht ausgeben.
- **[Vorschlag]** Angebot, Auftrag und Rechnung entstehen aus den Fahrtaufträgen. Bei Strecke hat jeder Bus seine eigenen Kilometer. Bei Festpreis gilt der Preis für die Fahrt, gleich wie viele Busse fahren.

## 2. Wiederkehrende Fahrten
`Serie anlegen → je Termin ein Fahrtauftrag → fahren → Monatsrechnung → bezahlt`

- **[entschieden]** Ein fester Preis je Fahrt.
- Kein Angebot, keine Auftragsbestätigung, keine Pflicht zur Rückerfassung.
- Fällt ein Termin aus, wird er gestrichen und nicht berechnet.

## 3. Einzelne Fahrt
`Angebot (freiwillig) → Auftrag → je Bus ein Fahrtauftrag → fahren → Rückerfassung → Rechnung → bezahlt`

**[entschieden]** Festpreis **oder** Strecke, gewählt am Anfang. Eine Kombination ist ausgeschlossen.

| | Festpreis | Strecke |
|---|---|---|
| Eingabe | Abholort, Ziel, Tage, Busse, Preis | geplante Strecke, Tage, Busse |
| Weg planen | gibt es nicht, Uhrzeiten trägt die Dispo ein | gehört dazu |
| Preis im Auftrag | verbindlich | vorläufig |
| Rechnung | Festpreis, dazu Zusatzleistungen und Kosten | immer gefahrene Kilometer, dazu Zusatzleistungen und Kosten |
| Tagespauschale, Übernachtung | im Festpreis enthalten | alle Tage von der Abfahrt bis zur Rückkehr, auch Standtage am Ziel |
| Wartezeit des Fahrers am Ziel **[entschieden 2026-12-31]** | im Festpreis enthalten | mit der Tagespauschale abgegolten; wer sie extra berechnet, fügt selbst eine Position hinzu |
| Zweiter Fahrer **[entschieden 2026-12-31]** | im Festpreis enthalten | Anzahl Fahrer steht an der Strecke: Fahrerzeit und Übernachtung zählen je Fahrer, die Tagespauschale einmal je Bus. Das Einteilen ändert den Preis nicht, bei Abweichung gibt es einen Hinweis |
| Rückerfassung | freiwillig, bei Auslandsfahrten Pflicht | Pflicht |

Zu einer einzelnen Fahrt kommt nie eine weitere Strecke hinzu.

## 4. Reise
`Fahrten sammeln → Angebot (freiwillig) → ein Auftrag → Fahrtaufträge → fahren → Rückerfassung → eine Rechnung → bezahlt`

- **[entschieden]** Eine Reise ist eine Sammlung einzelner Fahrten mit **einer** Rechnung.
- Jede Fahrt behält ihre Art und ihren Preis (Ausnahme: Ausflug mit demselben Bus, siehe unten). Die Rechnung zählt sie zusammen, einen Gesamtpreis daneben gibt es nicht.
- **[Vorschlag]** Bis zur Zusage lassen sich Fahrten frei hinzufügen, ändern und entfernen, danach nicht mehr.
- **[entschieden]** Wie viele Fahrtaufträge ein Bus bekommt, folgt aus der geplanten Strecke:

| Geplant | Fahrtaufträge je Bus |
|---|---|
| Hinfahrt mit anschließender Rückfahrt zum Betriebshof | **einer** für Hin- und Rückfahrt |
| Hinfahrt und Rückfahrt als getrennte Strecken | zwei |
| Ausflug (Fahrt vor Ort) mit dem Bus, der am Reiseziel steht | **immer ein eigener**, zusätzlich |
| Fahrt am Reiseziel mit einem anderen Bus **[entschieden 2026-12-31]** | eine Einzelfahrt wie jede andere, ab und bis Betriebshof |

- **[Vorschlag]** Alle Fahrtaufträge desselben Busses lassen sich zusammen einteilen und zusammen drucken.
- **[Vorschlag]** Bei Festpreis gibt es keine Strecke. Dort wählt das Büro beim Anlegen „Hin und zurück“ oder „Nur hin“.

### Zeitfelder im Fahrtauftrag

| Fahrtauftrag | Beginn | Ende |
|---|---|---|
| Hin- und Rückfahrt | Abfahrt Betriebshof | Rückkehr Betriebshof |
| Fahrt vor Ort **[entschieden]** | **Abfahrt vor Ort** | **Rückkehr vor Ort** |
| nur Hinfahrt, Bus bleibt am Ziel **[Vorschlag]** | Abfahrt Betriebshof | Ankunft am Ziel |
| nur Rückfahrt, Bus steht am Ziel **[Vorschlag]** | Abfahrt am Ziel | Rückkehr Betriebshof |

Die Beschriftung gilt überall gleich: Formular, Plantafel, Fahrerblatt, Rückerfassung. Bei Hin- und Rückfahrt bleiben „Abfahrt zur Rückfahrt“, „Ankunft nach der
Rückfahrt“ und „Ausstieg nach der Rückfahrt“ immer im selben Auftrag, auch wenn ein Ausflug dazukommt.

**Nur hin, nur zurück:** Vorgabe ist die leere Fahrt vom und zum Betriebshof, sie steht im Preis. Dass der Bus am Ziel bleibt, wählt man in der Streckenplanung ausdrücklich (Simulation 2026-12-31: Vorher fehlte die leere Heimfahrt unbemerkt im Preis).

### Abrechnung des Ausflugs
**[entschieden]** Fährt **derselbe Bus** den Ausflug, wird er zusammen mit der Hin- und Rückfahrt abgerechnet. Sein km-Stand läuft von Betriebshof bis Betriebshof durch, die Ausflugskilometer sind darin enthalten.

| | Hin- und Rückfahrt | Ausflug, derselbe Bus | Anderer Bus (Einzelfahrt ab Betriebshof) |
|---|---|---|---|
| Fahrtauftrag | ja | ja, nur als Anweisung für den Fahrer | ja |
| Kilometer und Grenzen eintragen | ja, für alles zusammen | nein | ja |
| Eigene Position in der Rechnung | ja | nein | ja |

- **Angebot nach Strecke:** Die geplanten Ausflugskilometer stehen im vorläufigen Preis der Hin- und Rückfahrt.
- **Festpreis:** Der Ausflug ist im Preis enthalten.
- **Ausnahme:** Sind Hin- und Rückfahrt getrennt geplant, gibt es keinen durchgehenden km-Stand. Dann hat der Ausflug eigene Kilometer und eine eigene Position.
- **Anderer Bus:** Er kommt vom Betriebshof. Seine Leerfahrt gehört zu seiner Strecke und zu seinen gefahrenen Kilometern, im Fahrtauftrag stehen „Abfahrt Betriebshof“ und „Rückkehr Betriebshof“. „Vor Ort“ gibt es nur für einen Bus, der dann am Reiseziel steht.
- Ob es derselbe Bus ist, legt das Büro beim Planen fest („Bus 1“, „Bus 2“). Das Programm vermutet es nicht.

## 5. Nach der Zusage

| Was sich ändert | Weg |
|---|---|
| Bus, Fahrer, Fremdunternehmer | direkt im Fahrtauftrag |
| Uhrzeiten, solange der vereinbarte Reisetag bleibt | direkt im Fahrtauftrag |
| Ansprechpartner, Zu- und Ausstiege, Hinweise für den Fahrer | direkt im Fahrtauftrag |
| Etwas kommt unterwegs dazu | Zusatzleistung in der Rückerfassung |
| Abholort, Ziel, Reisetag, Zahl oder Typ der Busse, Preis, Strecke | **Storno und neu** |
| Eine Fahrt kommt zur Reise dazu oder entfällt | **Storno und neu** |

**„Stornieren und neu“ ist eine einzige Taste [Vorschlag]:**
1. Der alte Auftrag und seine Fahrtaufträge gelten als storniert, mit Grund. Bus und Fahrer sind sofort frei.
2. Es entsteht ein neuer Entwurf mit denselben Angaben. Alles ist wieder frei änderbar.
3. Beide verweisen aufeinander. Der Kunde bekommt eine neue Auftragsbestätigung, die die alte ausdrücklich ersetzt.
4. Bus und Fahrer werden neu eingeteilt.

Nicht möglich, sobald ein Fahrtauftrag rückerfasst ist oder eine Rechnung besteht. Beides muss zuerst zurückgenommen werden.

## 6. Disposition: Wann sind Bus und Fahrer gesperrt?

**[entschieden]**

| Art | Gesperrt |
|---|---|
| Einzelne Fahrt | von der Abfahrt am Betriebshof bis zur Rückkehr am Betriebshof |
| Reise | je Bus und Fahrer von jeder Abfahrt am Betriebshof bis zur nächsten Rückkehr am Betriebshof. Steht der Bus dazwischen zu Hause, ist er **frei** |

Wiederkehrende Fahrten zählen je Termin wie eine einzelne Fahrt.

**Bus in der Werkstatt [entschieden 2026-12-31]:** Ein Bus lässt sich für einen Zeitraum sperren, so wie der Urlaub eines Fahrers.

Beispiel, der Bus bleibt am Ziel: Hinfahrt Montag 8 Uhr, Ausflug Mittwoch, Rückfahrt bis Freitag 16 Uhr. Gesperrt ist Montag 8 Uhr bis Freitag 16 Uhr, durchgehend.

Beispiel, der Bus fährt zwischendurch heim: Hinfahrt am 01.12. und leer zurück, Abholung am 04.12. Gesperrt sind nur diese beiden Fahrten, am 02. und 03.12. ist der Bus frei. **[entschieden 2026-12-31, ersetzt die durchgehende Sperre über die ganze Reise]**

Was daraus folgt:
- Maßgeblich ist, ob der Bus zum Betriebshof zurückkehrt. Bleibt er am Ziel („Nur hin“ ohne Leerfahrt nach Hause), ist er bis zu seiner Rückkehr gesperrt, auch an Tagen ohne Fahrt.
- Ein Bus, der nur für den Ausflug vom Betriebshof kommt, ist nur für diese Fahrt gesperrt.
- Für den Fahrer gilt dasselbe wie für seinen Bus.
- Es zählen nur Abfahrt und Rückkehr am **Betriebshof**. „Abfahrt vor Ort“ und „Rückkehr vor Ort“ verlängern oder verkürzen die Sperre nicht.
- Innerhalb einer Reise steht ein Ausflug der Hin- und Rückfahrt desselben Busses nicht im Weg. **[Vorschlag]** Gewarnt wird nur, wenn er vor der Ankunft am Ziel beginnt, nach der Abfahrt zur Rückfahrt endet oder sich zwei Ausflüge desselben Busses oder Fahrers überschneiden.

Weitere Regeln:
- **Uhrzeiten fehlen noch:** Es zählen die ganzen Tage.
- **Angebot:** sperrt nichts. Gesperrt wird ab der Zusage und Einteilung.
- **Storniert oder gestrichen:** gibt sofort frei.
- **Fremdunternehmer:** sperrt keinen eigenen Bus und keinen eigenen Fahrer.
- **Doppelt verplant, Fahrer abwesend oder Bus gesperrt [entschieden 2026-12-31]:** Das Programm warnt nur. Einteilen und Ausgeben gehen trotzdem.
- **Zwischen zwei Einsätzen:** unter 30 Minuten Hinweis „knapp“ (Annahme, wie bisher). Die Ruhezeit über Nacht prüft das Programm nicht **[entschieden 2026-12-31]**.

## 7. Was im Programm heute abweicht
Geprüft am Code, 2026-12-30. „Erledigt“ heißt: seitdem umgebaut, die Spalte „Heute“ beschreibt den alten Stand.

| Nr. | Heute | Soll |
|---|---|---|
| 1 (erledigt) | Auf der Reise geht „Weitere Strecke“ auch nach der Zusage | nur vor der Zusage, nie bei einzelnen Fahrten |
| 2 (erledigt) | „Auftrag ändern“ ersetzt den Auftrag und passt vorhandene Fahrtaufträge an (`JourneyPlanner::quote`, `TripOrderBuilder::apply`) | entfällt, dafür „Stornieren und neu“ |
| 3 (erledigt) | Eine Auftragsbestätigung lässt sich nicht stornieren, nur die ganze Reise absagen. Einen neuen Entwurf aus dem alten Auftrag gibt es nicht | „Stornieren und neu“ |
| 4 (erledigt) | Die Preisart gilt für den ganzen Beleg und ist im Entwurf frei umschaltbar, auch noch in der Rechnung | gehört zur Fahrt und steht fest |
| 5 (erledigt) | Auch Belege aus der Streckenplanung sind zunächst „Festpreis“ | Strecke immer nach gefahrenen Kilometern |
| 6 (erledigt) | Eine Fahrt mit Festpreis bietet „Strecke planen“ an | entfällt |
| 7 (erledigt) | „Neue Fahrt“ kennt nur den Festpreis und fragt keinen Fahrzeugtyp ab | Art am Anfang wählen, Fahrzeugtyp angeben |
| 8 (erledigt) | Jede Rechnung geht nach Rückfrage auch ohne Rückerfassung | nur bei Festpreis im Inland |
| 9 (erledigt) | Ob eine Fahrt mit Festpreis ins Ausland geht, weiß das Programm nicht | Angabe bei der Fahrt nötig |
| 10 (erledigt) | Abholort, Ziel und Reisetag sind im Fahrtauftrag frei änderbar | fest, nur Uhrzeiten änderbar |
| 11 (erledigt, bis zur Zusage als `journey_sections.bus_no`) | Eine Strecke gehört zur Reise und gilt für alle ihre Busse; Fahrtaufträge werden erst mit der Zusage daraus abgeleitet (`journey_sections`, `TripOrderBuilder`) | Strecke gehört zum Fahrtauftrag, je Bus eine, kopierbar |
| 12 (erledigt) | Ein Fahrtauftrag je Bus und Reise mit mehreren Strecken, dazu „Strecken abtrennen“ und „Wieder zusammenlegen“ | Hin- und Rückfahrt ein Auftrag, wenn so geplant; Fahrt vor Ort immer ein eigener. Beide Funktionen entfallen |
| 13 (erledigt) | Gesperrt wird je Fahrtauftrag, ein Bus am Ziel gilt an den Tagen dazwischen als frei | Bleibt der Bus am Ziel, ist er von der Hinfahrt bis zur Rückfahrt durchgehend belegt, und alle seine Fahrten haben denselben Bus und dieselben Fahrer (entschieden 2027-01-01). Fährt er zwischendurch heim, ist er dazwischen frei |
| 14 | Doppelt verplant oder Fahrer abwesend ist nur ein Hinweis, Ausgeben geht trotzdem | bleibt so (entschieden 2026-12-31) |
| 15 (erledigt) | Zwei Teile derselben Reise und desselben Busses werden nie gegeneinander geprüft, auch wenn sich ihre Zeiten überschneiden (`TripAvailability::compare`) | Hinweis „Bitte die Uhrzeiten berichtigen“ an beiden Fahrten, auf der Plantafel rot |
| 16 | Die Ruhezeit des Fahrers zwischen zwei Einsätzen wird nicht geprüft | bleibt so (entschieden 2026-12-31) |
| 17 (erledigt) | Ein Bus in der Werkstatt lässt sich nicht als gesperrt eintragen | Zeitraum sperren, wie der Urlaub eines Fahrers (Schritt 5) |
| 18 (erledigt) | Ein Ausflug heißt im Fahrtauftrag „Abfahrt“ und „Ende der Fahrt“, als letzte Strecke „Rückkehr Betriebshof“ (`TripOrderLeg::labels`) | „Abfahrt vor Ort“ und „Rückkehr vor Ort“ |

## 8. Offen
1. **Anzahlung bei „Stornieren und neu“ [so gebaut am 2026-12-30]:** Der Vorgang bleibt derselbe, storniert werden nur Auftrag und Fahrtaufträge. Die Anzahlung gehört zum Vorgang und wird in der neuen Rechnung einmal abgezogen.
2. **Bus in der Werkstatt [entschieden 2026-12-31]:** Ja, für einen Zeitraum sperrbar, siehe Abschnitt 6.

## 9. Nachweis
Jeder Fall läuft als fester Test vom Anlegen bis zur bezahlten Rechnung. Geprüft werden Busse, Zeiten, Orte, Sperrzeiten und Beträge.

- wiederkehrende Fahrt mit einem gestrichenen Termin
- einzelne Fahrt mit Festpreis, ein Bus und mehrere Busse
- einzelne Fahrt nach Strecke
- Mehrtagesfahrt
- Reise mit Hin- und Rückfahrt in einem Auftrag und einem Ausflug desselben Busses: eine Position, Ausflugskilometer enthalten
- Reise mit getrennter Hinfahrt, Ausflug und getrennter Rückfahrt, Festpreis und Strecke gemischt
- Reise mit zwei Bussen, einer nur für den Ausflug: der erste über die ganze Reise gesperrt, der zweite nur für den Ausflug
- Reise mit getrennter Hin- und Rückfahrt: Bleibt der Bus am Ziel, sind Bus und Fahrer dazwischen belegt; fährt er heim, sind sie frei
- zwei Busse mit kopierter Strecke, danach eine davon geändert
- „Stornieren und neu“, auch mit Anzahlung
- Auslandsfahrt mit Festpreis
