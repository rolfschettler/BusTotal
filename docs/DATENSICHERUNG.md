# Datensicherung und Rückspielung

Stand: 2026-12-24 · Nachgebaut nach dem Vorbild `D:\MSS-Projekt` (dort `docs/BACKUP-KONZEPT.md`). Alle Abweichungen stehen in Abschnitt 10.

Leitlinie: Alles Nötige geht über die Oberfläche. Die Konsolenbefehle sind der Notweg des Betreibers.

## 1. Was es kann

Ein Administrator kann für **seine Firma**

1. Daten und archivierte Dokumente **auf seinen PC sichern**,
2. Sicherungen der Daten auf dem Server erstellen, herunterladen und hochladen,
3. einen Stand **wiederherstellen** und fehlende Dokumente vom PC zurückholen.

Auf dem Server liegt jedes Dokument genau einmal, Sicherungen dort enthalten nur die Datenbank. Die zweite Kopie der Dokumente liegt auf dem PC.

## 2. Die Sicherung auf dem Server

Eine ZIP-Datei `sicherung-<firma>-20261224-023000.zip` in `backend/storage/app/backups/<Kennung der Firma>/`, nicht über das Web erreichbar:

| Inhalt | Beschreibung |
|---|---|
| `manifest.json` | Zeitpunkt, Art, Ersteller, Firma, Programmstand, ausgeführte Migrationen, Anzahl je Tabelle, SHA-256, dazu eine Unterschrift (HMAC mit dem `APP_KEY`) |
| `database.jsonl` | Aufbau und Inhalt aller fachlichen Tabellen, eine JSON-Angabe je Zeile |

- Den Export macht das Programm selbst (kein `mysqldump`), blockweise und in **einer** Transaktion: Alle Tabellen stammen aus demselben Augenblick.
- **Nicht enthalten:** Laufzeit-Tabellen (`runtime_tables` in `config/backup.php`) und die `.env`. Neue fachliche Tabellen sind von selbst dabei.
- **Arten:** `manuell`, `automatisch`, `deploy`, `vor-ruecksicherung`, `vor-aktualisierung`.
- **Aufbewahrung:** je Art die letzten 7, höchstens 90 Tage. Die Sicherung, die gerade zurückgespielt wird, bleibt immer liegen.

## 3. Die Sicherung auf dem PC

Der Browser schreibt direkt in einen Ordner (File System Access API, **nur Chrome und Edge**):

```
<gewählter Ordner>/
  sicherung.json          Kennung: Firma und Adresse, zu der der Ordner gehört
  versionen/
    2026-12-24_143005/    datenbank.zip und dokumente.json (Pfad, Name, Größe, SHA-256)
  dokumente/              jedes Dokument einmal, Name mit dem Anfang der Prüfsumme
```

**Dokumente** sind archivierte Beleg-PDFs, E-Rechnungen (XML) und Logos (`DocumentStore`). Kommen später andere Dateien auf den Server (zum Beispiel Uploads), müssen sie dort ergänzt werden, sonst fehlen sie im PC-Ordner.

**Ablauf:** Datenbank sichern und laden → Bestand des Servers holen → mit dem Ordner vergleichen → Fehlendes laden (vier gleichzeitig, SHA-256 je Datei) → Stand schreiben → dem Server melden → aufräumen. Ein Stand gilt erst mit seiner `dokumente.json` als vollständig.

**Regeln** (`backup-versions.ts`): höchstens 7 Stände, höchstens 90 Tage, einer je Tag, der neueste bleibt immer. Entfernt wird erst, wenn der neue vollständig ist. Fremde Dateien bleiben unberührt. Ist eine Liste unlesbar, wird kein Dokument entfernt. Kennt der Server mehr als 20 oder mehr als 5 % der Dokumente nicht mehr, wird nachgefragt.

**Erinnerung:** Kachel auf der Startseite der Administratoren, 7 Tage nach der letzten vollständigen Sicherung.

## 4. Wiederherstellen

