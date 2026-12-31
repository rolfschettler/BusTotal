# Streckenplanung {#strecken}

Hier berechnen Sie eine Tour: **Strecke**, **Fahrzeit** und den **zeitlichen Ablauf mit den gesetzlichen Pausen und Ruhezeiten**. Den Bereich sehen Administrator und Disponent. Die Berechnung ist eine **Planungshilfe** und ersetzt keine Auswertung des Fahrtenschreibers. Eine berechnete Tour können Sie im [Tour-Archiv speichern](#tour-archiv) und später wieder laden.

## Eine Tour berechnen {#streckenplanung}

**Aufbau der Seite:** Links stehen die Eingaben (Route und Fahrt), darunter bleibt **Strecke berechnen** immer sichtbar. Rechts steht die **Karte** und nach der Berechnung darunter das **Ergebnis** mit den Reitern **Zeitplan** und **Abschnitte**. Die Tasten **Vorlage laden**, **Als Vorlage speichern** und **Angebot erstellen** stehen oben rechts.

1. **Von:** Schreiben Sie den Startort, zum Beispiel „88400 Biberach“ oder „Ulm Hbf“. Ihr Text bleibt so stehen, wie Sie ihn eingegeben haben, und er ist auch der **Name des Halts** im Tour-Archiv, im Angebot und im PDF. Drücken Sie danach <kbd>Enter</kbd> oder klicken Sie neben dem Feld auf **Ort suchen**: Sie sehen die Treffer des Ortsdienstes und wählen den richtigen. **So empfehlen wir es für jeden Ort**, denn die Suche findet nicht immer beim ersten Treffer das Gemeinte ([Ort wählen](#ort-waehlen)). Vom Ortsdienst kommt nur die Lage. Welcher Ort gilt, steht unter dem Feld („Gefundener Ort“). Wählen Sie nichts aus, sucht die Berechnung den Ort selbst. Passen mehrere Orte, fragt sie nach.
2. **Nach:** Genauso das Ziel.
3. **Über** (freiwillig): Mit **Zwischenhalt (über)** kommt ein weiteres Ortsfeld dazu, so oft Sie wollen. Mit den Pfeilen ändern Sie die Reihenfolge, mit dem Kreuz entfernen Sie einen Halt. **Tauschen** vertauscht Von und Nach. Mit **Hin und zurück** fährt die Tour am Ende zum Start zurück. Ist ein **Betriebshof** angegeben, fährt der Bus von dort anschließend weiter zum Betriebshof (Nach → Von → Betriebshof, als Leerfahrt). Ab **zwei Zwischenhalten** können Sie **Reihenfolge der Zwischenhalte optimieren** anhaken: Die Software ordnet die Über-Orte so, dass die Fahrzeit am kürzesten ist (Von und Nach bleiben stehen), und zeigt die neue Reihenfolge in den Feldern. Das Kästchen ist immer zu sehen, bei weniger als zwei Zwischenhalten ausgegraut. Haben Sie zwei oder mehr Zwischenhalte und nicht optimiert, zeigt die Seite nach **Ihrer eigenen Berechnung** (nicht bei einer geladenen Tour) unter dem Ergebnis einen **Tipp** („Sollte die Route nicht Ihren Vorstellungen entsprechen, versuchen Sie eine Optimierung der Zwischenstopps“) mit der Taste **Optimieren und neu berechnen**. Danach steht dort, ob die Reihenfolge geändert wurde oder schon die kürzeste war.
4. **Fahrzeugtyp und Anzahl** (freiwillig): Sie planen mit „Doppeldecker“ oder „Kleinbus“ und der Zahl der Busse. Das konkrete Fahrzeug wählt der Disponent erst kurz vor der Fahrt. Der Typ bestimmt die Preise im Angebot.
5. **Bestimmtes Fahrzeug** (freiwillig): Bei der Route werden Höhe, Breite, Länge und Gewicht des Fahrzeugs beachtet (zum Beispiel niedrige Brücken). Wählen Sie eines, wird sein Typ als Fahrzeugtyp übernommen. Fehlen beim Fahrzeug Maße oder Gewicht, weist die Seite darauf hin; die Route wird dann ohne diese Grenzen berechnet. Mit Fahrzeug erscheinen außerdem die **Fahrzeugkosten** (Kilometer mal Kostensatz des Fahrzeugs).
6. **Abfahrt** (freiwillig): Mit Datum und Uhrzeit zeigt der Zeitplan echte Zeitpunkte, ohne Abfahrt den Versatz seit Beginn („+4:30“).
7. **Strecke berechnen** (oder <kbd>Enter</kbd> in einem Ortsfeld, für das schon ein Ort gilt). Dafür genügen **Von** und **Nach**.

Ein eindeutiger Ort, der schon einmal gesucht wurde, wird sieben Tage lang nicht erneut gesucht: Der Browser merkt ihn sich. Das schont das Tageskontingent des Routing-Dienstes. Groß- und Kleinschreibung, doppelte Leerzeichen und ein Komma oder Punkt am Ende spielen dabei keine Rolle.

Die Karte zeigt die Orte (A = Von, Zahlen = Über, Z = Nach) und die berechnete Strecke. Ändern Sie danach etwas an der Eingabe (zum Beispiel einen Halt), werden Zahlen und Zeitplan blass und mit einem Hinweis als **veraltet** gekennzeichnet. Sie berechnen mit **Strecke berechnen** neu. Klicken Sie stattdessen gleich auf **Als Vorlage speichern** oder **Angebot erstellen**, fragt ein Dialog, ob die Strecke zuerst neu berechnet werden soll. Ohne Ihr Ja wird nie neu berechnet und nie ein veraltetes Ergebnis gespeichert.

Über **Von** wählen Sie den [Betriebshof](#betriebshof). **Aufenthalte und lange Tage** sind unten in der Route eingeklappt.

## Den richtigen Ort wählen {#ort-waehlen}

Die Ortssuche arbeitet mit dem Text, den Sie eingeben. Ist der Ort **eindeutig**, wird er übernommen. **Passen mehrere Orte**, zum Beispiel bei „Neustadt“ oder „Biberach“, wird nicht gerechnet: Unter dem Feld öffnet sich die Liste mit den passenden Treffern, und Sie wählen den richtigen. Dasselbe geschieht, wenn der Dienst die **Hausnummer** oder den **Ortsteil** nicht kennt.

**So vermeiden Sie Rückfragen:** Schreiben Sie die Postleitzahl dazu. „88400 Biberach“ ist eindeutig, „Biberach“ nicht. Bei Zielen im Ausland hilft das Land („Villach, Österreich“). Ohne Land werden deutsche Orte bevorzugt. Gesucht wird nur in Europa. Heißt ein Ortsteil wie eine Stadt, gilt die Stadt: Schreiben Sie für den Ortsteil die Gemeinde oder die Postleitzahl dazu („Ulm, Greifenstein“).

Bei einem Dorf ist der gefundene Ort manchmal der Mittelpunkt der Gemeinde, der abseits im Wald liegen kann. Neben jedem Ortsfeld steht deshalb die Taste **Ort suchen**. Am sichersten wählen Sie jeden Ort gleich nach der Eingabe:

1. Ort eingeben, dann <kbd>Enter</kbd> oder **Ort suchen**: Es erscheinen bis zu acht **Treffer** des Ortsdienstes, die passenden stehen oben. Der Ort, der gerade gilt, hat ein Häkchen.
2. Kennt der Dienst Ihre Adresse nicht, ändern Sie im kleinen **Suchfeld** der Auswahl den Text, zum Beispiel auf einen **Bahnhof, See oder Ortsteil in der Nähe**, und klicken **Suchen**.
3. Wählen Sie den richtigen Treffer mit der Maus oder mit den <kbd>Pfeiltasten</kbd> und <kbd>Enter</kbd> (<kbd>Esc</kbd> schließt die Liste). Übernommen wird dessen **Lage**, der **Name** im Feld bleibt Ihr Text. Der Cursor springt ins nächste Ortsfeld; im letzten berechnet <kbd>Enter</kbd> die Strecke.

Ihre Wahl gilt für **diese Planung** und wird mit ihr gespeichert. In einer neuen Planung wählen Sie bei demselben Text erneut. Hat die Berechnung die Liste geöffnet, stehen dort nur die passenden Orte; **Suchen** zeigt alle Treffer. Unter dem Feld steht immer, welcher Ort gefunden wurde („Gefundener Ort“). Ist er gelb markiert, passt er offensichtlich nicht zu Ihrer Eingabe: Dann schreiben Sie genauer oder wählen einen anderen Treffer.

## Betriebshof und Leerfahrten {#betriebshof}

Über dem Feld **Von** steht in einem Satz, wo der Bus startet und endet. Meist passt das schon. Mit **Ändern** legen Sie fest, ob und von welchem Betriebshof gefahren wird. Mit **Kein Betriebshof** beginnt die Tour direkt bei „Von“. Wählen Sie einen, stehen darunter zwei Häkchen:

- **Leerfahrt zum Abholort** (vom Betriebshof zu „Von“)
- **Leerfahrt nach Hause** (vom letzten Ort zum Betriebshof)

Die Zeile **Fahrtweg** zeigt das Ergebnis, zum Beispiel „Von → Nach → Betriebshof“. Fahrten vom und zum Betriebshof sind **Leerfahrten**, also ohne Fahrgäste. Sie werden getrennt ausgewiesen („davon Leerfahrt“), weil sie in der Kalkulation anders behandelt werden. Auf der Karte trägt der Betriebshof ein „H“.

Bei einer **neuen Strecke einer Reise** ist passend zur Art vorgewählt:

| Art | Fahrtweg |
|---|---|
| Hinfahrt | Betriebshof → Von → Nach |
| Rückfahrt | Von → Nach → Betriebshof |
| **Nur hin** oder **Nur zurück** bei „Neue Fahrt“ und in einer Reise | Betriebshof → Von → Nach → Betriebshof, die Leerfahrt zählt im Preis mit |
| Ausflug vor Ort | Von → Nach (kein Betriebshof) |

Sie können jede Vorgabe ändern.

Die Betriebshöfe Ihrer Firma pflegt der Administrator unter [Einstellungen › Betriebshöfe](/hilfe/einstellungen#betriebshoefe). Das Feld bietet sie zur Auswahl an, der **Standard** ist schon vorgewählt. Ihre Koordinaten sind gespeichert, beim Berechnen wird dafür nichts gesucht. Für eine einzelne Tour gibt es **Anderer Ort …**: Der Text wird beim Berechnen gesucht und nicht gespeichert.

## Aufenthalt und „Fahrer frei“ {#aufenthalt}

Unter **Aufenthalte und lange Tage** steht in Stunden und Minuten, wie lange der Bus an einem Ort steht:

- **Zeit zum Einsteigen:** vom Eintreffen am Abholort bis zur Abfahrt. Sie zählt als **Arbeitszeit** des Fahrers. Steht die Abfahrt beim Kunden im Fahrtauftrag, rechnet {{app}} die Zeit selbst aus.
- **Aufenthalt am Zwischenhalt:** tragen Sie selbst ein.
- **Aufenthalt am Ziel:** Bei **Hin und zurück** ergibt er sich aus **Tag** und **Abfahrt** der Rückfahrt (höchstens 30 Tage). Ohne Abfahrtszeit der Hinfahrt tragen Sie die Dauer selbst ein.

Mit **Der Fahrer hat in dieser Zeit frei** zählt ein Aufenthalt **ab 45 Minuten als Lenkpause** und **ab 11 Stunden** (Übernachtung) **als Tagesruhezeit**, zum Beispiel während die Gäste eine Stadtführung haben. Ohne Haken zählt er als Arbeitszeit.

## Pausen und Ruhezeiten {#lenkzeiten}

Die Planung rechnet nach der Verordnung (EG) Nr. 561/2006 mit der einfachen, sicheren Auslegung:

- Nach spätestens **4,5 Stunden Lenkzeit** folgt eine **Pause von 45 Minuten** am Stück. Die erlaubte Teilung in 15 und 30 Minuten wird nicht ausgenutzt; das ist die Reserve für Verzögerungen.
- Pro Tag sind höchstens **9 Stunden** Lenkzeit erlaubt. Mit **Lange Tage** erlauben Sie an den ersten ein oder zwei Tagen 10 Stunden (je Woche höchstens zweimal).
- Danach folgt die **Tagesruhezeit von 11 Stunden**. Ein Arbeitstag mit Lenken, Pausen und Halten dauert höchstens 13 Stunden.

Der **Zeitplan** zeigt jeden Abschnitt: Fahrt, Pause, Halt und Ruhezeit, gegliedert nach Tagen. Die Kennzahl „Fahrtage“ zählt nur Tage, an denen gefahren wird. Tagespauschale und Übernachtung im Angebot rechnen dagegen alle Tage von der Abfahrt bis zur Rückkehr.

> **Nicht geprüft** werden die Wochenlenkzeit (56 Stunden), die Doppelwoche, die Wochenruhezeit, die verkürzte Tagesruhezeit und mehrere Fahrer. Dauert eine Tour länger als 6 Tage oder lenkt der Fahrer mehr als 56 Stunden, erscheint ein Hinweis. Ob eine Tour wirklich zulässig ist, klären Sie fachlich ab (Entwurf zur Prüfung durch den Auftraggeber).

## Vorlagen: Tour speichern und wiederverwenden {#tour-archiv}

Eine berechnete Tour können Sie als **Vorlage** im **Tour-Archiv** ablegen und wiederverwenden. Das spart die Eingabe und die Berechnung. Eine Vorlage ist unabhängig von Reisen und Belegen: Ändern Sie sie, bleibt jede Reise, wie sie ist.

**Speichern:** Oben rechts steht **Als Vorlage speichern** (oder <kbd>Strg</kbd>+<kbd>S</kbd>). Eine Tour braucht dafür zwei Halte, oder einen Halt und einen Betriebshof der Firma (Betriebshof → Halt → Betriebshof); sonst bleibt die Taste gesperrt, und ein Angebot entsteht ohne Archiv. Beim Speichern öffnet sich ein Fenster mit dem **Namen der Vorlage**: „Von – Nach“ ist vorgeschlagen, Sie können ihn ändern; <kbd>Enter</kbd> speichert. Bei einer geladenen Vorlage steht dort ihr Name. Das Angebot und eine neue Reise heißen automatisch „Von – Nach“, bei einer geladenen Vorlage wie diese, solange Von und Nach unverändert sind. Gespeichert werden die Halte (mit Aufenthalt und „Fahrer frei“), die berechnete Strecke mit Zeitplan und **Linie auf der Karte**, die Fahrtart sowie Fahrzeugtyp und Anzahl. **Nicht** gespeichert werden die Abfahrtszeit und ein bestimmtes Fahrzeug, denn beides gehört zur einzelnen Fahrt. Ein „anderer Ort“ als Betriebshof wird ebenfalls nicht mitgespeichert, wohl aber ein Betriebshof Ihrer Firma.

**Laden:** Oben rechts öffnet **Vorlage laden** die Liste. Suchen Sie nach dem Namen oder nach einem Ort (am Wortanfang, die Treffer sind markiert) und klicken Sie **Laden**. Die Planung füllt sich mit allen Angaben und zeigt das gespeicherte Ergebnis sofort, **ohne neue Berechnung**. Die Abfahrt ist danach leer, weil eine Tour keinen Termin hat. Tragen Sie die neue **Abfahrt** ein und berechnen Sie neu, wenn Sie Uhrzeiten und die Zuschläge für Wochenende und Feiertag brauchen.

**Ändern:** Haben Sie eine geladene Vorlage verändert, speichert **Vorlage speichern** sie unter demselben Namen. Der kleine Pfeil daneben öffnet **Unter neuem Namen speichern**: Die geladene Vorlage bleibt unverändert, die Strecke wird als zweite angelegt (heißt sie noch gleich, bekommt sie den Zusatz „(Kopie)“). Ändern Sie Von oder Nach, schlägt die Software unter dem Namen einen neuen Namen vor, den Sie mit **Als Namen übernehmen** annehmen können. Ein selbst gewählter Name wird nie überschrieben. **Verlassen Sie die Seite** mit einer Eingabe, die noch nicht gespeichert ist, fragt die Software vorher nach.

**Die Tasten zur Strecke:** **Strecke berechnen** steht unten in der Eingabespalte und bleibt beim Rollen sichtbar, Meldungen erscheinen direkt darüber. Oben rechts stehen **Vorlage laden**, **Neu beginnen** (leert die Seite, gespeicherte Vorlagen bleiben erhalten), **Als Vorlage speichern** und **Angebot erstellen** (wählbar nach der Berechnung). Die hervorgehobene Taste zeigt den nächsten Schritt. Die Orte der Halte werden nie erneut gesucht.

## Das Tour-Archiv als Liste {#tour-archiv-liste}

Alle gespeicherten Touren sehen Sie im Menü unter **Tour-Archiv**. Die Liste zeigt je Tour den Namen, die Strecke (Von → Nach, Zahl der Zwischenhalte, Rückfahrt), Kilometer, Lenkzeit und Tage, Fahrzeuge (Anzahl und Typ), die Fahrtart und in wie vielen [Reisen](/hilfe/belege#reisen) die Tour verwendet wird. Die neueste Änderung steht oben.

- **Suchen:** Das Suchfeld trifft den Namen am Wortanfang und die Orte am Anfang des Ortsnamens, die Treffer sind markiert (zum Beispiel „Wien“ oder „Salz“).
- **Öffnen:** Ein Klick auf den Namen oder das Symbol links öffnet die Tour in der Streckenplanung, mit allen Angaben und dem gespeicherten Ergebnis. Dort ändern Sie sie und speichern mit **Vorlage speichern** oder legen mit **Unter neuem Namen speichern** eine zweite an.
- **Löschen** (Administrator und Disponent): Das Papierkorb-Symbol entfernt die Tour nach einer Rückfrage. Eine Tour, die in einer Reise verwendet wird, trägt stattdessen ein Schloss und lässt sich nicht löschen. Belege, die eine Tour schon enthalten, bleiben unverändert, weil sie ihre Fahrtbeschreibung selbst tragen.
- **Neue Tour:** „Neue Tour planen“ führt in die Streckenplanung. Touren entstehen dort, nicht in der Liste.

## Angebot aus der Tour {#angebot-aus-tour}

Dies ist der schnelle Weg für eine einzelne Fahrt. Für eine Reise mit mehreren Strecken planen Sie besser Strecke für Strecke auf der Reise, siehe [Strecke für eine Reise planen](#strecke-fuer-reise). Ein Angebot zum **Festpreis** legen Sie mit [Neue Fahrt](/hilfe/fahrten#neue-fahrt) an.

Die Fahrt wird **nach gefahrenen Kilometern** abgerechnet: Der Preis im Angebot ist vorläufig, siehe [Festpreis oder nach Kilometern](/hilfe/belege#preisart).

Nach der Berechnung legt **Angebot erstellen** (oben rechts) aus der berechneten Tour ein Angebot als [Entwurf](/hilfe/belege#entwurf-und-festschreiben) an und öffnet es. Die Positionen schlägt die Software aus den [Preisen](/hilfe/einstellungen#preise) vor: Fahrstrecke, Fahrerzeit, Tagespauschale, Übernachtung und, falls nötig, ein Ausgleich auf den Mindestpreis.

- **Zusammensetzung:** Unter jeder Position steht, wie sich ihre Menge ergibt, zum Beispiel „5,94 Std. Lenkzeit laut Planung × 2 Fahrer“ oder „2 Nächte × 2 Fahrer“. Wollen Sie es anders berechnen, ändern Sie Menge oder Preis im Entwurf von Angebot, Auftrag oder Rechnung. Ändern Sie die Menge, entfällt die Angabe, denn sie würde nicht mehr stimmen.
- **Fahrtart:** Vor dem Erstellen wählen Sie die **Fahrtart** (bei der Strecke). **Angebot erstellen** öffnet ein Fenster mit **Feiertage in** (vorbelegt: Betriebssitz) und **Zuschlag**. Vorbelegt ist Gelegenheitsverkehr (Charter, Ausflug, Gruppenfahrt) mit dem Regelsatz. Bei **Linienverkehr** oder **Schülerfahrt** gilt der ermäßigte Satz aus den [Einstellungen](/hilfe/einstellungen#preise-steuersatz), aber nur bis 50 km. Ist die Fahrt länger, erscheint ein Hinweis (bei Fahrten ins Ausland zählt nur der Inlandsteil). Alle Positionen des Angebots tragen die Fahrtart, auch die Zuschläge. Mehr unter [Fahrtart und Steuersatz](/hilfe/belege#fahrtart).
- **Wochenende und Feiertag:** Hat die Tour einen Starttermin, setzt die Software die [Zuschläge](/hilfe/einstellungen#preise-zuschlaege) für Samstag, Sonntag und Feiertag selbst, je Tag nach den Sätzen in den Einstellungen. **Feiertage in** wählt das Bundesland, nach dem die Feiertage gelten. Vorbelegt ist das Bundesland Ihres Betriebssitzes. Ändern Sie es, wenn die Fahrt in einem anderen Land liegt. Ohne Starttermin gibt es keine automatischen Zuschläge.
- **Zuschlag (%):** Hier tragen Sie von Hand einen weiteren Zuschlag auf die Summe ein, zum Beispiel für Besonderheiten. Er erscheint als eigene Position und kommt zu den automatischen Zuschlägen hinzu.
- **Anzahl Fahrer:** Fahren zwei Fahrer mit, wählen Sie **2**. Fahrerzeit und Übernachtung zählen dann für beide, die Tagespauschale bleibt einmal je Bus. Wer fährt, teilt die Dispo später im Fahrtauftrag ein. Bei einem Festpreis gibt es das Feld nicht, dort ist die Besatzung im Preis enthalten.
- **Ausland:** Setzen Sie das Häkchen, wenn die Fahrt über die Grenze geht. Nach der Fahrt sind dann die Kilometerstände an der Grenze Pflicht.
- **Fahrzeugtyp:** Er ist Pflicht. Es gelten die [Preise des gewählten Fahrzeugtyps](/hilfe/einstellungen#preise-fahrzeugtyp), soweit für den Typ welche hinterlegt sind, sonst die Standardpreise. Wählen Sie ein bestimmtes Fahrzeug, wird dessen Typ vorgeschlagen.
- **Anzahl:** Fahren mehrere Busse, bekommt jeder dieselbe Strecke und eigene Positionen im Angebot. Fährt einer anders, ändern Sie seine Strecke auf der Reise, siehe [Fahrt nach Strecke](/hilfe/fahrten#nach-strecke).
- **Reise und Tour:** Mit dem Angebot entsteht eine [Reise](/hilfe/belege#reise) mit dieser einen Strecke. Die Strecke merkt sich die berechnete Tour selbst. **Angebot erstellen** legt im **Tour-Archiv nichts an**, auch nicht, wenn Sie Fahrzeugtyp oder Anzahl umgestellt haben. Ins Archiv kommt eine Tour nur mit **Als Vorlage speichern**.
- **Kunde:** Den Kunden wählen Sie im geöffneten Angebot.
- **Nur Zahlen:** Zum Server gehen nur Kilometer, Lenkzeit, Zahl der Tage, Start- und Endzeit, das Bundesland, Fahrzeugtyp und Anzahl (und ein gewähltes Fahrzeug, daraus nimmt der Server sonst den Typ), nicht die Route und nicht die Orte. Der Betreff nennt Start und Ziel der Fahrt.
- **Maut** und Besonderheiten fehlen: Fügen Sie sie im Angebot als eigene Position hinzu.
- Alle Positionen lassen sich im Entwurf ändern. Das Ergebnis ist ein Vorschlag, kein verbindlicher Preis.
- Wurde die Eingabe nach der Berechnung geändert, fragt **Angebot erstellen**, ob die Strecke zuerst neu berechnet werden soll (der Preis käme sonst von der alten Strecke). Antworten Sie mit „Neu berechnen und Angebot erstellen“, rechnet die Software neu und legt das Angebot an. Mit „Abbrechen“ passiert nichts. Fahrtart, Zuschlag und Feiertage lassen sich auch nach einer Änderung weiter einstellen.

## Strecke für eine Reise planen {#strecke-fuer-reise}

Bei einer **einzelnen Fahrt nach Strecke** planen Sie je Bus eine Strecke. Oben steht dann, für welchen Bus Sie planen. Den Ablauf zeigt [Fahrt nach Strecke](/hilfe/fahrten#nach-strecke).

Die Strecken einer Reise planen Sie **von der Reise aus**: **Fahrt hinzufügen** und **Nach Strecke** öffnet die Streckenplanung für die neue Fahrt, der **Stift** eine vorhandene. Wie Sie Fahrten sammeln, steht unter [Reise: Fahrten sammeln](/hilfe/fahrten#reise-sammeln).

- Die Art steht mit der Fahrt fest. Beim **Ausflug vor Ort** ist kein Betriebshof vorgewählt.
- Darunter geben Sie die Route ein oder holen sie mit **Vorlage laden** aus dem Tour-Archiv. Bei **Angaben zur Strecke** stehen Bezeichnung (wird aus „Von – Nach“ vorgeschlagen), Zuschlag und Fahrzeuge, bei **Werte für den Preis** Kilometer, Fahrzeit und Tage.
- **Speichern** legt die Strecke auf der Reise an und führt dorthin zurück. Ist sie noch nicht berechnet, fragt die Software, ob sie das jetzt tun soll. **Abbrechen** verwirft die Eingabe. Ins Tour-Archiv kommt nur etwas mit **Als Vorlage speichern**.
- **Aus der freien Planung:** **Angebot erstellen** legt eine einzelne Fahrt mit dieser Strecke an. Weitere Strecken hat sie nicht. Gehört eine frei berechnete Strecke zu einer bestehenden Reise, speichern Sie sie **als Vorlage** und laden sie auf der Reise unter **Strecke hinzufügen** mit **Vorlage laden**.

Siehe [Mehrere Fahrten in einer Reise](/hilfe/belege#mehrere-strecken).

## Wenn etwas nicht klappt {#fehler}

- **Die Suche findet den falschen Ort oder nichts:** Die Ortssuche arbeitet mit den Namen aus OpenStreetMap. Bahnhöfe finden Sie meist mit der Abkürzung („Ulm Hbf“, „München Hbf“), nicht mit „Hauptbahnhof“. Ein Hotel oder eine Straße suchen Sie mit Ort („Hotel Bayerischer Hof München“, „Münsterplatz, Ulm“). Mit Postleitzahl und vollem Ortsnamen trifft die Suche am sichersten („88400 Biberach an der Riß“). Steht unter dem Feld der falsche Ort, ändern Sie den Text und berechnen neu.
- **„Zwischen den Orten wurde keine Route gefunden“:** Mit den Maßen des gewählten Fahrzeugs ist ein Ort nicht erreichbar, zum Beispiel hinter einer niedrigen Unterführung (so geschehen am Bahnhofsvorplatz München mit 3,65 m Höhe). Wählen Sie einen Ort in der Nähe, etwa einen Busparkplatz, oder ein anderes Fahrzeug.
- **„Für einen der Orte wurde keine befahrbare Straße in der Nähe gefunden“:** Wählen Sie den Ort genauer (zum Beispiel eine Adresse statt eines Gebiets).
- **„Die Streckenplanung ist noch nicht eingerichtet“:** Beim Betreiber fehlt der Zugang zum Routing-Dienst. Bitte den Betreiber informieren.
- **„Das Tageskontingent des Routing-Dienstes ist aufgebraucht“:** Der Dienst hat Obergrenzen je Tag. Sie werden nach Mitternacht (UTC, also um 1 Uhr bzw. im Sommer um 2 Uhr deutscher Zeit) zurückgesetzt. Bis dahin funktionieren Orte, die schon einmal gesucht wurden, weiter.
- **„Der Routing-Dienst ist gerade ausgelastet“** oder **„Zu viele Anfragen“:** Eine Minute warten und noch einmal berechnen.

> Die **Fahrzeit** stammt aus dem Lkw-Profil des Routing-Dienstes und kann von der Fahrt mit einem Reisebus abweichen. Vergleichen Sie die Werte mit echten Fahrten.

**Quellen:** Ortssuche © openrouteservice by HeiGIT, Daten von OpenStreetMap, Who's On First und GeoNames. Lage der Postleitzahlen: [GeoNames](https://www.geonames.org), Lizenz [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/), je Postleitzahl zusammengefasst.
