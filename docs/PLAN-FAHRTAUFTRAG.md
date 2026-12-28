# Plan: Belegkette und Fahrtauftrag neu aufbauen

Stand 2026-12-27, **freigegeben mit allen drei Empfehlungen aus Abschnitt 8, Schritte 1 bis 9 gebaut.** Alle vorhandenen Daten sind Demodaten.

**Vorgaben des Nutzers:** keine Baustelle, ein klar verständlicher Ablauf, der auch einfache Gelegenheitsfahrten trägt. Danach beginnt er mit
einer neuen Datenbank, deshalb keine Rücksicht auf Altbestände, auch nicht auf dem Server.

**Leitsatz:** Jede Fahrt ist eine **Reise**. Jeder Bus der Reise hat **einen Fahrtauftrag**. Jeder Beleg entsteht **aus dem vorigen**.

---

## 1. Die Belegkette, wie sie heute entsteht (im Code geprüft)

```
Strecken der Reise
   └─ Angebot                     Taste „Angebot erstellen“ (Reise oder Streckenplanung), oder von Hand
        └─ Auftragsbestätigung    Taste am festgeschriebenen Angebot (nur eine), oder von Hand
             ├─ Fahrtaufträge     von selbst beim Festschreiben: je Strecke UND Bus einer
             ├─ Anzahlungsrechnung   Taste an der Auftragsbestätigung, freiwillig, nur eine
             └─ Rechnung          Taste an der Auftragsbestätigung, nur eine
                  └─ Stornorechnung   Taste „Stornieren“ (auch bei der Anzahlungsrechnung)

Daneben:  Regelmäßige Fahrten ─ Fahrtaufträge ─ Monatsrechnung
          Rechnung von Hand (z. B. Stornogebühr)
```

**Warum das unübersichtlich ist:**

| Nr. | Befund | Folge |
|---|---|---|
| 1 | Je Strecke und Bus ein Fahrtauftrag | Dresden: 3 Aufträge, 3-mal Zeiten, 3-mal ausgeben, 3-mal rückerfassen, 3 verschiedene Stände |
| 2 | Angebot oder Auftragsbestätigung **von Hand** hat keine Reise und damit **keinen Fahrtauftrag** | Diese Fahrten fehlen auf der Plantafel. Es gibt zwei Führungen nebeneinander (mit und ohne Reise) |
| 3 | Zu einer Reise gibt es nur **ein** Angebot. Ist es festgeschrieben, führt „Weitere Strecke“ ins Leere | Änderungswünsche des Kunden kommen nicht mehr in Angebot, Auftrag oder Fahrtauftrag |
| 4 | „Disponiert“ heißt nur: Bus und Fahrer stehen fest. Uhrzeiten können fehlen | Der Auftrag sieht fertig aus, lässt sich aber nicht ausgeben |
| 5 | Festschreiben dürfen nur Administrator und Buchhaltung, auch Angebot und Auftragsbestätigung | Der Disponent kommt ohne sie nicht zum Fahrtauftrag |

## 2. Die Belegkette neu

| Schritt | Wodurch entsteht er? | Wie oft? | Was passiert dabei von selbst? |
|---|---|---|---|
| **1. Reise** | „Neue Reise“, „Angebot erstellen“ in der Streckenplanung oder „Neues Angebot“ von Hand | eine je Fahrt | Auch das Angebot von Hand bekommt im Hintergrund eine Reise mit einer Strecke |
| **2. Angebot** | aus den Strecken der Reise | eines gültig | Ein neues Angebot ersetzt das alte, das alte bleibt lesbar („ersetzt durch …“) |
| **3. Auftragsbestätigung** | aus dem Angebot. Bei telefonischer Zusage auch direkt aus der Reise | eine gültig | Beim Festschreiben entstehen die Fahrtaufträge |
| **4. Fahrtauftrag** | von selbst mit Schritt 3 | **einer je Bus** | enthält alle Strecken dieses Busses |
| **5. Anzahlungsrechnung** | aus der Auftragsbestätigung, freiwillig | eine | wird später von der Rechnung abgezogen |
| **6. Rechnung** | aus der Auftragsbestätigung, nach der Rückerfassung | eine | übernimmt Werte aus der Fahrt und zieht die bezahlte Anzahlung ab |
| **7. Stornorechnung** | „Stornieren“ an Rechnung oder Anzahlungsrechnung | je Beleg eine | gibt die Fahrtaufträge zur neuen Abrechnung frei |

