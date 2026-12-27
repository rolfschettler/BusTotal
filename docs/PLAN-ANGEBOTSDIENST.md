# Plan: Angebotsdienst (Angebotsentwurf aus wenigen Angaben)

Stand 2026-12-27, **Entscheidungen getroffen, noch nichts gebaut.** Zuerst kommt die Ortssuche (`PLAN-ORTSSUCHE.md`), dieser Plan setzt sie voraus.
Grundlagen: `PLAN-ORTSSUCHE.md`, `STRECKENPLANUNG.md`, `FAHRPLAN.md` (Phase 5 und 6), `route-planning.component.ts` (`createQuote`, `buildTourPayload`, `buildPlan`).

## Ziel
Ein Dienst im Backend macht aus Kunde, Orten, Termin, Fahrzeugen und Personenzahl einen Angebotsentwurf. Fehlt etwas oder ist ein Ort
mehrdeutig, legt er nichts an und nennt, was fehlt und was zur Wahl steht. Heute ruft ihn eine Schnittstelle auf, später eine KI.

## Was heute schon da ist (im Code geprüft)
| Baustein | Aufgabe | Änderung |
|---|---|---|
| `PlaceFinder` mit `PlaceMatcher` | Ort suchen und entscheiden: eindeutig, mehrdeutig, nicht gefunden (aus `PLAN-ORTSSUCHE.md`) | keine |
| `TourCalculator::calculate()` | Strecke, Leerfahrten, Zeitplan, Warnungen | keine |
| `JourneyService::addSection()`, `JourneyPlanner::quote()` | Strecken einer Reise und ihr Angebot | `addSection` nimmt zusätzlich die Personenzahl an |
| `TourPayload::rules()` | Form der Tourdaten | keine |
| `QuoteService::draftFromTour()` | Preise, Reise, Strecke, Entwurf in einer Transaktion | nimmt zusätzlich die Personenzahl an |
| `RespondsToRoutingFailure` | Fehler des Routing-Dienstes als 422 oder 424 | keine |

Der Ablauf dazwischen steht nur im Browser: Ortstext in Koordinaten, Rückfahrt als letzter Halt, Runden der Kilometer, `tour` und `plan`.

## Was beim Lesen auffiel
1. **Abfahrt:** `start_at` ist im Rechner der Beginn der ganzen Tour, mit Anfahrt also die Abfahrt am **Betriebshof**, nicht beim Kunden.
2. **Mehrtägige Rückfahrt:** `days` zählt nur Tage, an denen gefahren wird. Wartet der Bus drei Tage am Ziel, fehlten Tagespauschalen und
   Übernachtungen im Preis. Deshalb werden daraus zwei Strecken (Entscheidung 2).
3. **Fahrtart:** Ohne Angabe setzt `draftFromTour` still „Gelegenheitsverkehr“. Davon hängt der Steuersatz ab.
4. **Betriebshof:** In der Streckenplanung ist bei einfacher Fahrt die Anfahrt vorgewählt, die leere Rückfahrt zum Betriebshof nicht.
5. **Archivierte Kunden:** Die Regel `exists:customers,id` lässt sie durch. Der neue Dienst lehnt sie ab.
6. **Name bei Rückfahrt zum Start:** `tourTitle()` ergibt laut Code „Ulm – Ulm“. Der Dienst nimmt „Von – Nach“; die Streckenplanung bleibt
   in diesem Plan unverändert.

## Entscheidungen (getroffen am 2026-12-27)
**1. Fahrtart.** `trip_kind` ist freiwillig, Vorgabe ist Gelegenheitsverkehr. Sie steht **immer** in `applied`, denn sie bestimmt den Steuersatz.

**2. Hin- und Rückfahrt.** Datum und Uhrzeit der Rückfahrt sind Pflicht.
- **Rückfahrt am selben Tag:** eine Strecke über `draftFromTour`. Der Dienst legt nur an, was der Zeitplan an einem Arbeitstag schafft (keine Ruhezeit nötig).
- **Rückfahrt an einem späteren Tag:** eine Reise mit **zwei Strecken** (Hinfahrt, Rückfahrt) über `JourneyService::addSection()`, das Angebot über
  `JourneyPlanner::quote()`. Reise, Strecken und Entwurf entstehen in **einer** Transaktion: Scheitert eines, bleibt nichts übrig.
