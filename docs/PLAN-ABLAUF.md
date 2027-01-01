# Umbauplan: verbindlicher Ablauf der Fahrten

Stand 2026-12-30. **Freigegeben am 2026-12-30.** Fertige Schritte sind in Abschnitt 3 gekennzeichnet. Fachliche Vorgabe: `fachlich/ablauf-fahrten.md` (Regeln und 18 Abweichungen, unten als „Nr.“ genannt).
Ersetzt aus `PLAN-FAHRTAUFTRAG.md`: „ein Auftrag je Bus und Reise“, „Strecken abtrennen“ und „Auftrag ändern“.

## 1. Vorgehen
- **Je Schritt läuft eine Fahrtart ganz durch**, vom Anlegen bis zur bezahlten Rechnung. Erst wenn sie besteht, folgt die nächste.
- Zu jedem Schritt gehören ein fester Test über den ganzen Weg und eine Prüfung im Browser. Danach folgt die Freigabe durch den Nutzer.
- Was eine Fahrtart noch nicht kann, wird in der Oberfläche nicht angeboten. Es gibt keine halben Wege.
- Keine Rücksicht auf Altbestände: Alle Daten sind Demodaten.
- **Erst ergänzen, dann ersetzen (geändert 2026-12-30 beim Bauen):** Die neuen Regeln gelten für jede neu angelegte Fahrt (`journey_sections.pricing`). Das alte Gerüst entfällt erst in Schritt 4 und 6, wenn Strecke und Reise umgestellt sind. So bleiben die vorhandenen Tests gültig, und die Testfahrten werden erst dann gelöscht.

## 2. Neues Grundgerüst

```
Vorgang (journeys)          einzelne Fahrt oder Reise, Kunde, Belege, Anzahlung
  └─ Fahrt                  Hin und zurück, nur hin, nur zurück, vor Ort
       │                    Festpreis oder Strecke, Preis, Tage, Abholort, Ziel, Ausland
       └─ Fahrtauftrag      genau ein Bus („Bus 1“): Fahrzeugtyp, geplante Strecke, Zeiten, Fahrer, Rückerfassung
```

| Heute | Künftig |
|---|---|
| `journey_sections`: Strecke, Kalkulation und Buszahl für alle Busse | Fahrt mit Preisart und Preis, ohne Strecke |
| `journey_section_vehicles`: Typ und Anzahl | entfällt, die Zahl der Busse ist die Zahl der Fahrtaufträge |
| `trip_orders` mit mehreren `trip_order_legs` | ein Fahrtauftrag, eine Strecke; Strecke und Zeiten stehen am Fahrtauftrag, `trip_order_legs` entfällt |
| `documents.price_mode` für den ganzen Beleg | Preisart an der Fahrt, der Beleg zeigt sie nur |
| `document_lines` zeigt auf Strecke und Fahrzeugtyp | zeigt auf Fahrt, bei Strecke zusätzlich auf den Fahrtauftrag |
| `TripOrderBuilder` leitet Aufträge aus Strecken ab und ordnet Busse zu | entfällt, Fahrtaufträge entstehen beim Planen |

Vorläufige Fahrtaufträge (vor der Zusage) erscheinen weder in der Liste der Fahrtaufträge noch auf der Plantafel.

## 3. Schritte

### Schritt 0: Stand sichern (fertig 2026-12-30)
- Die Änderungen vom 2026-12-30 festschreiben (Commit), neuer Branch `ablauf-neu`.

### Schritt 1: Einzelne Fahrt mit Festpreis, wiederkehrende Fahrten (fertig 2026-12-30)
- Migration ergänzt die Fahrt um Preisart, Hin und zurück, Ausland. Noch wird nichts gelöscht.
- „Neue Fahrt“: Festpreis oder Strecke (Strecke noch ausgeblendet), Hin und zurück oder nur hin, Fahrzeugtyp und Anzahl, Ausland ja/nein. (Nr. 6, 7, 9)
- Angebot, Auftrag, Fahrtaufträge, Rückerfassung, Rechnung. Im Inland geht die Rechnung ohne Rückerfassung, bei Ausland nicht. (Nr. 8)
- Im Fahrtauftrag sind Abholort, Ziel und Reisetag fest, Uhrzeiten frei. (Nr. 10)
- Wiederkehrende Fahrten laufen auf dem neuen Gerüst wie bisher.
- „Neue Reise planen“ und „Angebot erstellen“ in der Streckenplanung sind bis Schritt 3 und 4 ausgeblendet.
- **Fertig, wenn:** ein Bus, mehrere Busse, Mehrtagesfahrt, Auslandsfahrt und Serie mit gestrichenem Termin bis zur bezahlten Rechnung laufen.
- **Beim Bauen dazugekommen:** Fahrt ins Ausland verlangt in der Rückerfassung auch den km-Stand beim Ein- und Ausstieg der Gäste. Fehlte ein Stand dazwischen, zählten vorher alle leeren Kilometer mit, und der Auslandsanteil war falsch.
- **Übergang:** Die ausgeblendeten Einstiege stehen in `frontend/src/app/core/rebuild.ts`.

