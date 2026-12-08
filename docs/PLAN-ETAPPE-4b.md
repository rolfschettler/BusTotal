# Plan Etappe 4b: Gefahrene Werte aus der Rückerfassung in die Rechnung

Stand 2026-12-08, **gebaut und im Browser geprüft**. Entschieden: Festpreis wählbar (statt Empfehlung 1 und 2), Punkte 3 bis 7 wie empfohlen.
Abweichungen vom Plan: „Ohne Fahrtwerte abrechnen“ ist eine Angabe beim Festschreiben mit Protokolleintrag, kein Feld am Beleg; diese
Fahrtaufträge bleiben erfassbar. Die Vorgangsliste blieb unverändert. Übernommene Kilometer werden nicht erneut angeboten.
Eine Rechnung umfasst nur die Fahrtaufträge der Strecken ihres Auftrags.
Grundlagen: `PLAN-ETAPPE-4a.md`, `PLAN-ETAPPE-3.md`, `FAHRPLAN.md` (Phase 6, Pflichtpunkte),
`fachlich/workflow-reisevorhaben.md` (Abschnitt G), `fachlich/loesungskonzept-abrechnung.md`.

## Ziel
Die eine Rechnung des Auftrags (4a) bekommt dazu, was unterwegs angefallen ist. Nichts wird doppelt und nichts vergessen.

## Ablauf
```
Auftragsbestätigung ── Fahrtauftrag(e) ── Rückerfassung „erledigt“
        │                                        │
        └── „Rechnung erstellen“ ── Entwurf: Auftragspositionen
                                     + Kasten „Aus der Fahrt“ (Vorschläge, je Taste „Übernehmen“)
                                     − Anzahlungen
                                   ── Festschreiben ── Fahrtaufträge gelten als abgerechnet
```
Eine Auftragsbestätigung ohne Reise hat keine Fahrtaufträge; dort ändert sich nichts.

## Was heute schon da ist
- Rückerfassung: Zeiten und km-Stände, Grenzen, Zusatzleistungen (Betrag **brutto**, bar oder auf Rechnung, Menge als freier Text),
  Kosten (Art, Betrag brutto, „dem Kunden berechnen“, Reisevorleistung).
- Fahrtauftrag: `billing_status` (offen, abgerechnet) und „Nur Sammelrechnung“; nach „abgerechnet“ ist die Rückerfassung gesperrt.
- Preise je Fahrzeugtyp; Positionen kennen Strecke und Fahrzeugtyp.
- Es fehlt: Verweis Fahrtauftrag → Rechnung, Verweis Position → Herkunft, Übernahme, Quittung für Barzahlungen.
- Die Wahl Festpreis oder nach Kilometern gibt es noch nicht; Belege nennen heute einen festen Preis.

## Feste Regeln
- Vorschläge ändern nie von selbst etwas. Übernommene Positionen sind im Entwurf frei änderbar und löschbar.
- Jede übernommene Position merkt sich ihre Herkunft; dasselbe wird nicht zweimal angeboten.
- Festschreiben setzt alle Fahrtaufträge des Auftrags auf „abgerechnet mit Rechnung X“, der Storno setzt sie auf „offen“ zurück.
- Fahrtaufträge mit „Nur Sammelrechnung“ bleiben außen vor (4d). Abgesagte zählen nicht.
- Alle Anzahlungen der Reise werden gefunden und abgezogen (Pflichtpunkt).