- Dann ist **`bus_stays`** Pflicht:

| `bus_stays` | Hinfahrt | Rückfahrt |
|---|---|---|
| `true`: Bus bleibt am Ziel | Betriebshof → Von → Nach | Nach → Von → Betriebshof |
| `false`: Bus fährt leer zurück und kommt leer wieder | Betriebshof → Von → Nach → Betriebshof | Betriebshof → Nach → Von → Betriebshof |

- Bei `true` nennt `warnings` die Standtage, die **nicht** eingerechnet sind (Tage zwischen Ankunft und Rückfahrt, an denen der Bus steht). Wer sie berechnen
  will, ergänzt eine Position im Entwurf.
- Zwischenhalte gelten nur für die Hinfahrt, die Rückfahrt geht direkt. Das steht in `applied`.

**3. Abreise.** Gemeint ist die Abfahrt beim Kunden („Von“). Der Dienst rechnet die Abfahrt am Betriebshof daraus zurück. Im
Angebot steht der Tag der Abreise, im Plan der Strecke die Abfahrt am Betriebshof.

**4. Leerfahrten.** Der Bus kommt vom Betriebshof und fährt dorthin zurück, auch bei einfacher Fahrt. Folge: Bei einfacher Fahrt
ist das Angebot teurer als eines aus der Streckenplanung ohne das Häkchen „Rückfahrt zum Betriebshof“. Ausnahme: Bei `bus_stays: true` bleibt er am Ziel.

**5. Wann ist ein Ort eindeutig?** Geregelt in `PLAN-ORTSSUCHE.md`. Der Angebotsdienst nutzt dieselbe Regel wie die Streckenplanung.

**6. Personenzahl.** Neue Spalte `journey_sections.passengers` (ganze Zahl, leer erlaubt), Personen **insgesamt** je Strecke.
- Dort steht schon der Fahrzeugbedarf, und Hin- und Rückfahrt können verschieden besetzt sein. Am Beleg oder an der Reise ginge das nicht.
- Beim Festschreiben geht sie mit der Fahrtbeschreibung (`tour_snapshot`) in Auftragsbestätigung und Fahrtauftrag.
- `trip_orders.passengers` bleibt Text und gilt **je Bus**. Bei einem Bus wird die Zahl vorbelegt. Bei mehreren bleibt das Feld leer, weil die
  Verteilung nicht bekannt ist und eine Gesamtzahl eine falsche Sitzplatzwarnung auslösen würde.
- Auf den Preis hat sie keinen Einfluss, die Strecke gilt durch sie nie als „geändert“.
- Vor dem Fahrtauftrag ist sie in der Oberfläche noch nicht zu sehen. Ein Feld „Personen“ an der Strecke wäre ein eigener kleiner Schritt.

## Schnittstelle
`POST /api/quotes/from-inquiry`, `role:admin,disponent`, höchstens 30 Aufrufe je Minute.

```json
{
  "customer_id": "<uuid>",
  "from": "Laupheim",
  "to": { "label": "Neustadt an der Weinstraße", "lat": 49.35, "lon": 8.14 },
  "via": [{ "place": "Ulm", "dwell_minutes": 15 }],
  "departure_date": "2027-05-10", "departure_time": "07:30",
  "round_trip": true, "return_date": "2027-05-13", "return_time": "09:00", "bus_stays": true,
  "vehicle_type": "reisebus", "vehicle_count": 1,
  "passengers": 45, "trip_kind": "gelegenheit", "depot_id": null
}
```
- Ein Ort ist Text oder ein gewählter Treffer mit Koordinaten. Die Auswahl aus der Antwort geht unverändert zurück.
- Zeiten gelten in deutscher Zeit. Datum und Uhrzeit sind getrennt, damit die Antwort genau sagt, was fehlt.
- Pflicht ist alles außer `via`, `depot_id` und `trip_kind`. `return_date` und `return_time` sind nur bei `round_trip: true` Pflicht, `bus_stays` nur, wenn die
  Rückfahrt an einem späteren Tag liegt. Bei einer Rückfahrt am selben Tag bleibt es ohne Wirkung.

