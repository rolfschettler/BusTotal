# Plan: Bessere Ortssuche für alle Stellen

Stand 2026-12-27, **freigegeben** mit Änderungen (Entscheidung 4 entfällt, vierstellige PLZ gegen Österreich und die Schweiz). **Gebaut** auf
dem Branch `ortssuche`, im Browser noch nicht geprüft.
Danach folgt `PLAN-ANGEBOTSDIENST.md`.

## Ziel
Eine Regel im Backend (`PlaceMatcher`) entscheidet für jede Ortseingabe: **eindeutig, mehrdeutig oder nicht gefunden**. Bisher gilt überall
der erste Treffer. Bei Mehrdeutigkeit wird nicht gerechnet, der Benutzer wählt aus der vorhandenen Trefferliste.

**Bleibt, wie es ist:** keine Vorschläge beim Tippen, höchstens eine Anfrage an den Ortsdienst je Ortsfeld, kein neues Design.

## Schritt 0: Was der echte Dienst liefert
20 Suchen am 2026-12-27 mit denselben Parametern wie im Programm, 100 Treffer. Testdaten:
`backend/tests/Fixtures/geocoding/pelias-2026-12-27.json` (Aufbau wie beim Dienst, direkt für `Http::fake`).

„Heute“ ist der erste Treffer nach der jetzigen Sortierung. „Neu“ ist das Ergebnis eines Wegwerf-Prototyps mit den Regeln unten. Die Lage der vier
Postleitzahlen 89075, 88400, 88487 und 89250 war darin von Hand angenommen.

| Eingabe | Treffer | Heute | Qualität | Neu |
|---|---|---|---|---|
| Ulm | 8 | Ulm, BW | gut; der Rest liegt in USA und Kanada | eindeutig |
| 89075 Ulm | 8 | Ulm, BW | mittel; auch Ulm in Hessen, Neu-Ulm, Landkreis | eindeutig, nur mit PLZ-Liste |
| Dresden | 8 | Dresden, SN | gut; der Rest liegt in USA | eindeutig |
| Neustadt | 8 | **Baia Mare, Rumänien** | **schlecht**; sechs deutsche Neustadt stehen dahinter | mehrdeutig, 6 zur Wahl |
| Wien | 7 | Wien, Österreich | gut | eindeutig |
| Ulm Hbf | 1 | Ulm Hauptbahnhof | sehr gut | eindeutig |
| Europa-Park Rust | 8 | **Europa-Park-Straße** | mittel; der Park selbst steht auf Platz 2 | eindeutig: Europa-Park |
| In der Wanne 47, 89075 Ulm | 2 | Nr. 47 | sehr gut; zweiter Treffer ist 47/1 | eindeutig |
| Otto Harzer Straße 2, 01156 Dresden-Cotta | 8 | Nr. 2 | sehr gut; dazu 2a, 2b, 21b und andere | eindeutig |
| Hauptstraße 5, 91522 Ansbach | 1 | Nr. 5 | sehr gut | eindeutig |
| Hauptstraße 999, 91522 Ansbach | 1 | **nur die Straße** | Hausnummer unbekannt, das wird heute nicht gesagt | mehrdeutig, 1 zur Wahl |
| Germanenstraße 4, 89250 Senden-Ay | 8 | nichts | unbrauchbar (Myanmar, Türkei, Peru); wird schon herausgefiltert | nicht gefunden |
| Mietingen | 1 | Mietingen, BW | gut | eindeutig |
| 88487 Mietingen | 1 | Mietingen, BW | gut | eindeutig |
| Laupheim | 1 | Laupheim, BW | gut | eindeutig |
| Sattendorf | 1 | Sattendorf, Kärnten | gut | eindeutig |
| Biberach | 5 | Biberach an der Riß | mittel; vier Orte in Deutschland | mehrdeutig, 4 zur Wahl |
| 88400 Biberach | 7 | Biberach an der Riß | mittel; vier weitere Biberach, ein Landkreis | eindeutig, nur mit PLZ-Liste |
| 89250 Senden | 8 | Senden, BY | mittel; auch Senden in NRW, sechsmal Indonesien | eindeutig, nur mit PLZ-Liste |
| Dresden-Cotta | 8 | **Dresden, Stadtmitte** | der Ortsteil geht verloren, das wird heute nicht gesagt | mehrdeutig |

