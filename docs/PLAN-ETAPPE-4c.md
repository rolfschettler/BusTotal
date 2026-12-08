# Plan Etappe 4c: Auslandsanteil bei Fahrten über die Grenze (§ 3b UStG)

Stand 2026-12-08, **gebaut und im Browser geprüft**.
Der Vorschlag erscheint, sobald ein Grenzübertritt erfasst ist. In der E-Rechnung gehen die Auslandszeilen bei gemischten
Rechnungen als Kategorie E mit Grund hinaus (nicht mit dem KoSIT-Prüftool geprüft).
Leitlinie des Nutzers: nur der Normalfall, einfach zu bedienen; Sonderfälle löst man von Hand im Entwurf.
Grundlagen: `fachlich/befoerderung-ergebnisse.md` (Frage 12), `PLAN-ETAPPE-4b.md`. Keine Steuerberatung.

## Ablauf
Im Rechnungsentwurf steht im Kasten „Aus der Fahrt“ ein Vorschlag:

    Fahrt ins Ausland: [450] von 800 km im Ausland     [Aufteilen]

- Die Zahl kommt aus den Grenzständen und Teilstrecken der Rückerfassung (ohne leere Fahrt vom und zum Betriebshof) und ist
  änderbar. Ohne Grenzstände ist das Feld leer.
- „Aufteilen“ macht aus jeder Beförderungsposition zwei Zeilen: Inland (Steuersatz wie bisher) und Ausland (0 %, „nicht
  steuerbar“). Ein Anteil für den ganzen Auftrag.
- Der Nettopreis bleibt gleich. Beispiel: 2.000 € netto, 350 von 800 km im Inland: 875 € mit 19 %, 1.125 € ohne Steuer.

## Bewusst weggelassen (von Hand im Entwurf lösbar)
Wahl netto oder brutto, Anteil je Strecke, Auslandskilometer in Angebot und Anzahlung, Inland/Ausland je Zusatzleistung,
Sperre bei fehlenden Grenzständen, Kurzstreckenregeln, Steuer im Ausland, nicht im Inland zugelassene Busse.

Folge: Angebot, Auftragsbestätigung und Anzahlung rechnen mit voller deutscher Steuer; erst die Schlussrechnung teilt auf und
gleicht über den Abzug der Anzahlung aus. Das steht so in der Hilfe, mit Rechenweg zum Weitergeben an den Berater des Betriebs.

## Bau in Schritten
1. E-Rechnung: Rechnung mit besteuerten und nicht steuerbaren Zeilen prüfen. Nach meinem Kenntnisstand verbietet EN 16931
   (BR-O-11 bis BR-O-14) die Kategorie „O“ neben besteuerten Positionen. Prüftool KoSIT nur nach Zustimmung herunterladen.
2. Anteil rechnen (Server), Tests zuerst.
3. Vorschlag und „Aufteilen“ im Kasten „Aus der Fahrt“.
4. Abzug der Anzahlung und PDF prüfen, Hilfe, Funktionsliste, Fahrplan.