Zwei Wege bleiben bewusst daneben, weil sie keine Reise sind:
- **Regelmäßige Fahrten** (Werksverkehr): Serie anlegen → Fahrtaufträge mit je einer Strecke → Monatsrechnung.
- **Rechnung ohne Fahrt**, zum Beispiel eine Stornogebühr.

**Ein Ablaufbalken überall** (Reise, jeder Beleg, Fahrtauftrag), mit genau einer Taste „Nächster Schritt“:

`Strecken → Angebot → Auftrag → Fahrtauftrag → Rückerfassung → Rechnung → Bezahlt`

Unter dem Balken stehen immer alle Belege der Reise mit Nummer, Stand und Link. Die Anzahlung erscheint dort, sobald es sie gibt.

## 3. Der Fahrtauftrag neu

**Ein Bus, eine Reise, ein Fahrtauftrag.** Die Strecken sind Abschnitte darin.

### Vier Stände, für den ganzen Auftrag

| Stand | Bedeutung | Taste |
|---|---|---|
| **Zu planen** | Bus, Fahrer oder eine Uhrzeit fehlt. Es steht dabei, was fehlt | „Einteilen“ oder „Uhrzeiten eintragen“ |
| **Geplant** | alles vollständig | „An Fahrer ausgeben“ |
| **Ausgegeben** | Nummer vergeben, Fahrer hat das Blatt | „Rückerfassung“, erst ab dem ersten Fahrtag |
| **Rückerfasst** | Zeiten und Kilometer eingetragen | „Rechnung erstellen“ |

„Disponiert“ entfällt. Liste, Plantafel, Reise und Fahrtauftrag zeigen denselben Stand und dieselbe Taste aus einer Regel auf dem Server.

### So sieht Dresden aus

```
Fahrtauftrag  Klassenfahrt Dresden · Reisebus · 30.12. – 01.01.          Stand: Zu planen, es fehlen Uhrzeiten
Bus  B-07 · AN-AG 891        Fahrer 1  Hofmann, Andreas        Fahrer 2  –

  1  Ulm – Dresden             30.12.   Abfahrt Betriebshof  07:25    Bereitstellung  08:00    Ankunft  19:30
  2  Dresden – Königsbrück     31.12.   Abfahrt              __:__                             Ende     __:__
  3  Dresden – Ulm             01.01.   Abfahrt am Ziel      __:__                             Rückkehr Betriebshof  __:__
```

- **Uhrzeiten als Vorschlag:** Ist bei der Strecke eine Abfahrtszeit geplant, rechnet das Programm Beginn und Ende aus den gespeicherten Fahr- und
  Pausenzeiten vor. Der Disponent prüft und ändert. Dafür ist keine neue Anfrage beim Routendienst nötig.
- **Plantafel:** ein Eintrag je Fahrtauftrag, einmal auf Bus und Fahrer ziehen. Standtage sind im Balken gestreift. „Frei“ heißt frei im ganzen Zeitraum.
- **Ausdruck:** ein Fahrerblatt, je Strecke ein Abschnitt mit eigenen Zeilen für Zeiten und Kilometer.
- **Rückerfassung:** eine Seite, je Strecke ein Abschnitt. Zwischendurch speichern geht, abgeschlossen wird einmal am Ende.
  Grenzen, Zusatzleistungen und Kosten gelten für den ganzen Auftrag.

### Alle Fälle, ein Ablauf

