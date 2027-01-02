# Probe E-Mail-Versand auf dem Testserver

Stand 2027-01-02. **Gelungen:** Auf `agentur-test` (Stand `993d965`, `MAIL_LIVE=true`) kam eine echte Mail beim Empfänger und als Kopie im Archivpostfach an, vom Nutzer bestätigt.

**Noch nicht geprüft:** Port 587, Meldung bei falschem Passwort, Antwort des Empfängers, unzustellbare Adresse, Mengengrenze des Anbieters.

**Schon geprüft (ohne Anmeldung an einem Postfach):** Vom Server aus sind Port 465 und 587 nach außen offen (`mail.agenturserver.de`, `smtp.gmail.com`, `smtp.ionos.de`).

**Lokal erprobt (2027-01-01, vom Nutzer):** Mit einem echten Postfach bei `mail.agenturserver.de`, Port 465, kamen Testmail, Rechnung und Fahrtauftrag an der Testadresse an.

## Teil 1: Alles geht an Ihre Testadresse

1. **Testadresse setzen.** Im Befehl die Adresse ersetzen und in PowerShell ausführen:
   ```powershell
   ssh p576090@193.53.247.58 "cd files/bt-test/backend && echo >> .env && echo 'MAIL_TEST_TO=ihre@adresse.de' >> .env && php artisan config:cache"
   ```
2. **Postfach eintragen:** `https://firma1.bt-test.konzeptdata.de`, als Administrator anmelden, **Einstellungen › E-Mail**. Port 465, Passwort selbst eingeben, **Speichern**.
3. **Testmail senden.** Ein Fenster fragt nach der Adresse. Vorgeschlagen ist die Testadresse aus der `.env`, jede andere geht auch.
4. Dasselbe mit **Port 587** wiederholen. Server und Benutzername bleiben gleich.
5. **Einen Beleg senden:** festgeschriebene Rechnung öffnen, **Per E-Mail senden …**.
6. **Einen Fahrtauftrag senden:** ausgegebenen Auftrag öffnen, **An Fahrer senden …**.
7. **Falsches Passwort eintragen** und die Testmail senden: Die Meldung muss den Grund nennen. Danach das richtige wieder eintragen.

| Prüfen | In Ordnung |
|---|---|
| Testmail über Port 465 | |
| Testmail über Port 587 | |
| Nicht im Spam-Ordner | |
| Absendername und Umlaute richtig | |
| PDF lässt sich öffnen, Fahrtauftrag ohne Preise | |
| Im Beleg rechts: Verlauf und Häkchen „An den Kunden verschickt“ | |
| Falsches Passwort: verständliche Meldung | |

## Teil 2: Echter Versand

Im Testbetrieb geht von Belegen und Fahrtaufträgen **keine Kopie ins Archivpostfach**, nur von der Testmail.

> Ab hier gehen Mails wirklich an die eingetragenen Empfänger. Nur an eigene Adressen senden. Demo-Adressen auf `.example` lehnt das Programm ab.

1. Echten Versand einschalten:
   ```powershell
   ssh p576090@193.53.247.58 "cd files/bt-test/backend && echo >> .env && echo 'MAIL_LIVE=true' >> .env && php artisan config:cache"
   ```
2. Im Reiter **E-Mail** bei **Kopie jeder Mail an** das Archivpostfach eintragen, speichern und die Testmail an eine eigene Adresse senden. Sie muss dort **und** im Archivpostfach ankommen.
3. Einen Beleg an eine eigene Adresse bei einem **anderen Anbieter** senden. Kommt er an, und steht die Archivadresse nirgends in der Mail?
4. Auf die Mail **antworten**: Die Antwort muss im Postfach der Firma landen.
5. An eine Adresse senden, die es nicht gibt: Die Fehlermeldung des Mailservers muss im Postfach der Firma ankommen.

## Danach

- Soll der Testserver wieder nur an die Testadresse senden, in der `.env` `MAIL_LIVE=true` auf `false` ändern und `php artisan config:cache` ausführen.
- Beim Anbieter des Postfachs nachfragen, wie viele Mails je Stunde erlaubt sind.
- Ergebnis in `FAHRPLAN.md` eintragen.