### Schritt 2: Nach der Zusage (fertig 2026-12-30)
- Sperre im Server: Nach der Zusage ändert sich nichts mehr an Fahrt, Bussen, Tagen und Preis. (Nr. 1)
- Taste „Stornieren und neu“ mit Grund, „Auftrag ändern“ entfällt. (Nr. 2, 3)
- Der **Vorgang bleibt derselbe**, nur Auftrag und Fahrtaufträge werden storniert. Die Anzahlung hängt schon heute am Vorgang (`AdvanceService`) und wird deshalb in der neuen Rechnung einmal abgezogen.
- **Fertig, wenn:** Storno und neu ohne Anzahlung, mit bezahlter und mit offener Anzahlung zur richtigen Rechnung führt und nach Rückerfassung oder Rechnung gesperrt ist.

### Schritt 3: Einzelne Fahrt nach Strecke (gebaut 2026-12-30, Abnahme durch den Nutzer offen)
- Die Streckenplanung plant für einen Fahrtauftrag. „Auf weiteren Bus kopieren“ übernimmt die Strecke ohne neue Anfrage beim Kartendienst.
- Der Preis im Auftrag ist vorläufig. Die Rechnung rechnet je Bus mit gefahrenen Kilometern, Rückerfassung ist Pflicht. (Nr. 4, 5, 8, 11)
- Fremdunternehmer ohne km-Stand: Das Büro trägt die Kilometer ein, bevor die Rechnung geht.
- **Fertig, wenn:** ein Bus, zwei Busse mit kopierter und danach geänderter Strecke und eine Auslandsfahrt richtig abgerechnet werden. Test: `RouteTripTest`.
- **Beim Bauen entschieden:** Bis zur Zusage ist die Strecke eines Busses eine `journey_section` mit `bus_no`, kein vorläufiger Fahrtauftrag. Mit der Zusage entsteht daraus genau ein Fahrtauftrag. Der Umbau der Tabellen (Abschnitt 2) folgt in Schritt 4, dort wird die Reise umgestellt.
- Nur Kilometer und Ausgleich auf den Mindestpreis folgen den gefahrenen Kilometern. Fahrerzeit, Tagespauschale und Zuschläge bleiben wie im Auftrag.
- Kilometer eines Fremdunternehmers: `trip_orders.driven_km`, km-Stände gehen vor.

### Schritt 4: Reise (fertig 2026-12-31)
- Fahrten sammeln, bis zur Zusage frei änderbar, ein Auftrag und eine Rechnung. (Nr. 12)
- Hin- und Rückfahrt zusammen geplant ist ein Fahrtauftrag, getrennt geplant sind es zwei.
- Fahrt vor Ort: immer ein eigener Fahrtauftrag mit „Abfahrt vor Ort“ und „Rückkehr vor Ort“. (Nr. 18)
- Ausflug mit demselben Bus: ohne eigene Kilometer und ohne eigene Position. Seine geplanten Kilometer stehen im Angebot bei der Hin- und Rückfahrt.
- **Fertig, wenn:** die Fälle „Ausflug mit demselben Bus“, „mit anderem Bus“, „Hin- und Rückfahrt getrennt“ und „Festpreis und Strecke gemischt“ stimmen.
- **Beim Bauen entschieden:** Eine Fahrt der Reise sind eine oder mehrere `journey_sections` mit derselben `ride_id` (nach Strecke eine je Bus, mit Festpreis eine für alle). Die alten Tabellen (`journey_section_vehicles`, `trip_order_legs`, `documents.price_mode`) und der `TripOrderBuilder` bleiben bis Schritt 6 stehen, jeder Fahrtauftrag hat darin genau eine Strecke.
- Ausflug mit demselben Bus: `trip_orders.instruction_only`, erfasst wird im Auftrag der Hin- und Rückfahrt.
- Ein Bus, der am Tag des Ausflugs nicht am Reiseziel steht (`JourneySection::stays`), fährt keinen Ausflug vor Ort: `RideService::way` macht daraus „Hin und zurück“ ab Betriebshof.
- „Strecken abtrennen“ und „Wieder zusammenlegen“ sind schon entfernt, `rebuild.ts` ebenso.

