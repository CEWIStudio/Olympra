# Olympra

Bij frontendwerk lees je vóór het maken of wijzigen van een scherm of component eerst [DESIGN.md](DESIGN.md) in de hoofdmap van de repository. Volg de ontwerpregels en hergebruik de bestaande Olympra-componenten.

## Geheimen in diagnostiek

Selecteer vóór uitvoer op de bron uitsluitend de benodigde, niet-gevoelige velden. Toon nooit volledige configuraties, omgevingsvariabelen, provider_data, authenticatieheaders of ruwe containerinspecties. Behandel geneste velden zoals environment als geheim. Vergelijk geheimen op de bron en rapporteer alleen aanwezig, ontbreekt of gelijk. Geef waarden en hashes niet mee in opdrachten, foutmeldingen, chat, logs of documentatie. Controleer ook foutpaden en schakel debuguitvoer uit. Als veilige filtering niet mogelijk is, stop dan die uitlezing.
