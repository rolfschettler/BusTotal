# Plan Etappe 4a: Rechnung aus der Auftragsbestätigung mit Anzahlungsabzug

Stand 2026-12-08, **gebaut** (Annahmen am 2026-12-08 vom Nutzer bestätigt, Annahme 1 mit Häkchen). Im Browser geprüft (2026-12-08);
Beispielrechnungen für den Steuerberater: `fachlich/anzahlung-beispiele.md`. Eine Migration war nicht nötig: „erledigt“ und die Sperre
ergeben sich aus den Abzügen der gültigen Rechnung. Grundlagen: Pflichtpunkte in `FAHRPLAN.md` (Phase 6),
`fachlich/workflow-reisevorhaben.md` (Abschnitte 3 und 8).

## Teile von Etappe 4
**4a** Rechnung aus der Auftragsbestätigung, Anzahlungsabzug · **4b** Rechnung aus Fahrtaufträgen · **4c** Auslandsanteil · **4d** Sammelrechnung.

## Ablauf
```
Auftragsbestätigung ──(freiwillig)── Anzahlungsrechnung ── Zahlung(en)
        │                                                     │
        └── „Rechnung erstellen“ ── Entwurf: zieht ab, was eingegangen ist ── Festschreiben
```

## Mit dem Nutzer geklärt
- Abgezogen wird nur, was **tatsächlich eingegangen** ist (Zahlungen minus Rückzahlungen).
- Die Rechnung lässt sich erst festschreiben, wenn die Anzahlung **geklärt** ist (bezahlt oder storniert).

## Regeln für die Anzahlung beim Festschreiben der Rechnung
| Stand der Anzahlung | Folge |
|---|---|
| voll bezahlt | wird abgezogen |
| nichts bezahlt | **Sperre.** Weg: Zahlung buchen oder Anzahlung stornieren |
| teilweise bezahlt | **Sperre.** Wege: Rest buchen, oder in der Rechnung ausdrücklich „Nur den bezahlten Betrag abziehen“ (Annahme 1) |
| storniert | zählt nie |
| Entwurf | **Sperre.** Weg: festschreiben oder löschen |

Nach dem Festschreiben der Rechnung ist die abgezogene Anzahlung **gesperrt**: keine Buchung, kein Storno einer Buchung und kein Storno
der Anzahlungsrechnung. Erst der Storno der Rechnung gibt sie frei. (Heute lässt sich eine schon abgezogene Anzahlung noch stornieren.)

## Entscheidungen (bestätigt)
1. **Teilweise bezahlt:** Mit dem Häkchen zieht die Rechnung den bezahlten Betrag ab (Netto und Steuer je Satz anteilig). Der Rest der
   Anzahlung wird nicht mehr gefordert: Die Anzahlungsrechnung zeigt „mit Rechnung X erledigt“ und ist nicht mehr überfällig.
2. **Mehr bezahlt als berechnet:** Die Rechnung lässt sich festschreiben und weist ein **Guthaben** aus; die Rückzahlung wird an der
   Rechnung gebucht. (Heute Sperre.)
3. **Eine Rechnung je Auftragsbestätigung.** Teilrechnungen kommen frühestens mit 4b. Nach einem Storno ist der Platz wieder frei.
4. **4a nur für Auftragsbestätigungen ohne Reise.** Mit Reise haben sie Fahrtaufträge; deren Rechnung kommt mit 4b. So wird nichts doppelt
   abgerechnet. Die Regeln zum Anzahlungsabzug gelten schon jetzt für beide.
5. **Freie Rechnung** (über „Neuer Beleg“) an einen Kunden mit noch nicht abgezogener Anzahlung: beim Festschreiben Rückfrage mit Nummer
   und Betrag. Weiter geht es nur mit „Die Anzahlung gehört nicht zu dieser Rechnung“; das steht im Protokoll.
6. **Rechte** wie bisher: Entwurf Administrator, Disponent, Buchhaltung; festschreiben Administrator und Buchhaltung.

## Für den Steuerberater (blockiert den Bau nicht, aber die Freigabe)
Beispielrechnungen: voll bezahlt, teilweise bezahlt (Annahme 1, auch Umgang mit der Steuer auf den nicht gezahlten Rest der
Anzahlungsrechnung), Guthaben, abweichende Steuersätze zwischen Anzahlung und Rechnung, Storno der Endrechnung.

## Änderung am 2026-12-08 (nach der Browser-Prüfung, vom Nutzer bestätigt)
Entscheidung 4 und 5 sind **ersetzt**: Die Rechnung entsteht aus jeder Auftragsbestätigung, auch mit Reise; 4b ergänzt dort die
gefahrenen Werte statt eine zweite Rechnung zu erzeugen. Die Anzahlungsrechnung entsteht nur aus der Auftragsbestätigung. Statt der
Rückfrage beim Festschreiben weist „Neuer Beleg“ auf offene Aufträge hin. Die Kästen zur Anzahlung haben Tasten statt Häkchen.

## Bau in Schritten
1. **Abzug nach Zahlungseingang** (`DocumentService::deductionsFor`): Betrag aus den Buchungen, Netto und Steuer **je Satz**, Sperren beim
   Festschreiben, Sperre abgezogener Anzahlungen. Tests zuerst.
2. **Teilzahlung und Guthaben:** Häkchen, Vermerk „erledigt mit“, negativer Zahlbetrag und Rückzahlung.
3. **Rechnung aus der Auftragsbestätigung** (`DocumentType::convertibleTo`): Kunde, Texte, Positionen, Abreise und Rückkehr, `source_id`.
   Rückfrage bei freier Rechnung.
4. **PDF und E-Rechnung:** Abzug je Satz, Guthaben (die XML rechnet heute mit Beträgen ohne Vorzeichen), Prüfung mit Tests.
5. **Oberfläche:** Taste „Rechnung erstellen“, nächster Schritt, Hinweise mit Weg zur Anzahlung, Häkchen, Rückfrage; Vorgangsliste.
6. **Hilfe** (`help/belege.md`, `funktionen.md`), Beispielrechnungen für den Steuerberater, `FAHRPLAN.md`.

Jeder Schritt endet mit Tests und Build. Browser-Prüfung nur auf Anweisung.
