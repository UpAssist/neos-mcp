# Claude koppelen aan Neos – handleiding voor redacteuren

Met de AI-assistent werk je in Claude aan de content van je website. Je vraagt bijvoorbeeld "Maak een nieuwsbericht over de opening van onze nieuwe vestiging" of "Controleer de teksten op de contactpagina op spelfouten", en Claude doet het werk in Neos.

Je hoeft je geen zorgen te maken dat er iets ongemerkt live gaat:

- Claude werkt met **jouw eigen Neos-account**. Wat jij in Neos niet mag aanpassen, kan Claude ook niet aanpassen.
- Alle wijzigingen komen eerst in **jouw eigen AI-werkruimte**. Daar kijk je ze na voordat ze op de website verschijnen.
- Claude publiceert alleen als **jij daar uitdrukkelijk om vraagt**.

## Wat heb je nodig?

- **Een Neos-account met toegang tot de AI-assistent.** Je beheerder zet dit voor je aan. In Neos zie je dan onder **Beheer** het onderdeel **AI-assistent**. Zie je dat niet, vraag dan je beheerder om toegang.
- **Een Claude-account.** Je kunt koppelen vanuit claude.ai in de browser, vanuit de app Claude Desktop of vanuit Claude Code.
- **Werk je met een Claude Team- of Enterprise-account?** Dan moet een Owner van jullie Claude-organisatie de connector eerst voor de organisatie toevoegen. Daarna koppelt iedereen hem met het eigen Neos-account.

## Stap 1: de connector-URL opzoeken

1. Log in bij Neos.
2. Ga naar **Beheer → AI-assistent**.
3. Kopieer de **Connector-URL** met de knop **Kopieer**. De URL eindigt op `/neos/mcp/server`.

Op dezelfde pagina staan de stappen hieronder ook kort beschreven.

![De module AI-assistent in Neos, met de connector-URL en je verbindingen](images/editor-guide/module.png)

## Stap 2: koppelen

### In claude.ai of Claude Desktop

1. Open Claude en ga in de zijbalk naar **Plugins**. Zie je dat niet, kijk dan onder **Customize → Connectors**: Claude past de namen van menu's af en toe aan.
2. Klik rechtsboven op **Add** en kies **Add custom connector**.

   ![In Claude onder Plugins: het menu Add met "Add custom connector"](images/editor-guide/claude-add-menu.png)

3. Geef de connector een herkenbare naam, bijvoorbeeld de naam van je website, en plak de connector-URL.

   ![Het venster "Add custom connector" met een naam en de connector-URL](images/editor-guide/claude-add-dialog.png)

4. Klik op **Continue**. Krijg je daarna een knop **Connect** te zien, klik daar dan op.
5. Er opent een pagina van je eigen website. Log zo nodig in met je Neos-account.

   ![De inlogpagina van Neos](images/editor-guide/login.jpg)

6. Je ziet de vraag **AI-assistent koppelen**: Claude wil namens jou werken op de website. Kies **Toestaan**.

   ![De vraag "AI-assistent koppelen" met de knoppen Weigeren en Toestaan](images/editor-guide/consent.png)

Je bent terug in Claude en de connector staat aan. Je kunt nu in een gesprek om hulp vragen bij je website.

### In Claude Code

1. Voer in een terminal dit commando uit. Vervang `<naam>` door een naam naar keuze en `<connector-URL>` door de URL uit stap 1:

   ```
   claude mcp add --transport http <naam> <connector-URL>
   ```

2. Start Claude Code en typ `/mcp`.
3. Kies de connector. In je browser opent de inlogpagina van Neos; log in en kies **Toestaan**.

## Werken met Claude

Vraag in gewone taal wat je wilt. Een paar voorbeelden:

- "Welke pagina's staan er onder Nieuws?"
- "Maak onder Nieuws een pagina 'Open dag 14 maart' met een korte introductie en een tekstblok over het programma."
- "Herschrijf de introductie op de homepage zodat hij korter en vriendelijker is."
- "Zet de Engelse vertaling van de pagina Over ons klaar."
- "Upload deze foto en zet hem bij het bericht over de open dag."
- "Wat heb je tot nu toe veranderd?"

Tips:

- **Wees concreet.** Noem de pagina, de plek op de pagina en wat er moet veranderen.
- **Vraag om een overzicht** van de wijzigingen voordat je gaat nakijken.
- Claude kan je om bevestiging vragen voordat het iets in Neos doet. In de instellingen van de connector in Claude bepaal je zelf welke acties altijd mogen en voor welke Claude het eerst vraagt.

### Meerdere websites

- **Eén Neos met meerdere websites:** je hebt één connector nodig. Zeg tegen Claude op welke website je wilt werken, bijvoorbeeld "Werk op de website van de webshop". Claude kan je ook laten zien welke websites er zijn.
- **Meerdere losse Neos-installaties:** elke installatie heeft een eigen connector-URL. Koppel ze allemaal apart, elk met een eigen naam, zodat jij en Claude ze uit elkaar kunnen houden. Je logt bij elke website in met het account van die website.

## Stap 3: wijzigingen nakijken en publiceren

Alles wat Claude verandert, staat in jouw **AI-werkruimte**. Die werkruimte heet *AI – je naam*. Alleen jij kunt hem openen.