1. **Prüfen:** lesbar, SHA-256, Unterschrift, richtige Firma, bekannte Migrationen. Sonst Ablehnung, ohne etwas zu ändern.
2. **Bestätigen:** Das Fenster nennt den Stand, die Folgen und jeden Beleg, der danach nicht mehr im Programm ist. Der Benutzer tippt `WIEDERHERSTELLEN`.
3. **Sicherheitskopie** der jetzigen Daten (Art `vor-ruecksicherung`).
4. **Wartungsmodus** nur für diese Firma.
5. **Datenbank** ersetzen, fehlende Migrationen ausführen.
6. **GoBD:** Änderungsprotokoll und Belegnummern fortführen (Abschnitt 6).
7. **Datenschutz:** Anonymisierungen, die laut Protokoll seitdem stattfanden, erneut anwenden.
8. **Abschluss:** alle Anmeldungen der Firma beenden, Wartungsmodus aus, Eintrag im Änderungsprotokoll und in `protokoll.log`.

Schlägt ein Schritt nach 4 fehl, bleibt die Firma gesperrt. Dann die Sicherheitskopie über „Weitere Sicherungen“ oder die Konsole zurückspielen.

| Stand der Sicherung | Verhalten |
|---|---|
| gleich | zurückspielen |
| älter als das Programm | zurückspielen, danach laufen die fehlenden Migrationen |
| neuer als das Programm | Ablehnung: erst das Programm aktualisieren |

## 5. Oberfläche

Grundsatz: **Der Benutzer weiß jederzeit, was sein Eingriff bewirkt.** Sichern, Wiederherstellen und Zurückholen laufen in einem Fenster (`BackupDialogComponent`): vorher, währenddessen (nicht schließbar), danach.

- `/datensicherung`: „Auf diesen PC sichern …“, gesicherte Stände, fehlende Dokumente.
- `/datensicherung/technik` („Weitere Sicherungen“): Sicherungen auf dem Server, Hochladen, Sperre aufheben, Programm- und Datenbankstand. Löschen gibt es bewusst nicht.
- **Datenbank aktualisieren** gibt es wie im Vorbild auch für den Administrator der Firma (`POST /api/system/update-database`, nur die eigene Datenbank), außerdem für den Betreiber (Betreiber-Oberfläche). Beides läuft über `DatabaseUpdater`: Sicherung → Wartungsmodus → Migrationen → Wartungsmodus aus. Der Befehl `tenant:migrate` sichert **nicht** selbst; beim Deploy übernimmt das das Skript (Abschnitt 7).
- Beide Seiten bleiben für Administratoren auch im Wartungsmodus erreichbar.

## 6. GoBD: Belegnummern und Änderungsprotokoll

Eine Rückspielung setzt die Datenbank auf einen früheren Stand. Drei Dinge werden deshalb **nicht** zurückgesetzt:

- **Nummernkreise** (`DocumentNumbers`): Es gilt immer der weiter fortgeschrittene Stand. Eine schon vergebene Rechnungsnummer wird nie ein zweites Mal vergeben.
- **Änderungsprotokoll** (`LogKeeper`): Spätere Einträge bleiben erhalten, die Rückspielung selbst wird eingetragen.
- **Archivierte PDFs und E-Rechnungen**: werden nie gelöscht und nie überschrieben, auch wenn der Stand sie nicht kennt.

**Was bleibt:** Belege, die nach dem gesicherten Zeitpunkt festgeschrieben wurden, fehlen danach im Programm, in der Nummernfolge entsteht eine Lücke. Sie werden vorher und nachher mit Nummer genannt und stehen im Protokoll. Eine Rückspielung im laufenden Betrieb ist eine Notfallmaßnahme und gehört in die Verfahrensdokumentation.

## 7. Zeitplan

`routes/console.php`: 02:30 Uhr `backup:create --type=automatisch`, 03:00 Uhr `backup:prune` (Europe/Berlin). Das läuft **nur mit einem Cronjob**, jede Minute: `php <backend>/artisan schedule:run`. Er ist noch einzurichten.

**Vor einem Deploy:** `deploy/deploy.ps1` ruft nach dem Einspielen des Codes und vor den Migrationen `php artisan backup:create --type=deploy` auf: zentrale Datenbank und alle aktiven Firmen. Scheitert eine Sicherung, bricht es ab, bevor eine Datenbank geändert ist; der Wartungsmodus bleibt an. Außerdem schreibt es `build-info.json` (Git-Stand, Zeitpunkt) für die Anzeige „Programmstand“. Wer Migrationen auf dem Server von Hand startet, sichert vorher mit demselben Befehl.

## 8. Konsolenbefehle

