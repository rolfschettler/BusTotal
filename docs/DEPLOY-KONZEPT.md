# Deploy-Konzept

Stand: 2026-12-25 · Vorschlag, noch nicht umgesetzt. Bedienung des heutigen Skripts: `DEPLOY.md`. Einrichtung des Testservers: `DEPLOY-TEST.md`.

**Ziel:** Ein Update läuft mit einem Befehl, sperrt die Firmen nur kurz, verliert nie Daten und lässt sich zurücknehmen.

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
- Der Testserver hat seit dem 2026-12-25 den heutigen Stand (erster echter Lauf des Deploy-Skripts, vorher Stand vom 20. November).
- Die Sicherungen liegen auf demselben Server wie die Daten und enthalten **keine Dokumente**. Fällt der Server aus, hilft nur die PC-Sicherung der Firma oder das Backup von Mittwald.
- Ohne `APP_KEY` sind die Datenbank-Passwörter aller Firmen unlesbar.

## 2. Umgebungen

| | Entwicklung | Test (Staging) | Produktiv |
|---|---|---|---|
| Ort | eigener PC | Agentur-Server, `bt-test.konzeptdata.de` | mStudio-vServer |
| Git | `develop` | `develop` | `main` mit Versionsmarke, z. B. `v1.0.0` |
| Daten | Demodaten | Demodaten, nie echte Kunden | echte Kunden |
| Webordner | – | `html/bt-test` (`split`) | `current/public` (`classic`) |
| Adressen und Zertifikate | `*.localhost` | je Firma einzeln von Hand | Wildcard, automatisch |

Jede Umgebung hat eigene Datenbanken, eine eigene `.env` und einen eigenen `APP_KEY`. Produktiv wird nur eingespielt, was vorher auf dem Testserver lief.

Der kostenlose Testzeitraum des vServers (30 Tage) gilt nur einmal. Er beginnt erst, wenn die Schritte 1 bis 4 aus Abschnitt 8 erledigt sind.

## 3. Zielaufbau auf dem Server

Heute löscht das Skript den alten Code und schreibt den neuen an dieselbe Stelle. Ein Zurück gibt es damit nicht. Künftig bekommt jede Version einen eigenen Ordner:

```
<programm>/
  releases/
    20261225-1430-600d99a/     Code und vendor, bleibt unverändert
    20270110-0900-a1b2c3d/
  shared/
    .env                       einmal je Server
    storage/                   Dokumente, Sicherungen, Protokolle
  current -> releases/20270110-0900-a1b2c3d
```

- `.env` und `storage` jeder Version sind Verknüpfungen auf `shared/`. Kundendaten liegen damit nie in einem Ordner, den ein Deploy löscht.
- Die Umschaltung ändert nur die Verknüpfung `current`. Die letzten 3 Versionen bleiben liegen.
- Beim Testserver zeigt `html/bt-test/index.php` auf `current`; die Webdateien werden weiter kopiert. Beim vServer liegt beides in der Version.
- **Noch zu prüfen:** ob beide Server Verknüpfungen erlauben und ob PHP nach dem Umschalten den neuen Code sofort liest (OPcache).

**Umstieg auf dem Testserver:** `.env` und `storage` einmal nach `shared/` verschieben, vorher sichern.

## 4. Ablauf eines Deploys

| | Schritt | Firmen können arbeiten | Bei einem Fehler |
|---|---|---|---|
| 1 | Prüfen: alles committet, richtiger Branch, Tests grün | ja | Abbruch, nichts passiert |
| 2 | Oberfläche bauen, Pakete packen und hochladen | ja | Abbruch, nichts passiert |
| 3 | Neue Version auspacken, `composer install` | ja | Abbruch, alte Version läuft weiter |
| 4 | Wartungsmodus an | **nein** | Abbruch |
| 5 | Zentrale Datenbank und alle Firmen sichern | nein | alte Version wieder freigeben |
| 6 | Datenbanken migrieren: erst zentral, dann alle Firmen | nein | Abschnitt 5 |
| 7 | Auf die neue Version umschalten, Zwischenspeicher aufbauen | nein | Abschnitt 5 |
| 8 | Wartungsmodus aus | ja | |
| 9 | Kurzprüfung: Startseite und `/api/branding` je einer Firma, Betreiber-Seite, Programmstand | ja | Abschnitt 5 |

Heute sind die Firmen schon ab dem Ersetzen des Codes gesperrt, also auch während `composer install`. Künftig nur noch in den Schritten 4 bis 7.

`/api/branding` eignet sich für die Kurzprüfung, weil es ohne Anmeldung antwortet und dabei Unterdomäne, zentrale Datenbank und Firmen-Datenbank benutzt. Laravels `/up` taugt dafür nicht: Die `.htaccess` leitet nur `/api` an Laravel weiter.

**Zeitpunkt:** abends oder am Wochenende, nicht zwischen 02:30 und 03:15 Uhr (nächtliche Sicherung).

## 5. Zurück auf die alte Version

| Lage | Vorgehen |
|---|---|
| Neue Version fehlerhaft, Datenbank verträgt den alten Code | `current` auf die alte Version zurückstellen. Kein Datenverlust |
| Migration bei einer Firma gescheitert | Ursache beheben und erneut migrieren; der Wartungsmodus bleibt so lange an |
| Datenbank passt nicht mehr zum alten Code | **Erst** `current` zurückstellen, **dann** die Deploy-Sicherung zurückspielen (`backup:restore`) |