**Was daraus folgt:**
1. **Orte haben beim Dienst keine Postleitzahl**, nur Adressen und manche Einrichtungen. „Passende PLZ entscheidet“ geht bei „89075 Ulm“ also
   nicht allein mit den Treffern (Entscheidung 1).
2. Die Sicherheit des Dienstes hilft nicht: „Baia Mare“ hat 1,0, das richtige Ulm bei „89075 Ulm“ nur 0,6.
3. Nur gleiche Namen zu vergleichen wäre falsch: „Biberach“ träfe das kleine Biberach im Ortenaukreis statt Biberach an der Riß. Namenszusätze
   müssen als derselbe Name gelten. Mein früherer Vorschlag im Angebotsdienst hatte diesen Fehler.
4. In der Liste stehen gleich lautende Treffer: „Biberach, BW, Deutschland“ dreimal bei „88400 Biberach“. So kann niemand wählen.

### Nachtrag: Schwerpunkt Deutschland, nur Europa (2026-12-27, weitere 10 Suchen)
Auf Rückfrage des Nutzers („Wieso werden Treffer in Deutschland nicht favorisiert?“). Die Anfrage schickt jetzt einen Schwerpunkt in der Mitte Deutschlands
(`focus.point`) und eine Liste europäischer Länder (`boundary.country`) mit. Es bleibt bei einer Anfrage je Ortsfeld.

| Eingabe | Vorher | Mit Schwerpunkt und Europa |
|---|---|---|
| Ulm | 1 deutscher Treffer, 7 aus USA und Kanada | Ulm, BW zuerst, dazu der Ortsteil Ulm in Greifenstein; keine USA |
| Neustadt | Baia Mare (Rumänien) zuerst, 6 deutsche | 7 deutsche zuerst, Wejherowo zuletzt |
| Rom | nicht abgefragt | Rom in Italien und Rom in Mecklenburg-Vorpommern: wird gefragt |
| Villach | nicht abgefragt | Villach, Kärnten |
| Wien, Europa-Park Rust, Hauptstraße 5 in Ansbach | richtig | unverändert richtig |

Der Schwerpunkt allein genügt nicht: Bei „Ulm“ blieben USA und Kanada. Testdaten: `pelias-europa-2026-12-27.json`. Ziele außerhalb der Länderliste
(`GEOCODE_AREA` in `OpenRouteService`), zum Beispiel in der Türkei, findet die Suche nicht mehr.

## Die Regeln (`PlaceMatcher`)
Es sind die fünf Regeln aus deinem Auftrag. Die Reihenfolge und die Grenzwerte sind mein Vorschlag.
1. **Aussortieren:** geraten (Sicherheit unter 0,5, wie heute), Landkreise, Stadtkreise, Bezirke, Regionen. „Kreisfreie Stadt …“ kommt dazu.
2. **Schreibweisen angleichen:** Groß/klein, Umlaute und ß, Bindestriche, „Str.“, „Hbf“, „a. d.“, „b.“.
3. **Name muss passen:** gleich, mit Ort dahinter („Europa-Park Rust“) oder mit Zusatz („Neustadt an der Weinstraße“, „Bad Neustadt“).
   „Neu-Ulm“ und „Ulmen“ sind nicht „Ulm“. Bei Adressen müssen Straße **und** Hausnummer stimmen, 2 ist nicht 2a.
4. **Ortsteile zulassen:** Bei einer Adresse darf der Ort einen Ortsteil tragen („Dresden-Cotta“ passt zu Dresden).
5. **Passende PLZ entscheidet:** Hat der Treffer eine PLZ, muss sie stimmen. Hat er keine, muss er höchstens 15 km von der Mitte des PLZ-Gebiets
   liegen. Eine vierstellige PLZ wird ohne genanntes Land gegen Österreich **und** die Schweiz geprüft, eine fünfstellige gegen Deutschland.
   Eine unbekannte PLZ entscheidet nichts.
