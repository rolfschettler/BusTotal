# Deploy-Konzept

Stand: 2026-12-25 · Vorschlag, noch nicht umgesetzt. Bedienung des heutigen Skripts: `DEPLOY.md`. Einrichtung des Testservers: `DEPLOY-TEST.md`.

**Ziel:** Ein Update läuft mit einem Befehl, sperrt die Firmen nur kurz und verliert keine Daten.

## 1. Wo die Daten heute bei Mittwald liegen

Geprüft am 2026-12-25 auf dem Testserver und im Code.

| Was | Ort auf dem Agentur-Server | Im Web erreichbar | Beim Deploy |
|---|---|---|---|
| Programm (Laravel) | `files/bt-test/backend/` | nein | wird ersetzt |
| Oberfläche (Angular), `index.php`, `.htaccess` | `html/bt-test/` | ja | wird ersetzt |
| Zugangsdaten und `APP_KEY` | `files/bt-test/backend/.env` | nein | bleibt |
| Zentrale Datenbank | `usr_p576090_3` auf `db003362.mydbserver.com` | nein | nur Migrationen |
| Datenbank je Firma | eigene MySQL-Datenbank. Host, Name und verschlüsseltes Passwort stehen in der zentralen Tabelle `tenants` | nein | nur Migrationen |
| Beleg-PDFs je Firma | `…/backend/storage/app/private/tenants/<Kennung>/archive/documents/` | nein | bleibt |
| E-Rechnungen je Firma | `…/tenants/<Kennung>/archive/einvoices/` | nein | bleibt |
| Logos je Firma | `…/tenants/<Kennung>/logos/` | nein | bleibt |
| Sicherungen der Datenbanken | `…/backend/storage/app/backups/<Kennung>/` | nein | kommt je Deploy dazu |
| Protokolle | `…/backend/storage/logs/` | nein | bleibt |

Die Aufteilung ist nötig, weil der Agentur-Server nur `html/` als Webordner bedient.

**Drei Folgen:**
- Der Testserver hat seit dem 2027-01-01 den Stand nach dem Umbau der Fahrten (`87d5e49`). Die Datenbanken von Firma1 und Firma2 sind dabei neu aufgebaut worden, weil ältere Migrationen zusammengefasst waren. **Sicherungen von vor diesem Tag passen nicht mehr zum Programm.**
- Die Sicherungen liegen auf demselben Server wie die Daten und enthalten **keine Dokumente**. Fällt der Server aus, hilft nur die PC-Sicherung der Firma oder das Backup von Mittwald.
- Ohne `APP_KEY` sind die Datenbank-Passwörter aller Firmen unlesbar.

## 2. Umgebungen

| | Entwicklung | Test (Staging) | Produktiv |
|---|---|---|---|
| Ort | eigener PC | Agentur-Server, `bt-test.konzeptdata.de` | mStudio-vServer |
| Git | `develop` | `develop` | `main` mit Versionsmarke, z. B. `v1.0.0` |
| Daten | Demodaten | Demodaten, nie echte Kunden | echte Kunden |
| Webordner | – | `html/bt-test` (`split`) | `<programm>/public` (`classic`) |
| Adressen und Zertifikate | `*.localhost` | je Firma einzeln von Hand | Wildcard, automatisch |

Jede Umgebung hat eigene Datenbanken, eine eigene `.env` und einen eigenen `APP_KEY`. Produktiv wird nur eingespielt, was vorher auf dem Testserver lief.

Der kostenlose Testzeitraum des vServers (30 Tage) gilt nur einmal. Er beginnt erst, wenn die Schritte 1 bis 5 aus Abschnitt 8 erledigt sind.

## 3. Aufbau auf dem Server

Es liegt immer nur **eine** Programmversion auf dem Server. Das Skript ersetzt den Code an derselben Stelle; `.env` und `storage` (Belege, Logos, Sicherungen) bleiben dabei unberührt.