### Schritt 5: Disposition (in kleinen Teilen, neu geplant 2026-12-31)
Jeder Teil wird einzeln gebaut, vom Nutzer getestet und erst dann festgeschrieben. Die Darstellung der Plantafel bleibt, wie sie ist; einzige Ausnahme ist der schraffierte Balken für gesperrte Busse (nach Skizze freigegeben 2026-12-31).
- **Teil 2: Bus sperren** für einen Zeitraum, zum Beispiel für die Werkstatt, nach dem Muster der Abwesenheit eines Fahrers. Hinweis in Auswahl, Fahrtauftrag und Plantafel, keine Sperre beim Ausgeben. (Nr. 17) Fertig 2026-12-31.
- **Teil 4: Ausflug prüfen:** nach der Ankunft am Ziel, vor der Abfahrt zur Rückfahrt, keine zwei Ausflüge zugleich. (Nr. 15)
- **Teil 6: Der Bus bleibt am Ziel** (neu gefasst mit dem Nutzer, 2027-01-01), in kleinen Schritten, nach jedem testet der Nutzer:
  1. **Alles oder nichts:** Alle Fahrten eines Einsatzes haben immer denselben Bus und dieselben Fahrer, ein Wechsel gilt für alle (`SameBusTrips`). Kein Häkchen, kein Fenster mit Auswahl. Frei ist nur, wer bei allen Fahrten frei ist. Fertig 2027-01-01.
  2. **Tage dazwischen:** Bus und Fahrer gelten auch an den Tagen zwischen den Fahrten als belegt (`TripOrder::$waitsFor`, gesetzt von `TripAvailability::link`), die Plantafel zeigt sie gestreift („unterwegs“). Ersetzt den gestrichenen Teil 3. Fertig 2027-01-01.
  3. **Uhrzeiten des Ausflugs** (Teil 4): Hinweis an beiden Fahrten (`SameBusTrips::timeClash`), auf der Plantafel rot, keine Sperre. Der Hinweis am Anfang der Zeile führt zu Tag und Fahrt. Fertig 2027-01-01.
  - Bewusst weggelassen: Ausfall des Busses unterwegs, Fahrerwechsel am Ziel. Ein gewollt anderer Bus wird in der Reise als weiterer Bus geplant.
- **Teil 7 „gemeinsam drucken“ entfällt** (Entscheidung des Nutzers, 2026-12-31). Reihenfolge: Teil 6, dann Teil 4.
- **Nicht umsetzen (Entscheidung des Nutzers, 2026-12-31):** Teil 1 „Ausgeben sperren“ (Nr. 14), Teil 3 „Bus bleibt am Ziel“ (Nr. 13, siehe aber Teil 6, Schritt 2), Teil 5 „Ruhezeit“ (Nr. 16).
- **Fertig, wenn:** Plantafel, Auswahlliste und Fahrtauftrag bei jedem Fall aus Schritt 1 bis 4 dasselbe sagen. Abgenommen mit komplettem Testlauf 2027-01-01, Vergleich: `WholeBusTest::test_plantafel_auswahl_liste_und_fahrtauftrag_sagen_dasselbe`.

### Schritt 6: Aufräumen und Abnahme
- **Fertig 2027-01-01:** Alle Fälle durchgespielt bis zur bezahlten Rechnung, Ausdrucke angesehen, alle Tests bestanden (952 Backend, 449 Oberfläche).
- Reste des alten Ablaufs entfernen, darunter die alten Tabellen und die Zuordnung der Busse vom 2026-12-30.
- Hilfe, `fahrtauftrag.md`, `workflow-reisevorhaben.md`, Demodaten und Verkaufsargumente anpassen.
- Alle Fälle aus `fachlich/ablauf-fahrten.md` Abschnitt 9 im Browser durchspielen, alle Ausdrucke ansehen, alle Tests ausführen.
- **Entfernt (2027-01-01):** `journey_section_vehicles` (die Busse stehen nur noch in `journey_sections.buses`), „Weitere Strecke“ und `POST /journeys/{id}/sections`, mehrere Fahrzeugtypen je Strecke, der Abgleich „Rückfahrt fehlt“, das nachträgliche Mitziehen der Zeiten, die Wahl der Preisart im Beleg.
- **Bleibt bewusst:** `trip_order_legs` trägt Zeiten, Orte und km-Stände des Fahrtauftrags, immer genau eine Zeile je Auftrag. Zusammenlegen brächte niemandem sichtbaren Nutzen und beträfe über 60 Dateien. `documents.price_mode` ist nur noch der am Beleg festgehaltene Stand, abgeleitet aus den Fahrten, nicht einstellbar. `TripOrderBuilder` bleibt als die eine Stelle, die aus der Zusage die Fahrtaufträge macht.

## 4. Vor dem Start zu entscheiden
1. **Vorhandene Testfahrten löschen:** Schritt 4 ersetzt die Tabellen. (Freigegeben am 2026-12-30.) Betroffen sind die Fahrten in der Testfirma, in `dev` und `firma2` gibt es keine. Kunden, Fahrzeuge, Fahrer und Einstellungen bleiben.
2. **Bus in der Werkstatt (Nr. 17):** Ja, kommt in Schritt 5 (entschieden 2026-12-31).

## 5. Risiken
- **Größter Schritt ist Schritt 1**, weil Belege, Rückerfassung, Plantafel und Ausdruck am heutigen Gerüst hängen. Deshalb beginnt er mit der einfachsten Fahrtart.
- **Bis Schritt 4 ist der Branch nicht vollständig nutzbar.** Der heutige Stand bleibt auf `neue-fahrt` erhalten.
- **Steuer:** Auslandsanteil und Abzug der Anzahlung behalten ihre Rechenweise. Die vorhandenen Tests dazu werden übernommen, nicht neu erfunden.
