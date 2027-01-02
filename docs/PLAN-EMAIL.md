# Plan: E-Mail-Versand

Stand 2027-01-01, **freigegeben und gebaut**, Schritte 2 bis 7. **Offen: Schritt 1**, die Probe mit einem echten Postfach auf dem Testserver. Kommt auf Wunsch des Nutzers vor Etappe 5 (Reiseleistungen, § 25 UStG).

## Ziel
Belege und Fahrtaufträge gehen mit zwei Klicks direkt aus dem Programm an Kunde oder Fahrer. Danach steht von selbst fest, was wann an wen
ging. Das Häkchen „An den Kunden verschickt“ von Hand bleibt für Post und persönliche Übergabe.

## Was heute da ist (im Code geprüft)
| Vorhanden | Folge für den Versand |
|---|---|
| Archiv-PDF jedes festgeschriebenen Belegs (`DocumentArchive::read`) | wird unverändert angehängt, nie neu erzeugt |
| E-Rechnung als XML und als ZUGFeRD-PDF (`EInvoiceService::read`, `hybridPdf`) | Anhang, wenn sie zum Beleg gehört |
| `documents.sent_at`, `sent_by`; „noch nicht verschickt“ in Liste, Reise und Startseite | der Versand setzt beides; die vorhandenen Hinweise verschwinden von selbst |
| `contact_notes` am Angebot mit Wiedervorlage nach 7 Tagen | ein verschicktes Angebot trägt sich dort selbst ein |
| `TripOrderService::printed()` nimmt „Fahrer informieren“ zurück | dasselbe beim Versand an den Fahrer |
| E-Mail-Adresse bei Kunde, Ansprechpartnern, Fahrern und Firma | Empfänger zur Auswahl |
| `service_credentials` mit verschlüsseltem Schlüssel je Firma, nie im Protokoll | Vorbild für das Postfach-Passwort |

Es fehlt: Postfach je Firma, Texte, Versandfenster, Versandprotokoll. Vor diesem Schritt gab es im Programm keine einzige E-Mail.