**Entschieden (2026-12-25):** keine Ordner für alte Versionen und kein Zurückschalten auf dem Server. Das kostet Speicherplatz und lohnt sich in der Entwicklung nicht. Alte Stände liegen in Git.

## 4. Ablauf eines Deploys

| | Schritt | Firmen können arbeiten |
|---|---|---|
| 1 | Tests ausführen, alles committen (von Hand) | ja |
| 2 | Oberfläche bauen, Pakete packen und hochladen | ja |
| 3 | Prüfen, ob `.env`, PHP und Composer da sind; sonst Abbruch ohne Änderung | ja |
| 4 | Wartungsmodus an, Code ersetzen, `composer install` | **nein** |
| 5 | Zentrale Datenbank und alle aktiven Firmen sichern | nein |
| 6 | Datenbanken migrieren: erst zentral, dann alle Firmen | nein |
| 7 | Webdateien ersetzen, Zwischenspeicher aufbauen, Wartungsmodus aus | nein |
| 8 | Kurzprüfung (von Hand): Startseiten und `/api/branding` je Firma, Anmeldung | ja |

`/api/branding` antwortet ohne Anmeldung und benutzt dabei Unterdomäne, zentrale Datenbank und Firmen-Datenbank. Laravels `/up` taugt dafür nicht: Die `.htaccess` leitet nur `/api` an Laravel weiter.

**Zeitpunkt:** nicht zwischen 02:30 und 03:15 Uhr (nächtliche Sicherung).

## 5. Wenn etwas schiefgeht

Es geht immer vorwärts: Fehler beheben und erneut deployen. Bricht das Skript ab Schritt 4 ab, bleibt der Wartungsmodus so lange an.

Nur wenn Daten beschädigt sind, wird die Sicherung von vor dem Deploy zurückgespielt (`backup:restore`, siehe `DATENSICHERUNG.md`). Alles seitdem Eingegebene geht dabei verloren, und die Rückspielung führt fehlende Migrationen gleich wieder aus. Der Fehler in einer Migration muss also vorher behoben sein.

## 5a. Zwischenspeicher: nach einem Update nichts Altes

| Zwischenspeicher | Gefahr | Schutz |
|---|---|---|
| Laravel: Einstellungen, Routen, Pakete | alte Einstellungen | Skript löscht `bootstrap/cache/*.php` vor Composer und baut neu auf |
| Laravel: übersetzte PDF-Vorlagen | altes Beleg-Layout, weil ausgepackte Dateien ihr altes Datum behalten | Skript ruft `view:clear` auf |
| PHP (OPcache) | alter Programmcode | PHP prüft das Dateidatum alle 2 Sekunden. `opcache.validate_timestamps` muss an bleiben |
| Browser: `index.html`, Hilfe, PDF-Baustein | alte Fassung | `.htaccess`: `no-cache`, der Browser fragt jedes Mal nach |
| Browser: Programmdateien | keine, der Name enthält eine Prüfsumme | dürfen lange liegen bleiben |
| Browser: Kundendaten, Belege | alte Daten | API sendet `no-cache`, PDFs `no-store` |
| Offenes Fenster | altes Programm im Arbeitsspeicher | Vergleich des Stands, Neuladen beim nächsten Seitenwechsel |

**Offene Fenster:** Das Skript schreibt denselben Stand in `build-info.json` und in `index.html`. Jede Antwort der API nennt ihn als `X-App-Version`. Weicht er ab, lädt `core/app-update.service.ts` beim nächsten Seitenwechsel neu, nie mitten in einer Eingabe. Fenster von vor dem ersten Deploy mit dieser Funktion kennen sie noch nicht und brauchen einmal Strg+F5.

**Bewusst behalten:** Ergebnisse des Routing- und Ortsdienstes und dessen Zähler (Tabelle `cache`). Das sind keine Firmendaten, und jede neue Anfrage kostet Kontingent.

## 6. Datensicherung