```
php artisan backup:create [--type=manuell|automatisch|deploy] [--tenant=<firma>] [--zentral]
php artisan backup:prune [--tenant=<firma>] [--zentral]
php artisan backup:restore --tenant=<firma>                     # Sicherungen auflisten
php artisan backup:restore <datei> --tenant=<firma> [--force]   # zurückspielen
php artisan backup:restore <datei> --zentral                    # zentrale Datenbank (nur hier möglich)
php artisan backup:restore --maintenance-off --tenant=<firma>   # Sperre aufheben
```

**Umzug auf einen anderen Server:** `--andere-herkunft` nimmt auch Sicherungen mit fremder Unterschrift an. Nur für Dateien aus einer eigenen Installation: Sie enthalten Datenbankbefehle. Felder, die mit einem anderen `APP_KEY` verschlüsselt sind, werden dabei geleert und müssen neu eingetragen werden.

## 9. Sicherheit und Grenzen

- Nur Administratoren. Eine Sicherung enthält alle Kundendaten und die Passwort-Hashes.
- Jede Firma hat eigenen Ordner, eigene Sperre, eigenen Wartungsmodus und eigenes Protokoll. Eine Datei einer anderen Firma oder eine veränderte Datei wird abgelehnt.
- **`APP_KEY` getrennt aufbewahren.** Nach einem Wechsel den alten in `APP_PREVIOUS_KEYS` eintragen, sonst gelten alte Sicherungen als fremd.
- Der PC-Ordner ist nicht verschlüsselt und gehört auf ein verschlüsseltes Laufwerk.
- Dokumente, die nach der letzten Sicherung auf den PC entstanden, sind bei einem Serverausfall verloren.
- Zu große Dateien zum Hochladen (PHP-Grenze) legt der Betreiber direkt in den Ordner der Firma.

## 10. Abweichungen vom Vorbild

| Vorbild (MSS) | Hier | Warum |
|---|---|---|
| Eine Datenbank, ein Ordner, ein Wartungsmodus | Alles **je Firma**; dazu die zentrale Datenbank (Rückspielung nur über die Konsole) | Mehrere Firmen mit eigener Datenbank |
| Prüfsummen, jede Sicherung wird angenommen | Zusätzlich Unterschrift und Firmenkennung | Keine Firma darf Daten einer anderen oder veränderte Dateien einspielen |
| Umzug über die Oberfläche | Nur Konsole mit `--andere-herkunft` | Folge der Unterschrift |
| Nummernkreise und Protokoll werden zurückgesetzt, Warnung nur geplant | Beides wird fortgeführt, fehlende Belege werden genannt | GoBD |
| Dokumente ohne Eintrag werden nach 14 Tagen gelöscht | Bleiben immer | Aufbewahrungspflicht |
| Löschregister `privacy_erasures` | Anonymisierungen aus dem Änderungsprotokoll | Das Protokoll übersteht hier die Rückspielung |
| Logo wird überschrieben | Dateiname mit Prüfsumme, alte Logos bleiben | Ein alter Stand findet sein Logo wieder |
| Sitzungen und Zwischenspeicher leeren | Anmelde-Token der Firma löschen | Token-Anmeldung; der Zwischenspeicher gehört allen Firmen |
| Export ohne gemeinsame Transaktion | In einer Transaktion | Zusammenhängende Belege aus demselben Augenblick |
| Automatische Sicherung läuft immer | Pausiert im Wartungsmodus | Ein halber Stand soll keine guten Sicherungen verdrängen |
| Fehlermeldungen nennen technische Ursache | Alltagsdeutsch mit Lösung, Technik nur im Protokoll | Regel dieses Projekts |
| Größe entscheidet, ob ein Dokument im Ordner stimmt | Weicht sie ab, entscheidet die Prüfsumme | Auf dem Server fehlende Dateien melden Größe 0 |
| `<dialog>`, Aufgabe im Dashboard, Namen mit `mss` | ng-bootstrap-Fenster, Kachel, neutrale Namen | Bausteine und Arbeitsnamen-Regel dieses Projekts |
| Eigener Befehl `backup:list` | `backup:restore` ohne Dateinamen | Ein Befehl weniger |

**Tests:** `BackupTest`, `BackupDocumentTest`, `BackupTenancyTest`, Frontend `pages/backup/*.spec.ts`.