**Angelegt (201):** `status: "created"`, `document` (wie bei `from-tour`), `applied`, `warnings` (Lenk- und Ruhezeiten, nicht eingerechnete Standtage).
Bei zwei Strecken gehören `applied` und `warnings` zur ganzen Reise, Hinweise einer Strecke nennen sie.

**Nicht angelegt (422):**
```json
{
  "status": "incomplete",
  "message": "Es fehlt das Datum der Abreise. „Neustadt“ ist nicht eindeutig.",
  "missing": [{ "field": "departure_date", "label": "Datum der Abreise" }],
  "choices": [{ "field": "to", "label": "Nach", "query": "Neustadt", "options": [{ "label": "…", "lat": 0, "lon": 0 }] }],
  "invalid": [{ "field": "return_time", "code": "before_arrival", "message": "…" }]
}
```
- Alle Lücken kommen in **einer** Antwort. Feste Auswahlen (Fahrzeugtyp, Betriebshof, `bus_stays`) stehen mit ihren Werten in `choices`.
- `invalid` umfasst: Ort nicht gefunden, Kunde unbekannt oder archiviert, Abreise vorbei, Rückfahrt vor Ankunft, Rückfahrt am
  selben Tag nicht an einem Arbeitstag zu schaffen, keine Preise hinterlegt.
- Störungen des Routing-Dienstes kommen wie heute als 422 oder 424 mit `reason`.

**`applied` macht jede Vorgabe sichtbar:** Fahrtart (immer, auch wenn sie angegeben wurde), verwendeter Betriebshof mit Leerfahrten, gefundene Orte, Abfahrt am Betriebshof, Aufenthalt an
Zwischenhalten ohne Angabe 0 Minuten, Fahrer am Ziel nicht frei, keine 10-Stunden-Tage, kein Zuschlag von Hand, Feiertage nach Betriebssitz,
Route ohne Fahrzeugmaße (es ist noch kein bestimmter Bus gewählt).

## Ablauf im Dienst
1. Angaben prüfen: Kunde, Betriebshof, Fahrzeugtyp, Termine und ob Preise hinterlegt sind (`PricingSetting::hasAnyPrice`). Fehlen Preise,
   endet es hier ohne Anfrage nach außen.
2. Orte über `PlaceFinder` suchen, auch wenn andere Angaben fehlen. Dank Zwischenspeicher kostet derselbe Text beim zweiten Versuch keine neue Anfrage.
3. Ist etwas offen: Antwort „incomplete“, Ende. Es wird auch kein Ort gespeichert (`places`).
4. **Eine Strecke** (einfache Fahrt, Rückfahrt am selben Tag): Tour berechnen. Aus dem Zeitplan ergeben sich Anfahrt und Ankunft am Ziel, daraus Abfahrt
   am Betriebshof und Aufenthalt. Die zweite Berechnung nimmt die Route aus dem Zwischenspeicher: **eine** Routenanfrage.
   **Zwei Strecken** (Rückfahrt an einem späteren Tag): beide Touren nach der Tabelle in Entscheidung 2 berechnen, je Strecke **eine** Routenanfrage. Liegt die
   Rückfahrt vor der Ankunft der Hinfahrt, endet es hier mit `invalid`. Bei `bus_stays: false` warnt der Dienst, wenn der Bus nicht rechtzeitig vom
   Betriebshof wieder losfahren könnte.
5. Tourdaten je Strecke in der Form von `TourPayload` bauen und gegen dessen Regeln prüfen. Erst danach wird etwas gespeichert.
6. Anlegen, festgeschrieben wird nie:
   - eine Strecke: `QuoteService::draftFromTour()`,
   - zwei Strecken: in einer Transaktion Reise mit Kunde anlegen, `addSection()` für Hinfahrt und Rückfahrt mit ihrem Datum, dann `JourneyPlanner::quote()`.