| Ebene | Inhalt | Ort | Rhythmus |
|---|---|---|---|
| Programm | Datenbanken | derselbe Server | jede Nacht und vor jedem Deploy (vorhanden, Cronjob fehlt) |
| Firma | Datenbank und Dokumente | PC der Firma | wöchentliche Erinnerung (vorhanden) |
| Hoster | ganzer Server | Mittwald | Tarif 30 Tage bis 12 Monate, beim vServer mitbuchen |
| Betreiber | `storage` und Datenbank-Sicherungen | verschlüsseltes Laufwerk des Betreibers | wöchentlich (**neu**) |
| Betreiber | `.env` mit `APP_KEY` | Passwort-Manager | einmal und nach jeder Änderung (**neu**) |

Die Betreiber-Kopie ist nötig, weil man sich bei Beleg-PDFs mit Aufbewahrungspflicht nicht darauf verlassen darf, dass jede Firma selbst sichert.

Vor dem ersten echten Kunden wird die Rückspielung einmal auf dem Server geprobt, auch aus dem Backup von Mittwald.

## 7. Einmalig je Server

1. Zentrale Datenbank anlegen, `.env` schreiben, `APP_KEY` erzeugen und in den Passwort-Manager übernehmen.
2. SSH-Schlüssel hinterlegen, damit das Skript kein Passwort abfragt.
3. Cronjob jede Minute: `php <programm>/artisan schedule:run`. Ohne ihn gibt es keine nächtliche Sicherung.
4. Betreiber-Konto anlegen: `php artisan superadmin:anlegen <e-mail>`.
5. Überwachung: ein Dienst ruft regelmäßig `/api/branding` einer Firma auf und meldet Ausfälle.

Ein dauerhaft laufender Queue-Worker ist derzeit nicht nötig, das Programm stellt nichts in die Warteschlange. Auch E-Mails gehen sofort hinaus. Echte Empfänger erst mit `MAIL_LIVE=true` in der `.env`, siehe `PLAN-EMAIL.md`.

**Neue Firma:** Datenbank im Kundencenter bzw. mStudio anlegen, dann in der Betreiber-Oberfläche eintragen. Auf dem Testserver zusätzlich Subdomain und Zertifikat.

## 8. Was am heutigen Stand fehlt

In dieser Reihenfolge:

1. **Composer-Pfad (erledigt 2026-12-25):** Das Skript löst `~/` in den Befehlen `php` und `composer` jetzt auf und prüft beide, bevor es etwas ändert. Auf dem Testserver bestätigt.
2. **Versionsordner:** entfällt (Abschnitt 3).
3. **Zwischenspeicher und offene Fenster:** erledigt 2026-12-25 (Abschnitt 5a), auf dem Testserver geprüft.
4. **Gesperrte Firmen:** Migrationen laufen nur für aktive Firmen, und das Entsperren holt sie nicht nach. Die Firma arbeitet dann mit alter Datenbank. Lösung: beim Entsperren automatisch aktualisieren.
5. **Erster echter Lauf (erledigt 2026-12-25)** auf dem Testserver: gesichert, 2 Firmen migriert, 0 mit Fehler. Offen: Cronjob und Probe der Rückspielung.
6. **Betreiber-Kopie** der Dokumente (Abschnitt 6).
7. **vServer** buchen und das Testprogramm aus `FAHRPLAN.md` abarbeiten. Offen sind dort noch DNS, Mailversand und `memory_limit`.
8. **`main` nachziehen** und die erste Versionsmarke setzen. `main` liegt derzeit 24 Commits hinter `develop`.

Vor dem ersten echten Kunden außerdem: Vertrag zur Auftragsverarbeitung mit Mittwald und mit jeder Firma.

## 9. Zu entscheiden

- **Produktiv auf dem mStudio-vServer** (21 € im Monat zzgl. USt. zum Start)? Im Fahrplan steht das als Entscheidung unter Vorbehalt des Tests. Empfehlung: dabei bleiben, weil sonst jede neue Firma Subdomain und Zertifikat von Hand braucht.
- **Produktiv-Domain:** offen, hängt am endgültigen Produktnamen (`UMBENENNUNG.md`).
