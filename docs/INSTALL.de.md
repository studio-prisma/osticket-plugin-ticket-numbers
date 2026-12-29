# Installation

Die Reihenfolge zählt. Brich ab, wo ein Schritt es sagt.

1. **Sichern:** die Datenbank und die sechs Dateien aus `core-patch/old-ticket-numbers.patch`.
2. **Kern-Patch prüfen**, im osTicket-Hauptordner: `patch -p1 --dry-run --fuzz=0 < old-ticket-numbers.patch`. Abbruch, wenn ein Teil nicht passt: Deine osTicket-Version weicht von der getesteten ab.
3. **Anwenden:** derselbe Befehl ohne `--dry-run`. Ohne Plugin ändert der Patch nur, dass die Agentensuche auch vollständige Nummern mit Buchstaben findet und solche Aufgabennummern sortiert.
4. **Entpacken** nach `include/plugins/`, sodass `include/plugins/ticket-numbers/plugin.php` existiert.
5. **Installieren:** Admin-Panel, Verwalten, Plugins, Neues Plugin hinzufügen, Ticket Numbers. Plugin aktivieren.
6. **Instanz anlegen**, Formate prüfen, Kürzel eintragen, speichern, Instanz aktivieren. Ab jetzt bekommen neue Tickets neue Nummern.

## Smoke-Test

| Schritt | Erwartet |
|---|---|
| Ticket in einer Abteilung mit Kürzel anlegen | `SRV-27-0001` |
| In eine andere verschieben | Neues Kürzel, gleiche Ziffern, interne Notiz |
| Alte Nummer in die Agentensuche eingeben | Das Ticket |
| Als Kunde mit Adresse und alter Nummer öffnen | Zugang wie bisher |
| Dasselbe mit fremder Adresse | Abgelehnt |

## Notausschalter und Entfernen

- **Sofort:** leere Datei `DISABLED` im Plugin-Ordner anlegen. Neue Tickets bekommen wieder osTicket-Nummern, vorhandene bleiben.
- **Entfernen:** Plugin deaktivieren, Ordner löschen, die sechs Kerndateien zurückspielen. Tickets behalten ihre Nummern, alte lösen nicht mehr auf.
- Zähler und alte Nummern bleiben in der Konfigurationstabelle unter `studio-prisma.ticket-numbers`. Eine Neuinstallation zählt dort weiter.

Ein osTicket-Update überschreibt die gepatchten Dateien. Danach den Patch erneut anwenden.