| Fall | Was entsteht |
|---|---|
| Tagesfahrt, ein Bus | 1 Auftrag, 1 Strecke |
| Hin- und Rückfahrt, Bus bleibt am Ziel, mit Ausflug (Dresden) | 1 Auftrag, 3 Strecken |
| Zwei Busse | 2 Aufträge |
| Kleinbus nur für den Ausflug | eigener Auftrag mit 1 Strecke |
| Bus fährt laut Planung zwischendurch leer nach Hause | 2 Aufträge: Hinbringen und Abholen. Dazwischen ist der Bus frei |
| Werksverkehr | je Termin 1 Auftrag mit 1 Strecke |

### Die eine Ausnahme: „Strecken abtrennen …“
Für alles, was vom Normalfall abweicht, gibt es genau eine Funktion im Fahrtauftrag: Strecken ankreuzen, sie werden ein eigener Auftrag.
- Gründe: anderer Fahrer holt ab, anderer Bus fährt den Ausflug, der Bus fährt doch zwischendurch nach Hause (eine Auswahl im selben Fenster).
- Danach läuft jeder Auftrag für sich durch dieselben vier Stände. „Wieder zusammenlegen“ macht es rückgängig.
- Beides geht nur vor dem Ausgeben. Vorher kann die Ausgabe zurückgenommen werden.
- Entstehen Leerkilometer, sagt das Fenster, dass sie nicht im Preis des Auftrags stehen.

## 4. Wenn sich etwas ändert

| Wann | Was der Nutzer tut | Was passiert |
|---|---|---|
| Angebot ist Entwurf | Strecke ändern, „Angebot aktualisieren“ | wie heute |
| Angebot ist festgeschrieben, noch keine Zusage | „Neues Angebot“ | neue Nummer, das alte gilt als ersetzt |
| Auftrag ist bestätigt | „Auftrag ändern“ | neue Auftragsbestätigung als Entwurf. Beim Festschreiben ersetzt sie die alte, die Fahrtaufträge werden angepasst: neue Strecke kommt dazu, entfallene wird entfernt, Bus, Fahrer und Zeiten der übrigen bleiben |
| Fahrtauftrag ist schon ausgegeben | wie oben | Er behält Nummer und Stand und zeigt „Geändert, bitte neu ausdrucken“. Fehlen Zeiten der neuen Strecke, ist er wieder „Zu planen“ |
| Fahrtauftrag ist rückerfasst | – | gesperrt, erst die Rückerfassung zurücknehmen |
| Rechnung ist festgeschrieben | „Stornieren“, danach neu | wie heute. „Auftrag ändern“ ist vorher gesperrt |
| Reise fällt aus | „Reise absagen“ | wie heute, alle offenen Fahrtaufträge sind abgesagt |

Die Anzahlung hängt künftig an der **Reise**, nicht an einer bestimmten Auftragsbestätigung. Sonst ginge ihr Abzug verloren, wenn der Auftrag geändert wird.

## 5. Umbau in Schritten

Jeder Schritt endet mit grünen Tests und Build. Browser-Prüfung nur auf Anweisung.

1. **Aufräumen.** Den Umbau vom 27.12. für die gemeinsame Einteilung wieder ausbauen (`TripDeployments`, `setStay`, `connect`, `scope`, `trip-line`).
   Es bleiben: Ortsnamen (`PlaceName`), Tage je Strecke (`TripFrame`), Bezeichnung überschreiben, Darstellung der Standtage, Schritt im Ablaufbalken.
2. **Datenmodell.** `trip_orders` bekommt `journey_id` und verliert die Angaben der Strecke. Neue Tabelle `trip_order_legs`: Reihenfolge, Strecke, Titel, Route,
   Beginn und Ende am Betriebshof ja/nein, Tage, vier Zeiten. Eindeutig je Strecke, Fahrzeugtyp und Bus, damit nichts doppelt entsteht. Zeitzeilen der Rückerfassung und
   Zustiege verweisen auf die Strecke. Beginn und Ende des Auftrags werden aus den Strecken geführt und bleiben für Listen und Plantafel gespeichert.
   Die Migrationen der Fahrtaufträge werden zu einer zusammengefasst, Nachtrags-Migrationen für Altdaten entfallen.
