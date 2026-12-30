# Der Fahrtauftrag: wozu er da ist und was er enthalten muss

Stand 2026-12-27. **Vor jeder Änderung an Fahrtauftrag, Fahrerblatt, Plantafel, Rückerfassung oder Rechnung lesen.** Zusammengestellt aus den Angaben des
Auftraggebers: `../STRECKENPLANUNG.md`, `workflow-reisevorhaben.md` (Abschnitt 3 Ablauf, Abschnitt 4 Altlösung), `loesungskonzept-abrechnung.md` (2.2, 2.3), `../PLAN-ETAPPE-3.md`,
`../FAHRPLAN.md` (Zeiten, 2026-12-24) und seiner Rückmeldung vom 2026-12-27.

## Zweck
Der Fahrtauftrag ist der **Auftrag an den Fahrer**. Mit dem Blatt allein muss er fahren können: **Wann los? Wohin? Wann zurück? Wohin zurück?**
Danach ist dasselbe Blatt sein Erfassungsblatt, und aus dem, was er einträgt, entsteht die Rechnung.

**Prüffrage für jede Änderung:** Kann der Fahrer ohne Rückfrage im Büro fahren, und kann das Büro danach ohne Rückfrage beim Fahrer abrechnen?

## 1. Was der Fahrer vor der Fahrt braucht
Pflicht heißt: Die Dispo braucht die Angabe, um einteilen zu können (Abschnitt 6). Bus und Fahrer gehören nicht dazu, sie sind das Ergebnis der Dispo.

| Angabe | Pflicht | Im Programm am 2026-12-28 |
|---|---|---|
| Abfahrt am Betriebshof, Datum und Uhrzeit | ja | vorhanden, mit Name und Adresse des Betriebshofs (`depotText()`) |
| **Bereitstellungsort** (Abholort) | nein | vorhanden, aus der geplanten Strecke oder von Hand |
| Bereitstellung beim Kunden | nein | vorhanden |
| **Abfahrt beim Kunden** (Abreise), Datum und Uhrzeit | nein | vorhanden |
| **Ziel** | ja | vorhanden, aus der geplanten Strecke oder von Hand |
| Ankunft am Ziel | nein, meist geschätzt | vorhanden (`arrival_at`) |
| **Abfahrt zur Rückfahrt**, Datum und Uhrzeit | nein | vorhanden (`return_at`), von Hand |
| **Ankunft nach der Rückfahrt** am Ausstieg der Gäste | nein, meist geschätzt | vorhanden (`return_arrival_at`), aus dem Zeitplan oder von Hand |
| **Wohin zurück** (Ausstieg der Gäste) | nein; Vorgabe: Abholort | vorhanden (`return_place`) |
| Rückkehr zum Betriebshof | ja | vorhanden |
| Bus, Fahrer 1 (oder Fremdunternehmer) | nein, trägt die Dispo ein | vorhanden, Fahrer 2 freiwillig |
| Auftraggeber, Personenzahl | Auftraggeber kommt aus dem Auftrag | vorhanden |
| **Ansprechpartner mit Telefon** | nein | vorhanden, aus dem Kundenstamm oder von Hand (`contact()`) |
| Zu- und Ausstiege unterwegs, Hinweise für den Fahrer | nein | vorhanden |

Bei mehreren Strecken gelten die Angaben je Strecke. Hinfahrt und Rückfahrt als eigene Strecken haben je Abholort und Ziel, keine Rückfahrt darin.
Preise stehen nie auf dem Fahrerblatt.

## 2. Was der Fahrer unterwegs notiert und das Büro rückerfasst
**Pflicht (Vorgabe des Nutzers, 2026-12-29)** ist, was Rechnung und Auslandsanteil brauchen: km-Stand am Anfang und Ende jeder Strecke (nicht bei
Fremdunternehmern), Land und beide km-Stände je Grenze, Betrag bei Barzahlung und bei Kosten. Fehlt etwas davon ab dem letzten Fahrttag, ist das ein deutlicher
Fehler (Feld rot, Liste oben). Alles andere ist höchstens ein Hinweis. Einzige Stelle der Regel: `TripReportService::missingFields()`.

**Freiwillig nach der Zahlung (Entscheidung des Nutzers, 2026-12-29):** Wurde die Rechnung ohne Rückerfassung festgeschrieben und ist sie ganz bezahlt,
wird die Rückerfassung nicht mehr verlangt, bleibt aber möglich.

