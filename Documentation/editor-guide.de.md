# Claude mit Neos verbinden – Anleitung für Redakteurinnen und Redakteure

Mit dem KI-Assistenten bearbeiten Sie die Inhalte Ihrer Website direkt aus Claude heraus. Sie schreiben zum Beispiel „Erstelle eine Meldung zur Eröffnung unseres neuen Standorts“ oder „Prüfe die Texte auf der Kontaktseite auf Rechtschreibfehler“, und Claude erledigt die Arbeit in Neos.

Sie müssen sich keine Sorgen machen, dass unbemerkt etwas live geht:

- Claude arbeitet mit **Ihrem eigenen Neos-Konto**. Was Sie in Neos nicht ändern dürfen, kann auch Claude nicht ändern.
- Alle Änderungen landen zuerst in **Ihrem eigenen KI-Arbeitsbereich**. Dort prüfen Sie sie, bevor sie auf der Website erscheinen.
- Claude veröffentlicht nur, wenn **Sie ausdrücklich darum bitten**.

## Was brauchen Sie?

- **Ein Neos-Konto mit Zugriff auf den KI-Assistenten.** Ihre Administration schaltet das für Sie frei. In Neos sehen Sie dann unter **Inhaltsverwaltung** den Punkt **KI-Assistent**. Sehen Sie ihn nicht, bitten Sie Ihre Administration um Zugriff.
- **Ein Claude-Konto.** Sie können sich über claude.ai im Browser, über die App Claude Desktop oder über Claude Code verbinden.
- **Arbeiten Sie mit einem Claude-Team- oder Enterprise-Konto?** Dann muss ein Owner Ihrer Claude-Organisation den Connector zuerst für die Organisation hinzufügen. Danach verbindet ihn jede Person mit dem eigenen Neos-Konto.

## Schritt 1: die Connector-URL finden

1. Melden Sie sich bei Neos an.
2. Gehen Sie zu **Inhaltsverwaltung → KI-Assistent**.
3. Kopieren Sie die **Connector-URL** mit der Schaltfläche **Kopieren**. Die URL endet auf `/neos/mcp/server`.

Auf derselben Seite sind die folgenden Schritte auch kurz beschrieben.

![Das Modul KI-Assistent in Neos, mit der Connector-URL und Ihren Verbindungen](images/editor-guide/de/module.png)

## Schritt 2: verbinden

### In claude.ai oder Claude Desktop

1. Öffnen Sie Claude und gehen Sie in der Seitenleiste zu **Plugins**. Sehen Sie das nicht, schauen Sie unter **Customize → Connectors**: Claude ändert die Namen der Menüs gelegentlich.
2. Klicken Sie oben rechts auf **Add** und wählen Sie **Add custom connector**.

   ![In Claude unter Plugins: das Menü Add mit „Add custom connector“](images/editor-guide/claude-add-menu.png)

3. Geben Sie dem Connector einen gut erkennbaren Namen, zum Beispiel den Namen Ihrer Website, und fügen Sie die Connector-URL ein.

   ![Das Fenster „Add custom connector“ mit einem Namen und der Connector-URL](images/editor-guide/claude-add-dialog.png)

4. Klicken Sie auf **Continue**. Erscheint danach eine Schaltfläche **Connect**, klicken Sie darauf.
5. Eine Seite Ihrer eigenen Website öffnet sich. Melden Sie sich bei Bedarf mit Ihrem Neos-Konto an.

   ![Die Anmeldeseite von Neos](images/editor-guide/de/login.jpg)

6. Sie sehen die Frage **KI-Assistent verbinden**: Claude möchte in Ihrem Namen auf der Website arbeiten. Wählen Sie **Erlauben**.

   ![Die Frage „KI-Assistent verbinden“ mit den Schaltflächen Ablehnen und Erlauben](images/editor-guide/de/consent.png)

Sie sind zurück in Claude und der Connector ist aktiv. Sie können jetzt in einem Chat um Hilfe bei Ihrer Website bitten.

### In Claude Code

1. Führen Sie in einem Terminal diesen Befehl aus. Ersetzen Sie `<name>` durch einen Namen Ihrer Wahl und `<connector-url>` durch die URL aus Schritt 1:

   ```
   claude mcp add --transport http <name> <connector-url>
   ```