## Neue und geänderte Dateien (Backend)
- `app/Services/InquiryQuoteService.php`: der Ablauf, `draft(array $input): InquiryResult`. Kennt weder Anfrage noch Antwort von HTTP.
- `app/Services/InquiryResult.php`: angelegt oder unvollständig, mit `toArray()`.
- `app/Services/TourPayloadBuilder.php`: Rechenergebnis zu `tour` und `plan`, Gegenstück zu `buildTourPayload`, `buildPlan` und `storableRoute`.
- `app/Http/Controllers/Api/InquiryQuoteController.php`: ruft den Dienst auf und übersetzt das Ergebnis in 201, 422 oder 424.
- Migration `journey_sections.passengers`; angepasst: `JourneySection`, `JourneyService`, `QuoteService`, `TourSnapshotService`, `TripOrderService`, `routes/api.php`.

**Für die KI später:** Sie ruft denselben Dienst auf und bekommt dieselbe strukturierte Antwort. Ihr Zugang braucht dieselbe Rollenprüfung,
denn die Rechte hängen wie überall an der Route.

## Tests zuerst
`tests/Feature/InquiryQuoteTest.php`, Ortssuche und Routing mit `Http::fake`:
1. **Vollständige Angaben:** ein Entwurf ohne Nummer mit Kunde, Abreisetag, Positionen, Strecke, Plan und Personenzahl; genau eine Routenanfrage.
2. **Fehlendes Datum:** `missing` nennt es; keine Reise, kein Beleg, kein Ort gespeichert, keine Routenanfrage.
3. **Mehrdeutiger Ort:** `choices` mit Treffern; mit einem davon klappt der zweite Aufruf.
4. **Ulm–Dresden einfach:** eine Strecke Betriebshof → Ulm → Dresden → Betriebshof, beide Leerfahrten im Angebot, Fahrtart in `applied`.
5. **Rückfahrt am selben Tag:** Rückweg zählt als Fahrt mit Fahrgästen, Aufenthalt stimmt. Dazu: Rückfahrt fehlt, liegt vor der Ankunft, passt nicht
   in einen Arbeitstag.
6. **Ulm–Dresden mit Rückfahrt drei Tage später, `bus_stays: true`:** zwei Strecken mit ihrem Datum, keine Leerfahrt ab Dresden, ein Entwurf mit den Positionen
   beider Strecken, `warnings` nennt die Standtage.
7. **Dasselbe mit `bus_stays: false`:** beide Strecken mit Leerfahrt hin und zurück, keine Warnung zu Standtagen, höherer Preis als bei `true`.
8. **`bus_stays` fehlt** bei späterer Rückfahrt: `missing` nennt es, nichts angelegt. **Scheitert das Angebot**, bleiben weder Reise noch Strecken übrig.
9. **Fehlende Preise:** nichts angelegt, keine Anfrage nach außen.
10. **Falsche Rolle:** Buchhaltung und Fahrer 403, ohne Anmeldung 401.

Außerdem: mehrere Lücken in einer Antwort, Ort nicht gefunden, archivierter Kunde, kein Betriebshof, Störung des Dienstes (424), Abreise kurz nach
Mitternacht, Personenzahl im Fahrtauftrag bei einem und bei zwei Bussen. Ein Vergleichstest belegt, dass derselbe Fall über `from-tour`
dieselben Positionen ergibt. Die Ortsregeln haben eigene Tests aus der Ortssuche, die echten Antworten dort dienen auch hier als Testdaten.

## Bau in Schritten
1. Personenzahl: Migration (führe ich selbst aus), Weitergabe bis in den Fahrtauftrag.
2. `TourPayloadBuilder`.
3. `InquiryQuoteService` mit allen Fällen, dann Controller und Route.
4. Alle Backend-Tests, danach `STRECKENPLANUNG.md` und `FAHRPLAN.md`.

## Bewusst nicht enthalten
- Oberfläche, KI-Anbindung, Umbau der Streckenplanung auf den neuen Dienst. Die Tourdaten werden damit an zwei Stellen gebaut (Browser und Server).
- Preis für Standtage am Ziel (nur Hinweis in `warnings`), Zwischenhalte auf der Rückfahrt, Ausflüge vor Ort, verschiedene Fahrzeugtypen in einem Angebot, Reihenfolge optimieren.
- Prüfung, ob die Personen in die gewählten Busse passen: Ein Fahrzeugtyp hat keine feste Sitzplatzzahl.
- Schutz vor doppeltem Aufruf: Zwei gleiche Aufrufe ergeben zwei Entwürfe, wie heute bei `from-tour`.