**Beim Festschreiben der Rechnung (Vorgabe des Nutzers, 2026-12-29):** Ist die Fahrt nicht rückerfasst, sagt eine Rückfrage, dass Leistungen von unterwegs nicht
berücksichtigt werden können. Ist sie rückerfasst und fehlt etwas davon in der Rechnung, bietet dieselbe Rückfrage an, es zu übernehmen. Ohne ausdrückliche
Entscheidung lehnt der Server ab (`TripBillingService::problems()`).

| Angabe | Wofür | Im Programm |
|---|---|---|
| Zeiten und km-Stand je Station: Betriebshof, Abholung, Ziel, Rückfahrt, Betriebshof | gefahrene Kilometer, Vergleich mit der Planung | vorhanden, Zeilen „Abfahrt Rückreise“ und „Ankunft Rückreise“ (nur wenn die Gäste zurückfahren, `guestsReturn()`) mit Ort und, wenn eingetragen, geplanter Zeit |
| Art der Teilstrecke: leer ab/zum Betriebshof, mit Gästen, leer während der Beförderung | Auslandsanteil, Preis | vorhanden |
| Grenzübertritte: Land, km-Stand Ein- und Ausfahrt, Quelle | Auslandsanteil (§ 3b UStG) | vorhanden |
| Personen tatsächlich | Kontrolle | vorhanden |
| Zusatzleistungen: Betrag, bar oder auf Rechnung | Rechnung, „bereits bar bezahlt“ | vorhanden |
| Kosten mit Art und Beleg (Maut, Parken, Fähre) | Weiterberechnung, später § 25 | vorhanden |

## 3. Was die Rechnung daraus nimmt
Gefahrene Kilometer je Strecke, Auslandsanteil, Zusatzleistungen, weiterberechnete Kosten, abzüglich Anzahlungen und Barzahlungen. Bei regelmäßigen Fahrten die
Fahrtenliste mit **Datum und Strecke**: Auch dafür braucht jede Fahrt Abholort und Ziel.

## 4. Die Streckenplanung ist die Quelle
Grundlagen: `workflow-reisevorhaben.md` Abschnitt 1 Nr. 7 und Abschnitt 3 C („Stationen und Zeiten kommen aus dem Schnappschuss“), `../STRECKENPLANUNG.md`.
Geplant wird **einmal**. Der Fahrtauftrag übernimmt die Strecke, der Disponent prüft und ergänzt nur, was die Planung nicht wissen kann.

`Streckenplanung → Strecke der Reise (eigene Kopie) → Angebot → Auftragsbestätigung (eingefroren) → Fahrtauftrag je Bus → Rückerfassung → Rechnung`

| Aus der Streckenplanung | Wird im Fahrtauftrag | Stand 2026-12-27 |
|---|---|---|
| Betriebshof, Anfahrt ja/nein | Abfahrt am Betriebshof: wo | Name nur in den Teilstrecken auf dem Blatt |
| Abfahrt | wann los | wird vorgeschlagen |
| Von | Abholort | kommt an, steht nur in der Halteliste auf dem Blatt |
| Über, mit Aufenthalt und „Fahrer frei“ | Zwischenhalte | kommt an, nur auf dem Blatt |
| Nach | **Ziel** | kommt an, steht nur in der Halteliste auf dem Blatt |
| „Rückfahrt zum Start“ | wohin zurück | auf dem Blatt nur „Danach zurück zum Start“ |
| **Zeitplan** (Fahrt, Pausen, Halte, Ruhezeiten) | Ankunft am Ziel, Abfahrt zur Rückfahrt, Ankunft der Gäste, Rückkehr | als Vorschlag: Bereitstellung, Abfahrt beim Kunden, Ankunft am Ziel (geschätzt), Abfahrt zur Rückfahrt (nur mit geplantem Aufenthalt am Ziel) und Rückkehr |
| Kilometer mit Gästen und leer, Teilstrecken | geplante Kilometer für Blatt und Rückerfassung | kommt an |

Gebaut am 2026-12-28: Der Zeitplan wird nicht mitgespeichert, sondern aus den gespeicherten Teilstrecken und Aufenthalten mit denselben Regeln nachgerechnet
(`TripFrame::times()`, `DrivingTimePlanner`), ohne neue Anfrage beim Routendienst. Ergibt das nicht dieselbe Gesamtdauer wie die Planung, gibt es keinen Vorschlag.