3. **Entstehen und Ablauf.** Erzeugen je Bus, vier Stände, Zeitvorschlag, Ausgeben, Zurücknehmen, Abtrennen und Zusammenlegen, Absage. Eine Regel für den nächsten Schritt.
4. **Fahrtauftrag und Plantafel.** Formular, Liste, Plantafel, Verfügbarkeit, Startseite, Suche.
5. **Fahrerblatt und Rückerfassung** mit einem Abschnitt je Strecke.
6. **Rechnung.** Gefahrene Kilometer je Strecke und Fahrzeugtyp, Auslandsanteil, Zusatzleistungen, Storno, Monatsrechnung.
   Kilometer zwischen zwei Strecken (Bus steht am Ziel) zählen nicht zur Beförderung.
7. **Eine Belegkette.** Angebot und Auftragsbestätigung von Hand bekommen eine Reise. Die zweite Führung für Belege ohne Reise entfällt
   (`DocumentService::chain`, `document-chain.ts`, `ProcessList::CHAINS`). Ein Ablaufbalken mit den Schritten Rechnung und Bezahlt. Kasten „Belege der Reise“ überall gleich.
8. **Änderungen.** „Neues Angebot“, „Auftrag ändern“, Anzahlung an der Reise.
9. **Demo-Daten, Hilfe, Funktionsliste, Fahrplan.** Demo-Daten mit den Fällen aus Abschnitt 3. In die Hilfe kommt Abschnitt 2 als eine Seite „So entstehen die Belege“.
10. **Neue Datenbank**, siehe Abschnitt 6.

Nutzbar wird es erst nach Schritt 6: Das Datenmodell ändert sich in Schritt 2, bis dahin passen Seiten und Daten nicht zusammen. Deshalb auf einem eigenen Branch bauen
und erst fertig in `develop` übernehmen.

## 6. Neue Datenbank

- Betrifft lokal die Firmen `dev`, `firma2`, `testfirma` und die Firmen auf dem Server. Gelöscht wird erst nach Schritt 9 und nach einer ausdrücklichen Bestätigung mit der
  Liste der Datenbanken. Vorher entsteht eine Sicherung.
- **Auch weg sind:** Kunden, Fahrzeuge, Fahrer, Benutzer, Firmendaten, Preise, Betriebshöfe, gespeicherte Orte, Vorlagen im Tour-Archiv, eigene Schlüssel für den
  Routendienst und alle Belege. Belegnummern beginnen wieder bei 1.
- Eine alte Sicherung lässt sich danach nicht mehr in das neue Programm zurückspielen.
- **Vor dem Löschen prüfen:** Ist auf dem Server eine echte Rechnung an einen Kunden gegangen? Dann muss sie aufbewahrt werden.
- Bis zum Neubeginn wird der neue Stand nicht auf den Server gebracht.

## 7. Nicht enthalten

- Lenk- und Ruhezeiten über die ganze Reise. Das Programm warnt weiterhin nicht davor.
- Zwei verschiedene Fahrer innerhalb eines Auftrags nach Strecken (dafür „Strecken abtrennen“).
- Teilrechnungen einzelner Strecken, Fahrerportal, Reiseleistungen nach § 25 UStG (Etappe 5).

## 8. Zu entscheiden

| Nr. | Frage | Empfehlung |
|---|---|---|
| 1 | Bekommt auch ein Angebot von Hand eine Reise? Ändert die Vorgabe vom 2026-11-29 („Ablauf ohne Reise“): Der Weg bleibt, die Reise entsteht im Hintergrund | **Ja.** Sonst fehlen diese Fahrten weiter auf der Plantafel |
| 2 | Darf der Disponent Angebot und Auftragsbestätigung festschreiben? Rechnungen weiterhin nicht | **Ja.** Sonst wartet die Disposition auf die Buchhaltung |
| 3 | Schritt 8 („Neues Angebot“, „Auftrag ändern“) gleich mitbauen? | **Ja.** Ein später gebuchter Ausflug ist ein Normalfall |