6. **Deutschland bevorzugen:** Gibt es passende deutsche Treffer, fallen die anderen weg. Sonst gehen europäische vor. Ausnahme: Steht ein
   europäischer Ort beim Dienst ganz vorn, wird gefragt (zum Beispiel „Rom“, falls es auch ein deutsches Rom gibt; nicht abgefragt). Ein
   genanntes Land („AT“, „Österreich“) geht immer vor.
7. **Nahe Treffer zusammenfassen:** gleichnamige Orte bis 3 km, Adressen und Einrichtungen bis 300 m. Es gilt der erste. Völlig gleich benannte
   Treffer im selben Kreis gelten bis 15 km als ein Ort, denn auswählen könnte sie niemand.
8. **Stadt vor Ortsteil** (Nachtrag): Passt genau eine Stadt oder Gemeinde und sonst nur gleichnamige Ortsteile anderer Gemeinden, gilt die Stadt.
   „Ulm“ ist also nicht der Ortsteil in Greifenstein; den findet man mit „Ulm, Greifenstein“ oder der PLZ.

Bleibt genau einer: **eindeutig**. Bleiben mehrere, oder passt keiner genau: **mehrdeutig**, mit den Treffern zur Wahl. Bleibt nach Regel 1 nichts:
**nicht gefunden**. Der `PlaceMatcher` rechnet nur mit Treffern und ruft selbst keinen Dienst auf.

## Entscheidungen (getroffen am 2026-12-27)
**1. Woher kommt die Lage der Postleitzahlen?** Eine feste Liste im Programm (PLZ, Mitte des Gebiets) für Deutschland, Österreich und
die Schweiz aus GeoNames (`backend/resources/geo/postal-codes.php`, erzeugt mit `build.php` daneben). Sie kostet nie eine Anfrage. Die Lizenz ist
nachgelesen (readme der Daten, 2026-12-27): **CC BY 4.0**, die Quelle muss genannt werden, ein Link auf geonames.org genügt. Er steht in der Hilfe zur
Streckenplanung und in der Datei selbst. Umfang: 10.815 deutsche, 2.500 österreichische und 3.358 Schweizer Postleitzahlen.

**2. Ortsteil ohne Straße („Dresden-Cotta“).** Nachfragen. Der Dienst kennt hier nur Dresden, und der Bus stünde sonst in der Stadtmitte.

**3. Unbekannte Hausnummer.** Nachfragen, auch wenn nur die Straße zur Wahl steht. Ein Klick genügt, und niemand fährt unbemerkt zur
Straßenmitte.

**4. Auswahl von Hand.** Sie gilt **nur in dieser Planung** und wird wie bisher mit ihr gespeichert. Es gibt keine Tabelle und keine Schnittstelle dafür. Auch
der Browser merkt sich keine Auswahl, nur eindeutige Orte. Damit entfallen Löschen, Verfall und die Datenschutzfrage bei privaten Adressen.
Folge: Wer denselben mehrdeutigen Text in einer neuen Planung eingibt, wählt erneut.

Unverändert bleibt, dass jeder Suchtext an den Ortsdienst geht, auch eine private Adresse. Das ist als offener Punkt in `STRECKENPLANUNG.md` vermerkt.

**5. Betriebshof in den Einstellungen.** Er läuft über `PlaceResolver`, dort gibt es heute keine Trefferliste. Mit der neuen Regel ließe sich ein Betriebshof
mit unbekannter Hausnummer sonst nicht mehr speichern. Die Trefferliste aus dem Ortsfeld erscheint dort deshalb ebenfalls, aber nur bei
Mehrdeutigkeit. Die gewählte Lage gehört dann nur zu diesem Betriebshof. Vorhandene Betriebshöfe behalten ihren Ort.

## Umsetzung
**Backend**
- `app/Routing/GeocodeHit.php`: zusätzlich Art, Straße, Hausnummer, Gemeinde, Kreis und Sicherheit. Gleich lautende Treffer bekommen den Kreis
  dazu („Biberach (Ortenaukreis), BW“). Der Zwischenspeicher auf dem Server bekommt eine neue Version, jeder Text kostet danach einmal neu.