1. Ga in Neos naar **Beheer → Werkruimten**.
2. Open bij **AI – je naam** de beoordeling. De knop heet in Neos 8 **Herziening** en in Neos 9 **Controleer**.
3. Bekijk per wijziging wat er veranderd is.
4. **Publiceer** wat goed is en **verwerp** wat niet goed is.

Zo ziet dat eruit in Neos 9:

![De lijst met werkruimten in Neos 9, met bij "AI – Rita Redacteur" de knop Controleer](images/editor-guide/workspaces-neos9.png)

![De beoordeling van de AI-werkruimte in Neos 9: per wijziging de oude en de nieuwe waarde](images/editor-guide/review-neos9.png)

<details>
<summary>Zo ziet het eruit in Neos 8</summary>

![De lijst met werkruimten in Neos 8, met bij "AI – Rita Redacteur" de knop Herziening](images/editor-guide/workspaces-neos8.png)

![De beoordeling van de AI-werkruimte in Neos 8](images/editor-guide/review-neos8.png)

</details>

Je kunt Claude ook vragen om te publiceren, bijvoorbeeld "Publiceer de wijzigingen op de pagina Open dag". Claude doet dat alleen als je er zelf om vraagt. Om te mogen publiceren heb je in Neos zelf ook het recht nodig om live te zetten.

Belangrijk:

- **Kies de AI-werkruimte niet als je eigen werkruimte** in de contentmodule van Neos. Wat jij zelf publiceert, komt dan in de AI-werkruimte terecht in plaats van op de website.
- **Hebben collega's intussen dezelfde pagina aangepast?** Wie het laatst publiceert, wint. Kijk daarom na voordat je publiceert. Lukt publiceren niet omdat de wijzigingen botsen met wat al live staat, vraag Claude dan om de werkruimte bij te werken (alleen in Neos 9). Claude laat eerst zien welke wijzigingen botsen en gooit pas iets weg als jij daarom vraagt.

## Wat Claude wel en niet doet

- Claude kan pagina's en content lezen, aanmaken, aanpassen, verplaatsen en verwijderen, vertalingen klaarzetten en afbeeldingen uploaden, voor zover jouw rechten in Neos dat toestaan.
- **Afbeeldingen en bestanden die Claude uploadt, staan meteen in de Media-module.** Ze gaan niet via je AI-werkruimte: collega's zien ze direct, en wie de link heeft, kan het bestand openen, ook als de pagina nog niet gepubliceerd is. Laat Claude dus geen vertrouwelijke bestanden uploaden.
- Claude geeft geen voorbeeldlinks van niet-gepubliceerde pagina's. Bekijk de wijzigingen in Neos.
- Wat verwijderd wordt, blijft tot je publiceert in je AI-werkruimte staan. Verwerp de verwijdering als het een vergissing was.

## Je verbindingen beheren

Onder **Beheer → AI-assistent** zie je bij **Je verbindingen** met welke Claude-apps je gekoppeld bent, sinds wanneer en wanneer ze voor het laatst gebruikt zijn.

- Kies **Intrekken** om een verbinding te verbreken. Claude heeft daarna geen toegang meer tot Neos. Wil je later weer verder, koppel dan opnieuw vanuit Claude.
- Gebruik je de koppeling een tijd niet (standaard 30 dagen), dan vraagt Claude je opnieuw in te loggen bij Neos.
- Neemt je beheerder je toegang tot de AI-assistent weg, dan werkt de koppeling meteen niet meer.

Beheerders zien via **Alle verbindingen** de verbindingen van iedereen en kunnen ze intrekken.

## Problemen oplossen

| Wat je ziet | Wat je kunt doen |
|---|---|
| Je ziet **AI-assistent** niet onder Beheer, of je krijgt **Geen toegang** | Je account heeft nog geen toegang. Vraag je beheerder om je de rol voor de AI-assistent te geven. |
| **Redacteurtoegang is niet ingeschakeld op deze site** of **niet volledig ingesteld** | De AI-assistent staat op deze website (nog) niet aan. Neem contact op met je beheerder. |
| **Tijdelijk niet beschikbaar** tijdens het koppelen | Er klopt iets niet aan de instellingen van de website. Vraag je beheerder om de controle `./flow mcp:checkEditorAccess` uit te voeren. |
| **Ongeldige aanvraag** | Het koppelen duurde te lang of de link was al gebruikt. Start het koppelen opnieuw vanuit Claude. |
| Claude zegt dat het een pagina niet mag aanpassen | Je eigen rechten in Neos laten dat niet toe. Vraag je beheerder als je denkt dat dat niet klopt. |
| Claude zegt dat de AI-werkruimte niet gebruikt kan worden of dat de database bijgewerkt moet worden | Neem contact op met je beheerder en geef de melding van Claude door. |
| Koppelen lukt niet en je komt niet op de inlogpagina van Neos | Mogelijk blokkeert een beveiligingsdienst van de website (zoals Cloudflare) Claude. Neem contact op met je beheerder. |
| Je ziet de wijzigingen niet op de website | Ze staan nog in je AI-werkruimte. Kijk ze na en publiceer ze (stap 3). |
