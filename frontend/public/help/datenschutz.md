# Datenschutz und Aufbewahrung {#datenschutz}

Dieses Thema beschreibt, was die Software für Auskunft und Löschung personenbezogener Daten tut. Es ist keine Rechtsberatung. Klären Sie Fristen und Einzelfälle mit Ihrem Steuerberater und Ihrem Datenschutzbeauftragten.

## Auskunft: Daten exportieren {#export}

Verlangt ein Kunde Auskunft über seine gespeicherten Daten, öffnen Sie den Kunden und wählen in der rechten Spalte unter **Datenschutz** die Taste **Daten exportieren (Auskunft)**. Sie erhalten eine Datei mit:

- den Stammdaten des Kunden,
- allen Ansprechpartnern und Adressen,
- dem Änderungsverlauf (welche Ereignisse wann stattgefunden haben).

Der Export steht Administrator, Disponent und Buchhaltung zur Verfügung. Jeder Export wird im [Änderungsprotokoll](#protokoll) festgehalten.

## Löschung: Anonymisieren {#anonymisieren}

Verlangt ein Kunde die Löschung, benutzen Sie **Anonymisieren (Löschung)** in der rechten Spalte unter **Datenschutz**. Das dürfen **Administrator und Buchhaltung**, und es ist **nicht rückgängig zu machen**. Vor der Ausführung erscheint eine Bestätigung.

Dabei werden entfernt:

- Name, Anrede, E-Mail (auch die für Rechnungen), Telefon, Mobil, Webseite, USt-IdNr., Adresse und Notizen des Kunden,
- alle Ansprechpartner und zusätzlichen Adressen.

Es bleiben bestehen:

- die **Kundennummer** und die **Debitorennummer**, denn Rechnungen müssen sie aufbewahren,
- an den Belegen der **Versandverlauf** der E-Mails mit Adresse, Betreff und Text,
- der Datensatz selbst, als archivierter Kunde mit dem Namen „Anonymisiert“.

Im Änderungsprotokoll wird nur festgehalten, **dass** anonymisiert wurde, nicht welche Werte vorher darin standen.

> Wichtig: Das Änderungsprotokoll ist absichtlich unveränderlich. Ältere Einträge, die vor der Anonymisierung durch Änderungen entstanden sind, können frühere Feldwerte (zum Beispiel einen alten Ort) enthalten. Ob das mit Ihrer Aufbewahrungspflicht und der Löschpflicht vereinbar ist, klären Sie bitte mit Ihrem Datenschutzbeauftragten.

Ältere [Datensicherungen](/hilfe/datensicherung) enthalten die Daten noch, auf dem Server höchstens 90 Tage lang. Wird ein älterer Stand wiederhergestellt, anonymisiert die Software den Kunden danach von selbst erneut.

## Änderungsprotokoll {#protokoll}

Die Software führt ein Protokoll darüber, wer wann was geändert hat:

- Anlegen, Ändern und Löschen von Kunden, Ansprechpartnern, Adressen, Benutzern und Einstellungen, jeweils mit **altem und neuem Wert**,
- Anmeldungen, Abmeldungen und fehlgeschlagene Anmeldeversuche, mit IP-Adresse und Browser,
- Datenexporte und Anonymisierungen.

Passwörter werden nie ins Protokoll geschrieben. Einträge im Protokoll können **weder geändert noch gelöscht** werden. Das ist eine Anforderung der GoBD an die Nachvollziehbarkeit. Auch wenn ein früherer Stand [wiederhergestellt](/hilfe/datensicherung#wiederherstellen) wird, bleibt das Protokoll vollständig.

## Aufbewahrung von Rechnungen {#aufbewahrung}

Buchführungsunterlagen und Rechnungen müssen in Deutschland nach den gesetzlichen Fristen aufbewahrt werden. Deshalb:

- werden Kunden **archiviert statt gelöscht**,
- bleiben **Kunden- und Debitorennummer** auch nach einer Anonymisierung erhalten,
- werden Belegnummern [lückenlos](/hilfe/einstellungen#nummern-regeln) vergeben.

Die genauen Fristen nennt Ihnen Ihr Steuerberater.
