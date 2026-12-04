# Olympra — DESIGN.md

Olympra is een Nederlandstalige beheerwerkruimte voor infrastructuur, applicaties en operationele taken. Schermen gebruiken donkere blauwgrijze oppervlakken, compacte informatieblokken en een mintaccent voor navigatie, focus en primaire acties. Gebruik bij nieuw frontendwerk de werkruimte en het dichtstbijzijnde bestaande scherm als uitgangspunt.

## Bronnen in de repository

| Bestand | Wat je daar terugvindt |
| --- | --- |
| [Werkruimte in Blade](portal/resources/views/filament/pages/workspace.blade.php) | Zijbalk, bovenbalk, serverzoekveld, hoofdinhoud en live meldingen |
| [Olympra JavaScript](portal/public/js/olympra.js) | Schermen, herbruikbare bouwstenen zoals `emptyState()` en `statusTag()`, acties en interactiestaten |
| [Statusdashboard in Vue](portal/resources/js/status.ts) | Monitorfilters, statuskaarten en meetgeschiedenis. Na bronwijzigingen bouw je de meegeleverde bundel met `npm --prefix portal/resources/js ci` en `npm --prefix portal/resources/js run build`. |
| [Werkruimte-CSS](portal/public/css/olympra.css) | Kleuren, typografie, componentklassen en responsieve regels |
| [Inlog-CSS](portal/public/css/brand.css) | Filament-inlogkaart, achtergrond en merkkleuren |

## Kleur en typografie

Gebruik bestaande CSS-variabelen en componentklassen. De waarden hieronder komen uit de huidige werkruimte.

| Rol | Variabele of waarde |
| --- | --- |
| Achtergrond werkruimte | `#0b131c` |
| Zijbalk | `#0b151e` |
| Paneelvlak | `--panel` · `#101c26` |
| Paneelrand | `--line` · `#233441` |
| Hoofdtekst | `--ink` · `#edf3f7` |
| Ondersteunende tekst | `--muted` · `#91a4b5` |
| Focus en actieve navigatie | `--brand-accent` via `--accent`, met `#79e0c5` als terugvalwaarde voor dat token |
| Primaire knop | `--brand-primary` · terugvalwaarde `#85dfc4` |
| Tekst op primaire knop | `--brand-primary-text` · terugvalwaarde `#10261f` |

De werkruimte gebruikt Inter met systeemlettertypen als terugval. De basis is 14 px, de paginatitel 28 px, sectiekoppen 15 px en subkoppen 13 px. Bedieningslabels en tabeltekst zijn compacter. Maak technische metadata ondergeschikt en geef lange waarden zoals hostnamen en digests ruimte om af te breken.

## Indeling en componenten

- **Werkruimte.** Gebruik de bestaande zijbalk met gegroepeerde navigatie en gemarkeerde actieve bestemming. De vaste zijbalk is standaard 250 px breed. De sticky bovenbalk bevat het kruimelpad en serverzoekveld. Zet titel, eventuele korte toelichting en pagina-acties in `.page-heading`.
- **Panelen en statistieken.** Gebruik `.panel` voor een samenhangende sectie. De standaardradius is 12 px en de binnenruimte 24 px. Gebruik `.section-heading` voor de sectietitel met bijbehorende actie en `.stats-grid` met `.stat-card` voor kerngetallen. De bestaande merkachtergrond is terug te vinden op de overzichtshero en de inlogpagina.
- **Tabellen en filters.** Houd filters bij de lijst waarop ze werken, zoals bij de VM-inventaris. Gebruik tabelkoppen en de bestaande `.scroll`-container voor brede tabellen. Plaats rijacties bij het object waarop ze van toepassing zijn. Gebruik `.empty-state` voor een lege lijst met een korte kop en uitleg.
- **Knoppen en formulieren.** Geef de belangrijkste actie in de betreffende context `.primary`. Hergebruik `.button` voor links met knopvorm en `.icon-button` voor compacte pictogramacties met een toegankelijke naam. Gebruik `.field` met een gekoppeld label en `.form-actions` voor bedieningsknoppen. Volg bij VM-formulieren de bestaande groepering met `.vm-section`.
- **Status en feedback.** Gebruik `statusTag()` of het bestaande statuselement van het scherm. Bij monitoring gebruikt `.monitor-state` groen voor beschikbaar, rood voor uitval, geel voor in afwachting, blauw voor onderhoud en grijs voor gepauzeerd of onbekend. Toon een tekstlabel naast het kleurverschil. Gebruik de bestaande laadindicator met tekst en het live statusgebied voor korte terugkoppeling. Houd een fout die om actie vraagt zichtbaar bij het betreffende onderdeel.
- **Serverdetails en taken.** Volg het bestaande serveroverzicht voor identiteit, status en tabbladen. Toon recente taken bij de server en gebruik de bestaande taakweergave voor voortgang en uitvoer.
- **Inloggen.** Gebruik Filament voor het formulier en de bestaande inlogstijl voor de donkere kaart op de observatoriumachtergrond. De kaart staat vanaf 64 rem rechts. Merkaanpassingen lopen via de bestaande `--brand-*`-variabelen.

## Smalle schermen en toegankelijkheid

- Vanaf 1150 px en smaller wordt de werkruimte compacter. Vanaf 850 px en smaller verhuist de zijbalk achter de menuknop en gaat het statistiekenraster naar twee kolommen. Vanaf 550 px en smaller verkleint de paginamarge, verdwijnt het kruimelpad uit de bovenbalk en stapelen de VM-filters.
- Houd de pagina zelf vrij van horizontale scroll. Laat brede tabellen binnen hun eigen container scrollen en laat acties en lange labels waar nodig afbreken.
- Behoud de skiplink, zichtbare toetsenbordfocus en de toestanden `aria-current` en `aria-expanded` bij navigatie. Gebruik Nederlandse labels die het doel van de actie of het veld beschrijven. Volg de bestaande instellingen voor minder beweging en transparantie.

## Controle bij een nieuw scherm

1. Kies een bestaand scherm met dezelfde taak. Gebruik de VM-inventaris voor filterbare lijsten, serverdetails voor objectbeheer en monitoring voor operationele statussen.
2. Hergebruik de bestaande componentklassen en helpers. Voeg een variant toe bij de gedeelde stijl als meerdere schermen hetzelfde patroon nodig hebben.
3. Controleer op breed en smal scherm. Loop met het toetsenbord door de primaire route en controleer de toepasselijke laad-, lege, fout- en successtaten.
