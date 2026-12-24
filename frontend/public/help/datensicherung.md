# Datensicherung {#datensicherung}

Mit **Auf diesen PC sichern …** legen Sie alle Daten und alle archivierten Dokumente (Belege als PDF, E-Rechnungen, Logo) in einen Ordner auf Ihrem PC. Das ist ein **Stand**. Später können Sie die Daten von genau diesem Zeitpunkt wiederherstellen. Die Seite sehen nur Administratoren.

Auf dem Server liegt jedes Dokument nur einmal. Sichern Sie deshalb regelmäßig auf einen PC.

Beim Sichern und beim Wiederherstellen öffnet sich ein Fenster. Es sagt vorher, was passiert, zeigt währenddessen den Ablauf und nennt am Ende das Ergebnis.

## Auf diesen PC sichern {#auf-pc}

Das geht mit Chrome oder Edge am PC.

1. **Auf diesen PC sichern …** wählen.
2. Beim ersten Mal einen leeren Ordner auswählen, am besten auf einem verschlüsselten Laufwerk. Der Browser merkt ihn sich, fragt aber manchmal, ob er ihn weiter benutzen darf.
3. Im Fenster prüfen, was gesichert wird und wohin. Dann **Jetzt sichern**.
4. Warten, bis **Stand ist gesichert** erscheint.

An den Daten im Programm ändert sich dabei nichts. Was während des Sicherns eingegeben wird, ist erst im nächsten Stand enthalten.

Die erste Sicherung dauert am längsten. Danach lädt das Programm nur Dokumente, die im Ordner noch fehlen. Brechen Sie ab, entsteht kein neuer Stand, und die bisherigen bleiben, wie sie sind. Beim nächsten Mal geht es an dieser Stelle weiter.

Mit **Ordner ändern** wechseln Sie den Ordner, zum Beispiel auf eine zweite Festplatte. Dort beginnt die Sicherung von vorn. Ein Ordner gehört immer zu genau einer Firma.

Ändern oder verschieben Sie in dem Ordner nichts von Hand.

## Wie viele Stände bleiben {#versionen}

Im Ordner bleiben die letzten **7 Stände**. Kommt ein achter dazu, wird der älteste entfernt, aber erst, wenn der neue vollständig ist. Das Fenster nennt ihn vorher.

- Sichern Sie am selben Tag noch einmal, ersetzt der neue Stand den vom selben Tag.
- Stände, die älter als 90 Tage sind, werden beim nächsten Sichern entfernt (Datenschutz).
- Jedes Dokument liegt im Ordner nur einmal, auch wenn es zu mehreren Ständen gehört. Es wird entfernt, wenn kein Stand es mehr braucht.

Kennt der Server auffällig viele Dokumente des letzten Stands nicht mehr, fragt das Programm vor dem Sichern nach. Haben Sie nicht gerade einen älteren Stand wiederhergestellt, klären Sie zuerst die Ursache.

## Erinnerung auf der Startseite {#erinnerung}

Sieben Tage nach der letzten vollständigen Sicherung steht **Daten auf den PC sichern** auf der Startseite, aber nur bei Administratoren. Die Kachel verschwindet, sobald jemand vollständig gesichert hat. Sie gilt für alle Administratoren gemeinsam.

## Einen Stand wiederherstellen {#wiederherstellen}