**Änderungen:** Uhrzeiten, Bus, Fahrer, Ansprechpartner, Zu- und Ausstiege und Hinweise direkt im Fahrtauftrag. Alles Vereinbarte (Orte, Reisetag, Busse, Preis, Strecke) nur mit „Stornieren und neu“: Es entstehen neue Fahrtaufträge, die alten bleiben als storniert stehen.

**Preis von Hand, Strecke später geplant:** Jede Angabe gilt an genau einer Stelle: Preis und Reisetage im Beleg, Weg, Kilometer und Fahrzeit in der Strecke, Uhrzeiten, Bus und
Fahrer im Fahrtauftrag. Die Strecke geht beim Speichern direkt in den Fahrtauftrag und überschreibt nichts. Abweichungen zeigt der Abgleich (`RouteComparison`): Rückfahrt nicht
geplant, Zeit zu knapp. Mehr Zeit als nötig ist kein Widerspruch, die berechnete Zeit steht nur am Feld. Er steht auf der Reise, am Feld im Fahrtauftrag und im nächsten Schritt. Rückerfasste und abgerechnete Aufträge bleiben unverändert.

**Fahrten ohne geplante Strecke** (Angebot von Hand, eigene Kilometerangaben, regelmäßige Fahrten): Dort gibt es nichts zu übernehmen, und das Programm fragt die Orte
nirgends ab. So entstand „Schulexkursion“ ohne Ziel, und trotzdem stand da „Alles geplant“. Künftig:
- Abholort und Ziel werden schon im Angebot von Hand und bei der Serie abgefragt.
- Fehlt das Ziel im Fahrtauftrag, bleibt er „Zu planen“. Man trägt es dort ein oder plant die Strecke nach, ohne dass sich Beleg und Preis ändern.

**„Neue Fahrt“ (2026-12-29):** Der eine Einstieg für eine einzelne Fahrt (`NewTripService`, `/fahrtauftraege/neu`). Fragt Kunde, Abholort, Ziel, Tage, Anzahl Busse und Preis ab.
Nach einer Zusage entstehen festgeschriebene Auftragsbestätigung und je Bus ein Fahrtauftrag, sonst ein Angebot. Uhrzeiten, Bus und Fahrer gehören in den Fahrtauftrag.
Kommt später eine
weitere Strecke mit Fahrzeugtyp dazu, fährt sie derselbe Bus: Bus 1 ohne Typ wird zum ersten Bus mit Typ (`TripOrderBuilder::nameBuses()`), es entstehen keine doppelten Aufträge.
Liegt die Heimfahrt der Gäste dann nach der letzten Strecke, nennt der Fahrtauftrag sie (`TripOrder::homewardText()`).
Angebot und Auftrag ohne Preis lassen sich nicht festschreiben. „Neuer Beleg“ heißt „Rechnung ohne Fahrt“ und legt nur noch solche an.

## 5. Anordnung der Termine
**Vorgabe des Auftraggebers (2026-12-27, Bild der Seite „Regelmäßige Fahrten anlegen“, Abschnitt „Termine“):** Erst **Von** und **Bis** als Datum, darunter in **einer
Zeile** nur die Uhrzeiten: Abfahrt Betriebshof, Bereitstellung beim Kunden, Abfahrt beim Kunden, Rückkehr Betriebshof. Das Datum steht also nicht an jeder Uhrzeit.
Vorlage im Code: `frontend/src/app/pages/trip-orders/regular-trips.component.html`.

Umsetzung im Fahrtauftrag (gebaut):
- Je Strecke Von und Bis, darunter die Uhrzeiten. Hinfahrt und Abfahrt gelten am Von-Tag, Rückfahrt und Rückkehr am Bis-Tag.
- Bei einer Fahrt über Mitternacht gilt wie bei der Vorlage: Eine Uhrzeit, die früher liegt als die vorherige, ist am nächsten Tag.
- Abholort, Ziel und „wohin zurück“ stehen bei den Terminen. Die Seite „Regelmäßige Fahrten anlegen“ hat Bereitstellungsort und Ziel ebenfalls.
- Das ersetzt die Anordnung mit Datum und Uhrzeit je Zeitpunkt (2 × 2), die seit dem 2026-12-27 auf der Seite steht.