## Grundentscheidungen (Empfehlung)
**1. Versand über das eigene Postfach der Firma (SMTP).** Der Kunde sieht die bekannte Adresse, Antworten und Fehlermeldungen („Adresse
unbekannt“) landen im Postfach der Firma. Ein gemeinsamer Absender des Betreibers würde bei fremden Domains leicht im Spam landen.
- **Microsoft 365:** Microsoft schaltet die Anmeldung mit Benutzername und Passwort für den Versand Ende Dezember 2026 bei bestehenden Kunden
  standardmäßig ab. Deren Administrator kann sie vorerst wieder einschalten, das endgültige Ende will Microsoft in der zweiten Hälfte 2027
  nennen ([Exchange-Team, Stand laut Suche](https://techcommunity.microsoft.com/blog/exchange/updated-exchange-online-smtp-auth-basic-authentication-deprecation-timeline/4489835), vor dem Bau nachlesen).
  Firmen mit Microsoft 365 brauchen auf Dauer die Microsoft-Anmeldung (OAuth). Das wäre ein eigener Schritt, siehe Frage 1.

**2. Sofort senden, keine Warteschlange.** Der Benutzer wartet kurz und sieht, ob der Mailserver angenommen hat. Eine Warteschlange bräuchte
Cronjob und Mandantenwechsel, und ein Fehler käme erst, wenn niemand mehr hinsieht.

**3. Kein Versand ohne Klick.** Vor jedem Versand zeigt ein Fenster Empfänger, Text und Anhang. Festschreiben verschickt nie von selbst.

**4. „Verschickt“ heißt: vom Mailserver angenommen.** Ob die Mail ankam, weiß das Programm nicht. Die Hilfe sagt das.

**5. Kopie jeder Mail an ein Archivpostfach (Wunsch des Nutzers, 2027-01-01).** Ein Versand per SMTP erscheint sonst in keinem Postfach der Firma.
- Ein Feld „Kopie jeder Mail an“ in den Einstellungen, vorbelegt mit der Absenderadresse. Leer heißt: keine Kopie.
- Immer als **Blindkopie (BCC)**, nie als CC: Der Kunde sähe sonst die interne Adresse, und „Allen antworten“ ginge auch dorthin.
- Das Versandfenster nennt die Adresse als Text („Kopie an archiv@…“), dort nicht änderbar.

## Was verschickt wird
| Was | Anhang | Danach im Programm | Wer darf |
|---|---|---|---|
| Angebot | Archiv-PDF | `sent_at`; Kontakt „E-Mail, noch offen“, Nachfassen in 7 Tagen | Admin, Disponent, Buchhaltung |
| Auftragsbestätigung | Archiv-PDF | `sent_at` | wie oben |
| Rechnung, Anzahlungs-, Monats- und Stornorechnung | Archiv-PDF; mit E-Rechnung stattdessen das ZUGFeRD-PDF; bei Leitweg-ID Archiv-PDF und XML | `sent_at`, Hinweis „noch nicht verschickt“ weg | wie oben (wie heute das Häkchen) |
| Fahrtauftrag an Fahrer 1 und 2 | PDF ohne Preise, frisch erzeugt | „Fahrer informieren“ erledigt | Admin, Disponent |
| Fahrtauftrag an Fremdunternehmer | dasselbe PDF | Eintrag im Versandprotokoll | Admin, Disponent |

- Entwürfe und noch nicht ausgegebene Fahrtaufträge lassen sich nicht senden.
- Angebot und Auftragsbestätigung zeigen am Beleg „Verschickt am …“ oder „Noch nicht verschickt“. Auf der Startseite entsteht dafür keine neue Aufgabe.
- Wird ein stornierter oder ersetzter Beleg geöffnet, gibt es die Taste nur noch für den Storno- oder den neuen Beleg.

## Bedienung
**Beleg, oben rechts neben „Drucken“:** „Per E-Mail senden …“. Ist Verschicken der nächste Schritt, steht die Taste gefüllt im Kasten
„Nächster Schritt“ und nicht zusätzlich oben. Der Satz dort heißt dann „Schicken Sie die Rechnung dem Kunden“. Fahrtauftrag: „An Fahrer senden …“.

**Fenster:**
- **An:** vorbelegt, Auswahl aus Kunde und Ansprechpartnern, freie Eingabe möglich. Weitere Empfänger mit Komma.
- **Betreff und Text:** fertig ausgefüllt, für diese Mail änderbar.
- **Anhang:** Dateiname, Klick öffnet die Druckvorschau.
- **Senden** (gefüllt) und **Abbrechen**.

**Keine Sackgassen:**
- Kunde ohne Adresse: Das Feld ist leer, darunter das Häkchen „Beim Kunden speichern“.
- Postfach nicht eingerichtet: Der Administrator bekommt die Taste „E-Mail einrichten“, alle anderen den Satz, dass der Administrator es einrichten muss.
- Schon verschickt: Das Fenster nennt Tag und Empfänger. Erneut senden geht.
- Fehler beim Senden: Das Fenster bleibt mit allen Eingaben offen und nennt Grund und Lösung, zum Beispiel „Das Postfach lehnt das Passwort ab“.

**Versandverlauf** am Beleg und am Fahrtauftrag: Tag, Uhrzeit, Empfänger, Benutzer, Ergebnis.

**Einstellungen, neuer Reiter „E-Mail“ (nur Administrator):**
- *Postfach:* Absenderadresse, Absendername, Server, Port, Benutzername, Passwort, „Kopie jeder Mail an“. Das trägt der Administrator der Firma ein, nicht der Betreiber (entschieden 2027-01-01).
  Das Passwort wird nie wieder angezeigt. Taste „Testmail senden …“: Ein Fenster fragt immer nach der Adresse, vorgeschlagen ist `MAIL_TEST_TO`. Die Testmail geht immer wirklich hinaus, auch ohne `MAIL_LIVE`, sie prüft auch die Kopie.
- *Texte:* Betreff und Text für Angebot, Auftragsbestätigung, Rechnung, Anzahlungsrechnung, Stornorechnung und Fahrtauftrag, mit guter Vorgabe.
  Platzhalter wie Nummer, Anrede, Betrag und Fälligkeit werden angeklickt, nicht getippt. Darunter eine Signatur für alle.

## Technik
- **`mail_settings`** (eine Zeile je Firma): Postfach, Passwort `encrypted`, Kopie-Adresse, Signatur; ohne `Auditable`, Änderungen protokolliert der Controller ohne Passwort.
  **`mail_templates`**: Art, Betreff, Text; ohne Eintrag gilt die Vorgabe im Code.
- **`sent_mails`**: Beleg oder Fahrtauftrag, Empfänger, Betreff, Text, Anhänge (Name, SHA-256), Stand, Fehler, Benutzer, Zeit. Wird nie gelöscht. Die Anhänge selbst
  liegen bei Belegen schon im Archiv und werden nicht doppelt gespeichert.
- **`customers.invoice_email`** (freiwillig, siehe Frage 2): auch in `CustomerAnonymizer` und `DemoDataGenerator` aufnehmen.
- **`MailSender`** (einzige Stelle, die sendet), **`DocumentMail`** und **`TripOrderMail`** (Empfänger, Text, Anhang, Folgen). Laravel bringt den Versand mit, kein neues Paket.
- **Reihenfolge:** Protokollzeile „wird gesendet“ speichern, senden, dann Ergebnis und Folgen in einer Transaktion. Jeder Versand trägt eine Kennung aus dem Fenster:
  Ein Doppelklick sendet nicht zweimal. Bricht die Verbindung mitten im Senden ab, steht dort „unklar, bitte im Postfach nachsehen“.
- **Zeitgrenze** 20 Sekunden. Nur Port 465 und 587, nur verschlüsselt, keine internen Serveradressen. Begrenzung der Aufrufe wie beim Dienste-Test.

## Schutz vor versehentlichem Versand
Ein eigenes Postfach je Firma umgeht die Einstellung `MAIL_MAILER=log`. Deshalb:
- Echter Versand nur mit dem Serverschalter `MAIL_LIVE=true`, Vorgabe **aus**. Ohne ihn geht jede Mail an die Testadresse `MAIL_TEST_TO`, das Fenster sagt es deutlich. Fehlt auch diese, wird der Versand lokal nur vorgetäuscht; auf einem Produktivserver (`APP_ENV=production`) ist er gesperrt, sonst gälte eine Rechnung als verschickt, die nie hinausging.
- **Rückspielung:** Wird eine Sicherung in eine **andere** Firma zurückgespielt (Testfirma), kämen Postfach und echte Kundenadressen mit. Das Postfach-Passwort wird dann gelöscht.
  `RestoreService` löscht heute nur unlesbare Schlüssel; auf demselben Server bliebe das Passwort lesbar.
- Demokunden haben Adressen auf `.example`. Dorthin sendet das Programm nie.

## Schritte
1. **Probe auf dem Testserver:** eine Mail mit PDF über ein echtes Postfach, Port 465 und 587. Klärt, ob der Server nach außen senden darf und welche Mengengrenzen gelten. Der Punkt ist im Fahrplan offen.
2. **Postfach und Schutz:** Migrationen, Reiter „E-Mail“, Testmail, `MailSender`, Serverschalter, Rückspielung.
3. **Rechnungen senden:** Fenster, Anhänge mit E-Rechnung, Protokoll, `sent_at`, Kasten „Nächster Schritt“. Danach ist der größte Nutzen da.
4. **Angebot und Auftragsbestätigung:** Kontakt und Nachfassen, Anzeige „Verschickt am …“.
5. **Fahrtauftrag an Fahrer und Fremdunternehmer.**
6. **Texte je Firma** mit Platzhaltern und Signatur. Bis dahin gelten die Vorgaben.
7. **Abschluss:** Hilfe (`belege.md`, `fahrten.md`, `einstellungen.md`, `funktionen.md`), alle Stellen mit „Es wird nichts verschickt“ anpassen, `UMBENENNUNG.md`, `DEPLOY.md`, `VERKAUFSARGUMENTE.md`, Durchgang aus Sicht von Büro, Dispo und Fahrer.

Nach jedem Schritt: Tests, Prüfung im Browser, Commit.

## Tests
- Der Anhang ist Byte für Byte das Archiv-PDF; stimmt die Prüfsumme nicht, wird nichts gesendet.
- E-Rechnung: ZUGFeRD im Normalfall, PDF und XML bei Leitweg-ID, nur PDF ohne E-Rechnung.
- Lehnt der Mailserver ab: kein `sent_at`, kein Kontakt, Fehler im Protokoll. Doppelklick: eine Mail.
- Ohne `MAIL_LIVE` verlässt keine Mail an Kunden oder Fahrer den Server (Ausnahme: die Testmail an die eingetippte Adresse). Nach Rückspielung in eine andere Firma ist das Passwort weg.
- Kopie geht als BCC, im Kopf der Kundenmail steht sie nicht; ohne Eintrag keine Kopie. Ohne `MAIL_LIVE` geht auch keine Kopie hinaus.
- Passwort in keiner Antwort, keinem Protokoll, keiner Fehlermeldung. Firma A sendet nie über das Postfach von Firma B.
- Rollen; Entwurf und nicht ausgegebener Auftrag werden abgelehnt.
- Bedientests für Fenster, Beleg und Fahrtauftrag (`testing/page.ts`).

## Annahmen
- Für den Versand einer Rechnung als einfaches PDF genügt, dass der Kunde seine Adresse genannt hat und nicht widerspricht. Ein eigenes Feld „Zustimmung“ (Idee in `loesungskonzept-abrechnung.md`) entfällt. Auf die Prüfliste für den Steuerberater.
- Beim Anonymisieren eines Kunden bleibt das Versandprotokoll zu Belegen stehen, so wie heute das Archiv-PDF. Auf dieselbe Prüfliste.

## Bewusst nicht enthalten
- Mahnungen, automatische Erinnerungen, Serienmails, Empfang von Mails, Lesebestätigung.
- Monatsrechnungen gesammelt in einem Rutsch: erst einzeln, bei Bedarf später.
- „Passwort vergessen“ und Einladung neuer Benutzer: Diese Mails kommen vom Betreiber, nicht von der Firma, und brauchen ein eigenes Postfach auf dem Server. Guter nächster Schritt danach.

## Fragen an den Nutzer (nach den Empfehlungen gebaut, 2027-01-01)
1. **Nutzen die ersten Kunden Microsoft 365?** Wenn ja, kommt die Microsoft-Anmeldung als eigener Schritt nach Schritt 3 dazu. Empfehlung: erst mit normalem Postfach bauen.
2. **Eigene Adresse für Rechnungen beim Kunden** (zum Beispiel `rechnung@firma.de`)? Empfehlung: ja, ein freiwilliges Feld. Sonst müsste das Büro sie jedes Mal auswählen.
