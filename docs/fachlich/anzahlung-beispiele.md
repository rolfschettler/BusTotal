# Anzahlung und Endrechnung: Beispiele für den Steuerberater

Stand 2026-12-08 (Etappe 4a). Erfundene Daten, erzeugt von der Software. **Vor der Freigabe bestätigen lassen.**
Die PDFs liegen im Ordner `beispiele-4a`. Grundauftrag jeweils: Busfahrt 1.000,00 € netto, 19 %, Anzahlung 30 % = 357,00 €.

| Datei | Fall | Was die Software tut | Frage |
|---|---|---|---|
| `0-Anzahlungsrechnung.pdf` | Ausgangspunkt | Anzahlungsrechnung über 357,00 € | Pflichtangaben vollständig? |
| `1-voll-bezahlt.pdf` | 357,00 € eingegangen | volle Leistung, Abzug 357,00 € mit Netto und Steuer, zu zahlen 833,00 € | Darstellung des Abzugs nach § 14 Abs. 5 UStG ausreichend? |
| `2-teilweise-bezahlt.pdf` | nur 100,00 € eingegangen, Nutzer entscheidet „nur den bezahlten Betrag abziehen“ | Abzug 100,00 € (Netto 84,03 €, Steuer 15,97 €), Rest der Anzahlung wird nicht mehr gefordert, zu zahlen 1.090,00 € | Reicht das, oder muss die Anzahlungsrechnung über den nicht gezahlten Rest berichtigt oder storniert werden (ausgewiesene Steuer, § 14c UStG)? |
| `3-Guthaben.pdf` | 1.190,00 € angezahlt, Rechnung nur 595,00 € | Guthaben 595,00 €, Rückzahlung wird an der Rechnung gebucht | Zulässig als Rechnung mit negativem Zahlbetrag? Auch als E-Rechnung (Typ 380)? |
| `4-abweichende-Steuersaetze.pdf` | Anzahlung mit 19 %, Rechnung mit 7 % und 19 % | Abzug mit den Sätzen der Anzahlungsrechnung | Muss die Anzahlung anders berichtigt werden? |
| `5-Storno-der-Rechnung.pdf` | Storno der Rechnung aus Fall 1 | Stornorechnung spiegelt auch den Abzug; die Anzahlung ist wieder frei | Richtig so? |

Bei Teilzahlung und mehreren Steuersätzen verteilt die Software den Eingang im Verhältnis der Bruttobeträge je Satz.
Auch das bitte bestätigen. Der Auslandsanteil (§ 3b) folgt mit Etappe 4c.