## Entscheidungen
1. und 2. **Festpreis oder nach Kilometern** (Vorgabe des Nutzers): Schon im Angebot wird festgelegt, ob der kalkulierte Preis ein
   Festpreis ist. Die Wahl geht in Auftragsbestätigung und Rechnung mit, ist im Entwurf änderbar und steht auf Angebot und
   Auftragsbestätigung. Vorbelegt und für alle vorhandenen Belege: Festpreis.
   - **Festpreis:** Der Auftragspreis gilt, keine Mehr- oder Minderkilometer.
   - **Nach Kilometern:** Die Rechnung schlägt vor, die Menge der Position „Fahrstrecke“ durch die gefahrenen Kilometer zu ersetzen.
     Der vereinbarte km-Preis bleibt; Leerfahrten (aus den Teilstrecken der Rückerfassung, sonst wie geplant) zählen mit dem
     Prozentsatz der Preise. Bei mehreren Bussen zählt die Summe je Strecke und Fahrzeugtyp. Tagespauschale, Fahrerzeit,
     Mindestpreis-Ausgleich und Zuschläge bleiben wie im Auftrag. Ohne Position „Fahrstrecke“ nur ein Hinweis.
   - Das gilt **in beide Richtungen** (entschieden): Wer weniger fährt, wird weniger berechnet.
   Zusatzleistungen und weiterberechnete Kosten (3 bis 5) kommen in beiden Fällen dazu.
3. **Zusatzleistungen „auf Rechnung“:** je eine Position. Netto aus dem erfassten Bruttobetrag und Steuersatz, Menge 1, die erfasste
   Menge steht im Text. Fehlt der Betrag, trägt man den Preis beim Übernehmen ein.
4. **Bar bezahlte Zusatzleistungen:** erscheinen als Position und werden beim Festschreiben als Barzahlung gebucht
   („bereits bar bezahlt“). Die Quittung für unterwegs ist nicht Teil von 4b.
5. **Kosten „dem Kunden berechnen“:** je eine Position. Vorbelegt so, dass der Kunde brutto genau den Betrag des Belegs zahlt, mit dem
   Steuersatz der Fahrt; änderbar. Reisevorleistungen werden angezeigt, mit Hinweis auf Etappe 5 (§ 25).
6. **Fahrt noch nicht erfasst:** Entwurf jederzeit möglich. Festschreiben erst, wenn alle Fahrtaufträge erledigt sind. Wege per Taste:
   „Fahrt erfassen“ oder „Ohne Fahrtwerte abrechnen“ (zum Beispiel Rechnung vor der Fahrt).
7. **Auslandsfahrten:** 4b zeigt den Hinweis, rechnet den Auslandsanteil aber noch nicht (4c). Bis dahin trägt die Rechnung die volle
   inländische Steuer; solche Rechnungen vor 4c nicht an echte Kunden geben.

## Nicht in 4b
Sammelrechnung, Werksverkehr ohne Auftrag (4d), Teilrechnung einzelner Strecken, Auslandsanteil (4c), § 25 (Etappe 5), Quittung,
Fahrer-Portal.

## Für den Steuerberater
Bar bezahlte Zusatzleistung auf der Schlussrechnung (mit und ohne Quittung, § 14c UStG); Steuersatz weiterberechneter Kosten.

## Bau in Schritten
1. **Festpreis-Wahl:** Feld an Angebot, Auftragsbestätigung und Rechnung, Satz im PDF; Migration.
2. **Datenmodell:** Rechnung am Fahrtauftrag, Herkunft an der Position, „Ohne Fahrtwerte abrechnen“ am Beleg; Migration.
3. **Vorschläge berechnen** (Server): gefahrene Kilometer, Zusatzleistungen, Kosten. Tests zuerst.
4. **Übernehmen** in den Entwurf, auch einzeln wieder entfernen; kein doppeltes Anbieten.
5. **Festschreiben und Storno:** Sperre, solange nicht erfasst; Abrechnungsstatus setzen und zurücknehmen; Barzahlung buchen;
   PDF und E-Rechnung prüfen.
6. **Oberfläche:** Kasten „Aus der Fahrt“ im Rechnungsentwurf, nächster Schritt, Vorgangsliste, Hinweis am Fahrtauftrag
   „abgerechnet mit …“.
7. **Hilfe**, Beispielrechnungen, `FAHRPLAN.md`.

Jeder Schritt endet mit Tests und Build. Browser-Prüfung nur auf Anweisung.