Danach gelten wieder alle Daten von genau dem Zeitpunkt, der beim Stand angezeigt wird. Was seitdem eingegeben oder geändert wurde, ist dann nicht mehr enthalten, bei allen Benutzern. Die bisherigen Daten werden vorher automatisch gesichert. War es der falsche Stand, [holen Sie sie zurück](#rueckgaengig).

1. Beim gewünschten Stand **Wiederherstellen …** wählen.
2. Das Fenster nennt den Stand und die Folgen. Zur Bestätigung das Wort WIEDERHERSTELLEN eintippen.
3. **Stand wiederherstellen**. Das kann einige Minuten dauern. Lassen Sie das Fenster geöffnet.
4. Das Ergebnis lesen, dann **Zur Anmeldung**.

Danach sind alle Benutzer abgemeldet, auch Sie. Es gelten die Zugänge und Passwörter aus diesem Stand. Auf der Seite Datensicherung steht oben, wann welcher Stand wiederhergestellt wurde.

Klappt es nicht, sagt das Fenster, ob etwas geändert wurde und was zu tun ist.

### Was wird aus Rechnungen, die danach entstanden sind? {#belege}

Belege, die Sie nach dem gesicherten Zeitpunkt festgeschrieben haben, sind danach **nicht mehr im Programm**. Das Fenster nennt sie vorher mit Nummer. Öffnen Sie diese Belege vorher und speichern Sie sie als PDF, wenn Kunden sie schon haben.

- Ihre **Nummern werden nicht noch einmal vergeben**. Der nächste Beleg bekommt die nächste freie Nummer.
- Das archivierte **PDF bleibt auf dem Server** aufbewahrt.
- Das **Änderungsprotokoll bleibt vollständig**. Es zeigt auch, wer wann welchen Stand wiederhergestellt hat.

In der Nummernfolge im Programm entsteht dadurch eine Lücke. Heben Sie die Liste aus dem Fenster auf, damit Sie sie bei einer Prüfung erklären können. Wie Sie mit schon verschickten Rechnungen umgehen, klären Sie mit Ihrem Steuerberater.

Kunden, die nach dem Datenschutz anonymisiert wurden, kommen durch einen alten Stand nicht zurück. Sie werden danach von selbst erneut anonymisiert.

## Falschen Stand wiederhergestellt? {#rueckgaengig}

Die Daten von vorher sind noch da: Das Programm sichert sie vor jedem Wiederherstellen.

1. Unten auf der Seite Datensicherung **Weitere Sicherungen anzeigen** wählen.
2. Die neueste Zeile **Automatisch gesichert, bevor Daten wiederhergestellt wurden** suchen.
3. Dort **Wiederherstellen …** wählen.

Damit sind auch die Belege wieder da, die im falschen Stand gefehlt haben. Machen Sie das möglichst bald, bevor neue Eingaben dazukommen.

## Fehlende Dokumente {#fehlende-dokumente}

Fehlen auf dem Server Dokumente, steht das oben auf der Seite. Wählen Sie **Vom PC zurückholen …**. Das Programm sucht sie im Sicherungsordner, prüft sie und lädt sie hoch. Vorhandene Dokumente werden nie überschrieben.

Was auch im Ordner fehlt, wird danach mit Namen genannt.

## Weitere Sicherungen {#technik}

Unten auf der Seite Datensicherung wählen Sie **Weitere Sicherungen anzeigen**. Dort stehen die Sicherungen auf dem Server. Auch hier können Sie die Daten von genau dem angezeigten Zeitpunkt wiederherstellen.

**Nur Datenbank sichern** legt die Daten von jetzt auf dem Server ab. Das ersetzt nicht die Sicherung auf den PC.

**Sicherung hochladen …** brauchen Sie nur, wenn eine Sicherung nicht mehr in der Liste steht, Sie sie aber früher heruntergeladen haben. Der Dateiname beginnt mit `sicherung-`, die Datei liegt meist im Ordner **Downloads**. Sie kommt nur in die Liste, wiederhergestellt wird damit noch nichts. Ist sie zu groß, hilft der Betreiber.

In Chrome und Edge beginnt die Dateiauswahl in Ihrem Sicherungsordner, wenn der Browser ihn kennt. Dort liegt in `versionen` für jeden Stand ein Ordner mit der Datei `datenbank.zip`. Einfacher stellen Sie diese Stände auf der Seite Datensicherung wieder her.

## Programm und Datenbank {#datenbank}

Unten auf der Seite steht, ob die Datenbank zum Programm passt. Normalerweise steht dort **Aktuell**, und die Taste **Datenbank aktualisieren** ist gesperrt. Stehen Änderungen aus, klicken Sie darauf. Ihre Daten werden vorher automatisch gesichert. Solange ist das Programm für alle anderen in Ihrer Firma kurz gesperrt.

## Datenbanksicherungen auf dem Server {#server}

Diese Sicherungen enthalten nur die Daten. Die archivierten Dokumente liegen unabhängig davon auf dem Server und bleiben beim Wiederherstellen erhalten. Die Sicherungen entstehen jede Nacht von selbst, wenn der Betreiber das eingerichtet hat, außerdem vor jedem Wiederherstellen und bevor die Datenbank aktualisiert wird.

Von jeder Art bleiben die letzten **7**. Kommt eine neue dazu, wird die älteste derselben Art entfernt. Nach 90 Tagen wird jede Sicherung entfernt (Datenschutz). Bei hochgeladenen zählt der Tag des Hochladens. Das geschieht von selbst, Sie müssen nichts löschen.

| Wie entstanden | Bedeutung |
|---|---|
| **Von Hand gesichert** | Jemand hat auf den PC oder auf dem Server gesichert. Darunter steht, wer. |
| **Automatisch gesichert in der Nacht** | Tägliche Sicherung durch den Server. |
| **Automatisch gesichert, bevor Daten wiederhergestellt wurden** | Die Daten, die galten, bevor jemand einen Stand wiederhergestellt hat. |
| **Automatisch gesichert vor einem Programm-Update** | Die Daten, bevor eine neue Programmfassung aufgespielt wurde. |
| **Automatisch gesichert vor einem Datenbank-Update** | Die Daten, bevor die Datenbank aktualisiert wurde. |

**Herunterladen** geht in jedem Browser. Vernichten Sie heruntergeladene Dateien nach höchstens 90 Tagen. Sonst bleiben darin Personendaten erhalten, die längst gelöscht sind. Dasselbe gilt für Sicherungsordner, die Sie nicht mehr benutzen.

**Herkunft** zeigt, unter welcher Adresse die Sicherung entstanden ist. Auf einem Testrechner steht dort „Lokal“.

| Zustand | Bedeutung |
|---|---|
| **In Ordnung** | Die Sicherung ist lesbar. Vor dem Wiederherstellen wird sie vollständig geprüft. |
| **Beschädigt** | Sie kann nicht wiederhergestellt werden. |
| **Gehört nicht hierher** | Sie stammt von einer anderen Firma oder einem anderen Server oder wurde verändert. |
| **Zu neu** | Sie stammt aus einer neueren Programmfassung. Der Betreiber muss zuerst das Programm aktualisieren. |

## Sperre während des Wiederherstellens {#sperre}

Während Daten wiederhergestellt oder die Datenbank aktualisiert wird, ist das Programm für alle anderen in Ihrer Firma gesperrt. Sie sehen so lange einen Hinweis. Schlägt ein Schritt fehl, bleibt die Sperre bestehen. Stellen Sie dann einen Stand vollständig wieder her, die Sperre endet danach von selbst. **Sperre aufheben …** brauchen Sie nur, wenn der Betreiber es Ihnen sagt.