Die Reihenfolge im letzten Fall ist wichtig: Die Rückspielung führt fehlende Migrationen gleich wieder aus. Mit dem neuen Code stünde die Datenbank danach wieder auf dem neuen Stand.

Eine Rückspielung verwirft alles, was seit dem Deploy eingegeben wurde. Sie ist deshalb nur direkt nach dem Deploy vertretbar.

**Regel für Migrationen:** Ein Update fügt nur hinzu (Tabellen, Spalten mit Vorgabewert). Umbenennen und Löschen folgt erst ein Update später, wenn kein alter Code die Spalte mehr braucht. Dann genügt fast immer der erste Weg.

## 6. Datensicherung

| Ebene | Inhalt | Ort | Rhythmus |
|---|---|---|---|
| Programm | Datenbanken | derselbe Server | jede Nacht und vor jedem Deploy (vorhanden, Cronjob fehlt) |
| Firma | Datenbank und Dokumente | PC der Firma | wöchentliche Erinnerung (vorhanden) |
| Hoster | ganzer Server | Mittwald | Tarif 30 Tage bis 12 Monate, beim vServer mitbuchen |
| Betreiber | `shared/storage` und Datenbank-Sicherungen | verschlüsseltes Laufwerk des Betreibers | wöchentlich (**neu**) |
| Betreiber | `.env` mit `APP_KEY` | Passwort-Manager | einmal und nach jeder Änderung (**neu**) |

Die Betreiber-Kopie ist nötig, weil man sich bei Beleg-PDFs mit Aufbewahrungspflicht nicht darauf verlassen darf, dass jede Firma selbst sichert.

Vor dem ersten echten Kunden wird die Rückspielung einmal auf dem Server geprobt, auch aus dem Backup von Mittwald.

## 7. Einmalig je Server

1. Zentrale Datenbank anlegen, `.env` schreiben, `APP_KEY` erzeugen und in den Passwort-Manager übernehmen.
2. SSH-Schlüssel hinterlegen, damit das Skript kein Passwort abfragt.
3. Cronjob jede Minute: `php <programm>/current/artisan schedule:run`. Ohne ihn gibt es keine nächtliche Sicherung.
4. Betreiber-Konto anlegen: `php artisan superadmin:anlegen <e-mail>`.
5. Überwachung: ein Dienst ruft regelmäßig `/api/branding` einer Firma auf und meldet Ausfälle.

Ein dauerhaft laufender Queue-Worker ist derzeit nicht nötig, das Programm stellt noch nichts in die Warteschlange. Mit dem E-Mail-Versand neu prüfen.

**Neue Firma:** Datenbank im Kundencenter bzw. mStudio anlegen, dann in der Betreiber-Oberfläche eintragen. Auf dem Testserver zusätzlich Subdomain und Zertifikat.

## 8. Was am heutigen Stand fehlt

In dieser Reihenfolge:

1. **Composer-Pfad (erledigt 2026-12-25):** Das Skript löst `~/` in den Befehlen `php` und `composer` jetzt auf und prüft beide, bevor es etwas ändert. Auf dem Testserver bestätigt.
2. **Versionsordner** mit `shared/`, Umschaltung und Rücknahme (Abschnitte 3 bis 5), Prüfungen vor dem Start, Kurzprüfung danach.
3. **Offene Browserfenster:** Ein Update löscht die alten Programmteile der Oberfläche. Wer die Seite offen hat, kann danach Seiten nicht mehr öffnen, bis er neu lädt. Lösung: Hinweis „Neue Version, bitte neu laden“, fehlende `.js`-Dateien mit 404 beantworten statt mit `index.html`. (`index.html` liefert der Testserver bereits ohne Zwischenspeicherung aus; beim vServer prüfen.)
4. **Gesperrte Firmen:** Migrationen laufen nur für aktive Firmen, und das Entsperren holt sie nicht nach. Die Firma arbeitet dann mit alter Datenbank. Lösung: beim Entsperren automatisch aktualisieren.
5. **Erster echter Lauf (erledigt 2026-12-25)** auf dem Testserver: gesichert, 2 Firmen migriert, 0 mit Fehler. Offen: Cronjob und Probe der Rückspielung.
6. **Betreiber-Kopie** der Dokumente (Abschnitt 6).
7. **vServer** buchen und das Testprogramm aus `FAHRPLAN.md` abarbeiten. Offen sind dort noch DNS, Mailversand und `memory_limit`.
8. **`main` nachziehen** und die erste Versionsmarke setzen. `main` liegt derzeit 24 Commits hinter `develop`.

Vor dem ersten echten Kunden außerdem: Vertrag zur Auftragsverarbeitung mit Mittwald und mit jeder Firma.

## 9. Zu entscheiden

- **Produktiv auf dem mStudio-vServer** (21 € im Monat zzgl. USt. zum Start)? Im Fahrplan steht das als Entscheidung unter Vorbehalt des Tests. Empfehlung: dabei bleiben, weil sonst jede neue Firma Subdomain und Zertifikat von Hand braucht.
- **Produktiv-Domain:** offen, hängt am endgültigen Produktnamen (`UMBENENNUNG.md`).