## 6. Pflicht sind nur die Eckdaten für die Dispo
**Vorgabe des Auftraggebers (2026-12-27):** Abreise und Rückkehr sind Pflicht, mit Datum und Uhrzeit. Weitere Pflichtzeiten ausdrücklich nicht („das ist zu viel“).

- **Eckdaten, Pflicht im Fahrtauftrag:** Abfahrt Betriebshof und Rückkehr Betriebshof, je mit Datum und Uhrzeit, und das Ziel. Damit kann die Dispo arbeiten.
- **Einteilung, nie Pflichtfeld:** Bus und Fahrer 1 (oder Fremdunternehmer) stehen am Anfang oft noch nicht fest. Sie einzuteilen **ist die Aufgabe der Dispo**. Ein Auftrag ohne
  Bus und Fahrer ist kein Fehler, sondern Arbeit, die ansteht: Er ist „Zu planen“ und steht so in der Liste und auf der Plantafel. Mit Eckdaten und Einteilung ist er „Geplant“.
  Erst beim Ausgeben muss der Fahrer feststehen, denn an ihn geht das Blatt.
- Hinweise unterscheiden beides: „Noch einzutragen“ (Eckdaten) und „Noch zu disponieren“ (Bus, Fahrer). Speichern geht immer.
- **Freiwillig:** Bereitstellung, Abfahrt beim Kunden, Ankunft am Ziel, Abfahrt zur Rückfahrt, Abholort, „wohin zurück“, Ansprechpartner. Sie werden aus der geplanten Strecke
  vorgeschlagen, wo es geht, und stehen auf dem Fahrerblatt, wenn sie ausgefüllt sind. Fehlen sie, sperrt nichts.
- **Angebot und Auftragsbestätigung:** Abreise und Rückkehr mit Datum (gebaut). Keine Uhrzeiten, die gehören in den Fahrtauftrag.
- **Regelmäßige Fahrten:** Abfahrt und Rückkehr Betriebshof (heute schon Pflicht) und das Ziel.

## 7. Stand des Umbaus
**Schritt 1 gebaut (2026-12-27), im Browser noch nicht geprüft:** Ziel je Strecke (`trip_order_legs.destination`; leer: letzter Halt der geplanten Strecke, `TripOrderLeg::destinationText()`), Ziel und
Termine oben auf Seite und Fahrerblatt (Anordnung nach Abschnitt 5, Umrechnung in `leg-times.ts`), „Noch einzutragen“ und „Noch zu disponieren“ getrennt, ohne Ziel kein „Geplant“, Ziel als Pflicht bei
regelmäßigen Fahrten.
**Dazu (2026-12-28):** Bereitstellungsort (`pickup_place`, freiwillig; leer: erster Halt der geplanten Strecke, `pickupText()`), Taste „Disponieren“ und daneben „Auf der Plantafel disponieren“.
**Dazu (2026-12-28):** Betriebshof, Abfahrt zur Rückfahrt, Ausstieg nach der Rückfahrt, Ansprechpartner mit Telefon, alles freiwillig. Vorschläge werden nicht abgeschrieben, gespeichert wird nur, was von Hand geändert ist.
**Dazu (2026-12-28):** Zeitplan als Vorschlag, bei neuer Planung ziehen unveränderte Zeiten mit (`TripFrame::follow()`). Bereitstellungsort und Ziel im Angebot von Hand (`journey_sections.pickup_place`, `destination`), Rückkehrdatum Pflicht in Angebot und Auftragsbestätigung, Rückfahrt bei regelmäßigen Fahrten, Ziel in Liste und Plantafel.
**Dazu (2026-12-28):** Ankunft am Ziel (`arrival_at`, freiwillig, meist geschätzt: „ca.“ auf dem Blatt; nur wenn der Einsatz danach weitergeht, `hasArrival()`, sonst ist sie `ends_at`). Strecken ohne Route tragen Von und Nach aus der Streckenplanung (`journey_sections.pickup_place`, `destination`) in den Fahrtauftrag.
**Dazu (2026-12-28):** Abgleich zwischen Beleg, Strecke und Fahrtauftrag, Hin- und Rückfahrt als eine Strecke mit bis zu 30 Tagen Aufenthalt, `journey_sections.one_way` für bewusst nur hin.