2. Starten Sie Claude Code und geben Sie `/mcp` ein.
3. Wählen Sie den Connector. In Ihrem Browser öffnet sich die Anmeldeseite von Neos; melden Sie sich an und wählen Sie **Erlauben**.

## Mit Claude arbeiten

Sagen Sie in normaler Sprache, was Sie möchten. Ein paar Beispiele:

- „Welche Seiten gibt es unter Aktuelles?“
- „Erstelle unter Aktuelles eine Seite ‚Tag der offenen Tür am 14. März‘ mit einer kurzen Einleitung und einem Textblock zum Programm.“
- „Formuliere die Einleitung auf der Startseite kürzer und freundlicher.“
- „Bereite die englische Übersetzung der Seite Über uns vor.“
- „Lade dieses Foto hoch und füge es der Meldung zum Tag der offenen Tür hinzu.“
- „Was hast du bisher geändert?“

Tipps:

- **Seien Sie konkret.** Nennen Sie die Seite, die Stelle auf der Seite und was sich ändern soll.
- **Bitten Sie um eine Übersicht** der Änderungen, bevor Sie sie prüfen.
- Claude kann Sie um Bestätigung bitten, bevor es etwas in Neos tut. In den Einstellungen des Connectors in Claude legen Sie selbst fest, welche Aktionen immer erlaubt sind und bei welchen Claude zuerst fragt.

### Mehrere Websites

- **Ein Neos mit mehreren Websites:** Sie brauchen einen Connector. Sagen Sie Claude, auf welcher Website Sie arbeiten möchten, zum Beispiel „Arbeite auf der Website des Webshops“. Claude kann Ihnen auch zeigen, welche Websites es gibt.
- **Mehrere getrennte Neos-Installationen:** Jede Installation hat ihre eigene Connector-URL. Verbinden Sie jede einzeln, jeweils mit eigenem Namen, damit Sie und Claude sie auseinanderhalten können. Sie melden sich bei jeder Website mit dem Konto dieser Website an.

## Schritt 3: Änderungen prüfen und veröffentlichen

Alles, was Claude ändert, liegt in Ihrem **KI-Arbeitsbereich**. Dieser Arbeitsbereich heißt *AI – Ihr Name*. Nur Sie können ihn öffnen.

1. Gehen Sie in Neos zu **Inhaltsverwaltung → Arbeitsbereiche**.
2. Klicken Sie bei **AI – Ihr Name** auf **Überprüfen**.
3. Sehen Sie sich bei jeder Änderung an, was sich geändert hat.
4. **Veröffentlichen** Sie, was passt, und **verwerfen** Sie, was nicht passt.

So sieht das in Neos 9 aus:

![Die Liste der Arbeitsbereiche in Neos 9, mit der Schaltfläche Überprüfen bei „AI – Rita Redacteur“](images/editor-guide/de/workspaces-neos9.png)

![Die Prüfung des KI-Arbeitsbereichs in Neos 9: bei jeder Änderung der alte und der neue Wert](images/editor-guide/de/review-neos9.png)

<details>
<summary>So sieht es in Neos 8 aus</summary>

![Die Liste der Arbeitsbereiche in Neos 8, mit der Schaltfläche Überprüfen bei „AI – Rita Redacteur“](images/editor-guide/de/workspaces-neos8.png)

![Die Prüfung des KI-Arbeitsbereichs in Neos 8](images/editor-guide/de/review-neos8.png)

</details>

Sie können Claude auch bitten, zu veröffentlichen, zum Beispiel „Veröffentliche die Änderungen auf der Seite Tag der offenen Tür“. Claude tut das nur, wenn Sie selbst darum bitten. Zum Veröffentlichen brauchen Sie in Neos auch selbst das Recht, live zu stellen.

Wichtig:

- **Wählen Sie den KI-Arbeitsbereich nicht als Ihren eigenen Arbeitsbereich** im Inhaltsmodul von Neos. Was Sie selbst veröffentlichen, landet sonst im KI-Arbeitsbereich statt auf der Website.
- **Haben Kolleginnen oder Kollegen inzwischen dieselbe Seite geändert?** Wer zuletzt veröffentlicht, gewinnt. Prüfen Sie deshalb vor dem Veröffentlichen. Scheitert das Veröffentlichen, weil die Änderungen mit dem kollidieren, was schon live ist, bitten Sie Claude, den Arbeitsbereich zu aktualisieren (nur in Neos 9). Claude zeigt zuerst, welche Änderungen kollidieren, und verwirft erst etwas, wenn Sie darum bitten.