- `app/Services/PlaceMatcher.php` und `PlaceMatch.php` (Ergebnis), Liste der Postleitzahlen als Datei im Backend, keine Tabelle.
- `app/Services/PlaceFinder.php`: Suche und Regel, der eine Weg für alle. Streckenplanung, `PlaceResolver` und später der Angebotsdienst nutzen ihn.
- `GET /api/geocode` liefert zu den Treffern zusätzlich `match` (Stand, Ort, Treffer zur Wahl, Grund). **Es bleibt bei einer Anfrage.**
- `PlaceResolver::resolve()`: bekannte Adressen wie bisher aus `places`, neue über `PlaceFinder`. Mehrdeutig ergibt 422 mit den Treffern.
- Betriebshof speichern nimmt eine Auswahl an (`place_choice`: Suchtext und Lage). Der Server übernimmt sie nur, wenn seine eigene Suche diesen Treffer
  geliefert hat. Der Browser kann also keine beliebige Lage vorgeben.

**Frontend**
- `RouteService.locate()` meldet eindeutig, mehrdeutig (mit Treffern) oder nicht gefunden.
- **Browser-Speicher v3:** alte Einträge ohne Version und v2 werden gelöscht. Gemerkt werden nur noch eindeutige Orte, höchstens 7 Tage.
  Eine Wahl von Hand wird nicht gemerkt.
- `calculate()`: Ist ein Feld mehrdeutig, geht **keine Routenanfrage** hinaus. Eindeutige Felder bleiben gefüllt. Bei jedem mehrdeutigen Feld öffnet
  sich die Trefferliste mit den schon geladenen Treffern, der Cursor steht im ersten. Das gilt auch für „Anderer Ort“ beim Betriebshof.
- Meldung am Feld: „Mehrere Orte passen. Bitte wählen Sie den richtigen.“ Bei fehlender Hausnummer: „Die Hausnummer ist nicht bekannt.“
- Taste **Ort suchen**, Enter und Pfeiltasten bleiben gleich.

## Tests zuerst
- **`PlaceMatcherTest`** (Einheitstest): alle 20 Suchen aus den Testdaten mit dem Ergebnis aus der Tabelle. Dazu erfundene Fälle für nicht
  Abgefragtes: genanntes Land, „Rom“, unbekannte PLZ, falsche PLZ, zwei nahe Treffer.
- **Backend:** Antwort mit `match`; genau eine Anfrage je Text; Betriebshof mehrdeutig, mit Wahl und mit einer Lage, die nicht aus der Suche stammt.
- **Frontend:** v2 wird verworfen; eine Wahl von Hand wird nicht gemerkt; mehrdeutig rechnet nicht und öffnet die Liste ohne zweite Anfrage; nach der Wahl wird gerechnet.
- Vorhandene Tests, die den ersten Treffer erwarten, werden angepasst und im Abschluss einzeln genannt.

## Bau in Schritten
1. Trefferdaten, Postleitzahlen, `PlaceMatcher`.
2. `PlaceFinder`, Schnittstelle, `PlaceResolver`. Eine Migration ist nicht nötig.
3. Streckenplanung: `locate()`, Trefferliste, Browser-Speicher v3. Danach der Betriebshof.
4. Hilfe `strecken.md` (dort steht noch „nimmt die Berechnung den besten Treffer“), `STRECKENPLANUNG.md`, `FAHRPLAN.md`.

Jeder Schritt endet mit Tests, Schritt 3 auch mit dem Build. Browser-Prüfung nur auf Anweisung.

## Grenzen
- 20 Suchen sind eine Stichprobe. Die Grenzwerte 3 km und 300 m sind angenommen, nicht bewiesen. Die 15 km sind an der PLZ-Liste
  geprüft: In Deutschland liegen 99,4 % der Ortsnamen näher an der Mitte ihrer PLZ. Alle stehen als Konstanten an einer Stelle.
- Der Dienst liefert höchstens 8 Treffer. Gibt es mehr gleichnamige Orte, fehlen die übrigen in der Liste: Bei „Ulm“ kam das hessische Ulm nicht vor,
  erst bei „89075 Ulm“. Dann hilft eine genauere Eingabe.
- Kennt der Dienst eine Adresse gar nicht („Senden-Ay“), kann auch die neue Regel sie nicht finden.
