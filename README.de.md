# Ticket Numbers für osTicket

Ticket- und Aufgabennummern, die etwas aussagen, nach einer Vorlage deiner Wahl: Kürzel der Abteilung, Jahr und ein Zähler, der jeden Januar neu beginnt.

```
{DEPT}-{YY}-{NNNN}         SRV-27-0123       IDEA-27-0124
{TICKET}-T{NNN}            SRV-27-0123-T001  (Aufgaben an einem Ticket)
{DEPT}-T{YY}-{NNNN}        SRV-T27-0045      (andere Aufgaben)
{DEPT}-{SLA}-{YY}-{NNN}    SRV-PRO-27-007
```

Zieht ein Ticket in eine andere Abteilung um, ändert sich nur das Kürzel: Aus `ALR-27-0125` wird `SRV-27-0125`. Die Aufgaben des Tickets ziehen mit. Alte Nummern funktionieren weiter.

[English version](README.md)

## Voraussetzungen

- osTicket 1.18.x (getestet: 1.18.5), PHP 8.0 oder neuer (getestet: 8.4)
- Schreibzugriff auf die osTicket-Dateien für den Kern-Patch (sechs Dateien, optional, aber empfohlen)

## Installation

[docs/INSTALL.de.md](docs/INSTALL.de.md). Notausschalter: eine Datei namens `DISABLED` im Plugin-Ordner.

## Variablen

| Variable | Wert | Ändert sich später? |
|---|---|---|
| `{DEPT}` | Kürzel der Abteilung | beim Verschieben |
| `{TOPIC}` | Kürzel des Hilfethemas (nur Tickets) | mit dem Thema |
| `{SLA}` | Kürzel des SLA-Plans (nur Tickets) | mit dem SLA-Plan |
| `{SOURCE}` | Kürzel der Quelle: Web, E-Mail, Telefon, API, Sonstige (nur Tickets) | mit der Quelle |
| `{TICKET}` | Ganze Nummer des Tickets (nur Aufgaben an einem Ticket) | mit der Ticketnummer oder an einem anderen Ticket |
| `{YY}` `{YYYY}` `{MM}` | Jahr und Monat der Erstellung | nie |
| `{N}` bis `{NNNNNNNN}` | Zähler mit mindestens so vielen Stellen, immer am Ende | nie |

Fester Text: Buchstaben A-Z und Bindestriche. Eine Nummer hat höchstens 20 Zeichen.

## Einstellungen

| Einstellung | Standard | Bedeutung |
|---|---|---|
| Tickets | `{DEPT}-{YY}-{NNNN}` | Format für Tickets. Leer: osTicket-Nummern |
| Tasks on a ticket | `{TICKET}-T{NNN}` | Aufgaben an einem Ticket, je Ticket gezählt. Leer: gleiches Format wie andere Aufgaben |
| Tasks without a ticket | `{DEPT}-T{YY}-{NNNN}` | Aufgaben ohne Ticket. Leer: osTicket-Nummern |
| Counter restarts | jedes Jahr | Jedes Jahr, jeden Monat oder nie, getrennt für Tickets und Aufgaben ohne Ticket |
| Internal note | an | Notiz an Ticket oder Aufgabe, wenn sich die Nummer ändert |
| Codes | leer | 2 bis 6 Buchstaben A-Z je Abteilung, Hilfethema, SLA-Plan und Quelle. Ohne Kürzel gilt die osTicket-Nummer |

## Funktionsweise

- **Ein Zähler für alle Kürzel.** `27-0123` gibt es nur einmal. Deshalb kann das Kürzel wechseln, ohne dass Nummern kollidieren.
- **Die Nummer steht direkt nach dem Speichern fest**, bevor die erste Mail rausgeht.
- **Alte Nummern** liegen in der Konfigurationstabelle von osTicket. Der [Kern-Patch](core-patch/old-ticket-numbers.patch) löst sie auf: Findet osTicket nichts zu einer Nummer, fragt es das Plugin. Das gilt für den Ticketzugang der Kunden, `[#Nummer]` im Mailbetreff, die Agentensuche nach Tickets und Aufgaben und Plugins, die `Ticket::lookupByNumber()` oder `Task::lookupIdByNumber()` nutzen. Alle Zugriffsprüfungen bleiben im Kern und laufen wie bisher.
- **Eine Aufgabe, die an ein anderes Ticket wandert,** bekommt dort die nächste Nummer.
- **Ein anderes Format oder Kürzel** gilt für neue Tickets. Vorhandene und alte Nummern funktionieren weiter.
- **Bei Fehlern** bleibt die Nummer, wie sie war, und im Systemprotokoll steht eine Warnung.

Alle Regeln und Grenzfälle: [docs/SPEC.md](docs/SPEC.md) (englisch).

## Bekannte Grenzen

- Bestehende Tickets behalten ihre Nummer, auch beim Umzug, bis du sie [umstellst](docs/INSTALL.de.md#bestehende-tickets-umstellen).
- Ohne Kern-Patch finden alte Nummern nichts. Antworten per Mail werden trotzdem über die Message-ID zugeordnet.
- Die Suchvorschläge vergleichen ab dem Anfang der Nummer. Für die letzten Ziffern allein Enter drücken.
- In 20 Zeichen müssen Ticketnummer und Aufgabenzähler passen. Mit den Standardformaten gehen Kürzel bis 5 Buchstaben.
- Ein Nummernformat am Hilfethema wird ersetzt, sobald das Plugin eine Nummer vergibt.
- Beim Löschen einer Abteilung verschiebt osTicket die Tickets, ohne Plugins zu informieren. Sie behalten ihr Kürzel bis zum nächsten Umzug.
- Das Jahr richtet sich nach der Zeitzone von PHP.

## Lizenz

GPL-2.0-or-later, siehe [LICENSE](LICENSE).