## Was Claude kann und was nicht

- Claude kann Seiten und Inhalte lesen, anlegen, ändern, verschieben und löschen, Übersetzungen vorbereiten und Bilder hochladen, soweit Ihre Rechte in Neos das erlauben.
- **Bilder und Dateien, die Claude hochlädt, stehen sofort in der Medienverwaltung.** Sie gehen nicht über Ihren KI-Arbeitsbereich: Kolleginnen und Kollegen sehen sie sofort, und wer den Link hat, kann die Datei öffnen, auch wenn die Seite noch nicht veröffentlicht ist. Lassen Sie Claude deshalb keine vertraulichen Dateien hochladen.
- Claude erstellt keine Vorschau-Links für nicht veröffentlichte Seiten. Prüfen Sie die Änderungen in Neos.
- Was gelöscht wird, bleibt bis zum Veröffentlichen in Ihrem KI-Arbeitsbereich stehen. Verwerfen Sie die Löschung, wenn sie ein Versehen war.

## Ihre Verbindungen verwalten

Unter **Inhaltsverwaltung → KI-Assistent** sehen Sie bei **Ihre Verbindungen**, mit welchen Claude-Apps Sie verbunden sind, seit wann und wann sie zuletzt verwendet wurden.

- Wählen Sie **Widerrufen**, um eine Verbindung zu trennen. Claude hat danach keinen Zugriff mehr auf Neos. Möchten Sie später weitermachen, verbinden Sie sich erneut aus Claude.
- Nutzen Sie die Verbindung eine Zeit lang nicht (standardmäßig 30 Tage), bittet Claude Sie, sich erneut bei Neos anzumelden.
- Entzieht Ihre Administration Ihnen den Zugriff auf den KI-Assistenten, funktioniert die Verbindung sofort nicht mehr.

Administratorinnen und Administratoren sehen über **Alle Verbindungen** die Verbindungen aller Personen und können sie widerrufen.

## Probleme lösen

| Was Sie sehen | Was Sie tun können |
|---|---|
| Sie sehen **KI-Assistent** nicht unter Inhaltsverwaltung, oder Sie bekommen **Kein Zugriff** | Ihr Konto hat noch keinen Zugriff. Bitten Sie Ihre Administration, Ihnen die Rolle für den KI-Assistenten zu geben. |
| **Der Redakteurszugang ist auf dieser Website nicht aktiviert** oder **nicht vollständig eingerichtet** | Der KI-Assistent ist auf dieser Website (noch) nicht eingeschaltet. Wenden Sie sich an Ihre Administration. |
| **Vorübergehend nicht verfügbar** beim Verbinden | Mit den Einstellungen der Website stimmt etwas nicht. Bitten Sie Ihre Administration, die Prüfung `./flow mcp:checkEditorAccess` auszuführen. |
| **Ungültige Anfrage** | Das Verbinden hat zu lange gedauert oder der Link wurde schon verwendet. Starten Sie das Verbinden erneut aus Claude. |
| Claude sagt, dass es eine Seite nicht ändern darf | Ihre eigenen Rechte in Neos erlauben das nicht. Fragen Sie Ihre Administration, wenn Sie meinen, dass das nicht stimmt. |
| Claude sagt, dass der KI-Arbeitsbereich nicht verwendet werden kann oder dass die Datenbank aktualisiert werden muss | Wenden Sie sich an Ihre Administration und geben Sie die Meldung von Claude weiter. |
| Das Verbinden klappt nicht und Sie kommen nicht auf die Anmeldeseite von Neos | Möglicherweise blockiert ein Sicherheitsdienst der Website (zum Beispiel Cloudflare) Claude. Wenden Sie sich an Ihre Administration. |
| Sie sehen die Änderungen nicht auf der Website | Sie liegen noch in Ihrem KI-Arbeitsbereich. Prüfen und veröffentlichen Sie sie (Schritt 3). |
