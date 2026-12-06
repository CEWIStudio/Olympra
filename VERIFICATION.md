# Olympra — verificatie

Bijgewerkt op 22 november 2026, Windows-werkplek. De definitieve applicatie is
**Laravel/PHP met Filament**. Het eerdere Node-prototype is gearchiveerd en zit
niet in het installatiepakket.

## Centrale Traefik/cloudflared-routering en beschikbaarheid 0.22.0

- Definitieve volledige PHP 8.6-suite: **242 tests geslaagd, 2269 assertions**. Na de laatste wijziging die niet-geheime account-/zone-IDs zichtbaar houdt, is de routingtestset opnieuw geslaagd. Pint en JavaScript-syntax gecontroleerd. **32 ops/Python-tests geslaagd**, inclusief zes echte bestand-/protocoltests van de edge-helper. ShellCheck op warning-niveau geslaagd voor de nieuwe installatiehulp.
- Routingtests dekken stackgebonden rechten zonder hosttoegang, unieke domeinen, verboden namespaces/regexinjectie, expliciete publicatie, geteste instellingen, weigeren van een gewijzigde edge- of backendidentiteit en gescheiden interne/externe beschikbaarheid. Intern werkt zonder Cloudflare; extern vraagt centrale toestemming. Omschakelen naar intern past een bestaande route direct toe en houdt de laatst bevestigde externe keuze zichtbaar als de write mislukt. De tunnelwizard weigert de interne poort als oorsprong.
- Verhuisproeven controleren routebevestiging vóór databasecutover, behoud van bronkoppeling bij fout, veilige herhaling met een nieuwe versie en herstel naar het bronadres. Afronden en herstellen gebruiken één exclusieve lock. Gewijzigde bron-/doeladressen worden geweigerd. De feitelijke SSH-/Docker-verhuizing is niet uitgevoerd.
- Cloudflare HTTP-fakes controleren behoud van bestaande tunnelregels en globale opties, account-/zonebinding, tijdelijke bearercredential zonder opslag, één wildcard/CNAME, geen herhaalde write bij passende bestaande toestand, weigeren van conflicterende DNS en gedetecteerde gelijktijdige configuratiewijziging. De productie-API heeft hier geen door ons gebruikte atomaire compare-and-swap; wijzig de tunnel niet tegelijk in het dashboard tijdens de eenmalige voorbereiding. Geen echte Cloudflare-writes uitgevoerd.
- De echte Python-helper schrijft geldige JSON als YAML, atomair via os.replace met versie-/checksumcontrole. Getest: juiste Host/entrypoint/backend, herhaalbaarheid, verhuizing, oude versies afwijzen, externe entrypoint bij intern omschakelen verwijderen, netwerk-/poort-/path-/domeininjectie afwijzen en vreemde/aangepaste routebestanden behouden. Bestandsproeven draaiden op Windows; Linux-flock, Linux-eigendom/permissies en OpenSSH forced-command zijn niet werkelijk uitgevoerd.
- Browser onder de lokale PHP 8.6-server met echte lokale login en nagebootste nieuwe externe writes: centrale routingpagina, blijven tonen van ingestelde IDs, wissen tijdelijk token, intern als standaard, domein-/mode-payload, externe naar interne status, bestaande stack-/verhuisflows, kijkgebruiker en mobiele breedte geslaagd. Screenshots `verification/olympra-routing-settings.png` en `verification/olympra-stack-internal-routing.png`. Nieuwe routemigraties uitgevoerd op de lokale preview-SQLite-database.
- **Niet uitgevoerd:** echte edge-installatie, Docker-mount/file-providerwatch, Linux-rechten, cloudflared-configuratiepropagatie, publieke DNS/TLS/Cloudflare Access, interne DNS/hosts/firewall en echte netwerkbereikbaarheid. Routebestand bevestigd betekent geen applicatiebeschikbaarheids- of TLS-test. Deployment-VM- en LAN-ingangspoorten moeten buiten WAN/NAT blijven; de hub wijzigt die firewallregels niet. De README bevat concrete eenmalige Docker-inrichting en acceptatiestappen. De bestaande Compose-bestanden op jullie edge-VM worden niet automatisch herschreven.

## Stackcatalogus, resourcegrenzen en centrale database 0.21.0

- Definitieve volledige PHP 8.6-suite: **229 tests geslaagd, 2165 assertions**, inclusief het expliciete PostgreSQL-CA-pad, activering na een read-only verbindingstest en blokkering van verhuisplannen met nog niet gedeployde resourcegrenzen. Ops/Python: **26 tests geslaagd**. Pint en JavaScript-syntax gecontroleerd.
- Echte Python Compose-validator test eindige CPU/RAM/PID-grenzen, gelijk swapplafond, som van services, gereserveerde poort en exact catalogussjabloon. Aanmaak-API test catalogus, bevroren databasekeuze, maxima en ontbrekende centrale koppeling.
- Rechtenproeven: stackeigenaar kan eigen budget wijzigen zonder hosttoegang; vreemde stack, centrale instellingen en globaal resourcebeleid worden geweigerd. Credentials zijn uniek, versleuteld en komen niet terug in browser- of generieke instellingenresponses. Beheerde databasevariabelen zijn niet overschrijfbaar via de gewone secret-editor.
- Centrale SQL-code getest met PDO-fixture: alleen eigen MySQL-databasegrants met REQUIRE SSL; PostgreSQL-rol zonder clusterbeheerrechten; eenmaal uitvoeren, credentials behouden, gewijzigde configuratie afwijzen en onzekere writes blokkeren zonder opnieuw te proberen. Dit is geen echte MySQL-/PostgreSQL-integratieproef.
- Coolify-payloadtest controleert RAM/swap/CPU/PID op create en runtime-only geheimen. Officiële MariaDB 11.8-, PostgreSQL 17-alpine- en Redis 7.4-alpine-images via registry gecontroleerd en op digest vastgelegd. Bron gecontroleerd tegen de vastgelegde Coolify-API: Git-sourced Compose wordt bij deployment opnieuw geladen. Daarom staat het sjabloon in GitLab en controleert Olympra de vastgelegde commit; geen injectie die bij deploy wordt overschreven.
- Lokale browsercontrole onder PHP 8.6: instellingen, resourcebeleid, centrale databasepagina, cataloguskeuze, Compose-download, aanmaakcontract, logveiligheid, secrets wissen, groepsrechten, bestaande verhuisflow, kijkgebruiker en mobiele breedte geslaagd. Nieuwe writes gemockt; geen externe wijzigingen. Screenshots `verification/olympra-stack-catalog-create.png` en `verification/olympra-stack-platform-settings.png`.
- **Niet uitgevoerd:** Linux/Docker-build met de nieuwe PDO-extensies, echt native Coolify-deployment, werkelijke cgroupgrenzen, centrale TLS-/SQL-provisioning, applicatie-TLS en credentialbehoud bij een echte volumeverhuizing. Deze zijn verplichte acceptatiestappen in de README. Domeinroutering is niet toegevoegd; geen claim van productievalidatie of VM-isolatie op een gedeelde Docker-host.

## PHP 8.6, doel-VM-paden en beperkt netwerk 0.20.0

- Officiële Windows PHP 8.6.0-download gecontroleerd op gepubliceerde SHA256; de tests draaien daadwerkelijk onder PHP 8.6.0. Officiële Docker-tag 8.6.0-cli-trixie via registry gecontroleerd en op digest vastgelegd. Laravel en compatibele dependencies bijgewerkt; OpenSpout 4.33.0 lost de oude 8.6-blokkade op. Composer platformcontrole en audit geslaagd, geen bekende advisories of verlaten packages gemeld.
- Volledige suite: 218 tests en 2088 assertions geslaagd onder PHP 8.6. De volledige suite is ook na de laatste aanpassing van de Ansible-padvariabelen opnieuw geslaagd. Pint, JS-syntax en ShellCheck gecontroleerd.
- Ops-suite: 26 tests geslaagd. Nieuwe controles voor 443-URL’s, vermijden van dubbele Apache-listeners, IPv4/IPv6-firewallcontract, custom deployroot, legacy-fallback, immutable padmetadata en weigeren van bestaande vreemde inhoud/traversal. Unix-eigenaren en rechten zijn in de lokale Windows-bestandsproeven nagebootst; dit bewijst geen Linux-permissies na installatie.
- Browser onder de lokale PHP 8.6-server: doel-VM-root opslaan als /srv/dse, hubmap /srv/olympra behouden, plus bestaande Coolify/rechten/verhuisflows geslaagd. Nieuwe API-writes nagebootst, geen externe writes. Screenshot verification/olympra-vm-paths.png.
- Beperkt profiel is expliciet door de gebruiker gekozen: nieuwe installaties standaard, bestaande alleen via environmentoptie. Nftables gebruikt een eigen tabel, geen flush ruleset, en behoudt SSH 22, HTTPS 443, lokaal- en antwoordverkeer. Smart Proxy/Foreman-poorten worden voor externe verbindingen afgewezen; Kuma-proxy bindt lokaal. De backendpoorten blijven loopback en native Coolify heeft geen publieke poort.
- Niet uitgevoerd: echte Linux/Docker-build, nftables-kerneltoepassing, Foreman-poortomschakeling, daadwerkelijke gastinstallatie en reboot-/tunnelproef. Er zijn geen klantservers gewijzigd. Controleer deze acceptatiestappen voordat het profiel productie wordt gebruikt. De bestaande officiële Foreman-parameters zijn tegen upstreammodulebron gecontroleerd; installer-help wordt vóór toepassing gecontroleerd.

## Coolify, stackrechten en mappen 0.19.0

- Definitieve volledige PHP-suite: **216 tests geslaagd, 2065 assertions**. Inclusief bestaande OpenTofu/provider/encryptie- en lokale Kuma Socket.IO-proeven. Pint geslaagd. Twintig ops/Python-tests geslaagd; ShellCheck op warning-niveau en JavaScript-syntax geslaagd.
- Nieuwe tests dekken persoonlijke en groepsgebonden stackrechten zonder hosttoegang, intrekken van rechten vóór workeruitvoering, Super-user-bevestiging voor technische VM-inrichting, tokenredactie/versleuteling, gewijzigde of uitgeschakelde engine, read-only repositorykey, eigen stacknetwerk, vastgelegde commit en asynchrone VM-validatie/deploymentstatus. Provider- en GitLab-verkeer is nagebootst; geen klant-VM of repository gewijzigd.
- Verhuisproeven controleren Super-user-grens, bevestiging/downtime, verlopen configuratie, versleutelde secrets, blokkeren van normale acties tijdens verhuiswerk, bron stoppen vóór gecontroleerde kopie en pas daarna doeldeployment, behoud bronkoppeling tot expliciete gezonde cutover, identiteit van deployment en doelhost, behoud ACL en bronhistorie. De feitelijke SSH-overdracht tussen Linux-hosts is niet uitgevoerd.
- Echte lokale tar-/bestandsproef met nagebootste Docker-volumes: export, checksum, upload/restore en behoud brondata; afwijzen van vreemde volumes, overschrijding, traversal, onveilige symlinks en bestaande doelbestanden. Compose-policy wordt door de echte Python-validator getest. Dit bewijst geen volledige tenantisolatie van een gedeelde Docker-kernel.
- Browser met echte lokale login en nagebootste nieuwe API: instellingen/paden, omgevingsfilters, profielgestuurd aanmaken, veilige tekstweergave van logs, wissen van secret-invoer, groepsrechten, verhuisstappen, readonly gebruiker en mobiele weergave geslaagd. Geen externe writes. Screenshots verification/olympra-coolify-stacks.png, olympra-coolify-stack.png en olympra-coolify-mobile.png.
- Installerreview: protected helper-directory wordt expliciet aangemaakt; nieuw technisch playbook zit in de Docker-syntaxcheck. Pakket normaliseert Python- en shellbestanden naar LF. Nieuwe mapaliases behouden bestaande echte directories; afwezige legacy-bronnen worden vóór aliascontrole overgeslagen (twee extra regressiegevallen). Systeempaden zijn alleen voor Super users en readonly; geen secrets.
- De gebruiker heeft het aparte technische account met volledige wachtwoordloze sudo expliciet toegestaan, uitsluitend voor bewust gekoppelde VM’s. Deze rechten worden niet aan stackgebruikers toegekend. Native localhostserver/registratie/MCP/automatische engine-update zijn uit; geen publieke native dashboardpoort of Docker-socket in de hubapp.
- Coolify 4.7.5 API en bootstrap zijn gecontroleerd tegen officiële documentatie en de vastgelegde upstreambron. Registry-digests van de drie native images zijn gecontroleerd. Native migratie is development-only en wordt niet aangeroepen; Olympra gebruikt zijn eigen begrensde cold-copy-proces.
- **Niet uitgevoerd:** Linux/Docker-imagebuild, echte native Coolify-bootstrap/API, Foreman-productie-upgrade, echte GitLab-deployment of SSH-volumeoverdracht. Deze moeten eerst op een test-VM slagen. Geen claim van productievalidatie of foutloze installatie. De README bevat snapshot/herstel, 2 GiB-grens, Python 3.12, downtime, behouden archieven en de GitLab-tellerproef.

## Playbooks naar GitLab publiceren 0.18.0

- Volledige PHP-suite: 196 tests geslaagd, 1900 assertions, inclusief echte lokale OpenTofu/provider/encryptietests en de lokale Kuma Socket.IO-fixture.
- Negen nieuwe publicatietests bewijzen Super-user-autorisatie, verplichte bevestiging, tijdelijk schrijftoken zonder opslag/tokenlekkage, initialisatie leeg project, één create-only commit met de volledige bestandsinhoud, overslaan van identieke bestanden, gedeeltelijk bestaand project, blokkeren van afwijkende bestanden, ongeldig geworden branch-overzicht, geen automatische herhaling bij GitLab-weigering, ontbrekende branch/tag en redirectweigering. Meegeleverde modus, aangepaste playbookpaden en ontbrekende lokale bestanden weigeren vóór netwerkverkeer.
- API-protocol gecontroleerd tegen officiële GitLab Commits- en Repository Files-documentatie. Bestandsmetadata wordt op de vastgelegde commit gelezen; publicatie doet uitsluitend create-acties. Geen force/update/delete en geen automatische selectie of VM-uitvoering. Alleen expliciet opgeslagen project/HTTPS-origin; geen redirects; gebonden timeouts en pakketallowlist. Native CSRF/auth/actuele identiteit en rate limiting blijven op beide POST-routes actief.
- Pint en JavaScript-syntax geslaagd. Browser met echte lokale login en nagebootste publicatie-API: overzicht, annuleren, bevestigen, token wissen, conflictblokkering en mobiele breedte geslaagd. Screenshots verification/olympra-playbook-publication.png en verification/olympra-playbook-publication-mobile.png.
- Installerpad gecontroleerd: ops/install-hub.sh kopieert ansible/. inclusief .gitlab-ci.yml naar resources/ansible vóór de Docker-build. Geen databasewijziging.
- Niet uitgevoerd: publicatie naar een echte GitLab-server of Linux-productie-upgrade. Er zijn geen externe repositories of VM’s gewijzigd. De lokale API-fakes bewijzen geen specifieke GitLab-branchbeschermingsconfiguratie of netwerkconnectiviteit; controleer dat bij de eerste publicatie in een testproject.

## Gebruikers verwijderen 0.17.0

- Volledige PHP-suite met echte OpenTofu/provider/encryptietests en lokale Kuma-protocolfixture: 187 tests geslaagd, 1384 assertions.
- Nieuwe tests controleren Super-user-autorisatie, verplichte bevestiging, bescherming van eigen account/noodbeheerder, onmiddellijke login-/token-/sessieblokkering, wissen van tijdelijke private keys en wachtwoordhersteltokens, intrekken van servertoewijzingen, annuleren van wachtende taken, uitschakelen van oude webhooks, behoud van VM’s/applicaties/historie, veilige heraanmaak met hetzelfde e-mailadres en behoud van de gereserveerde SSH-naam.
- Verwijderde gebruikers worden via de model-scope uitgesloten van login, gebruikersbeheer en de automatische SSH-policy. Apps van verwijderde eigenaren tonen geen inzetbare GitLab-acties. Schema-rollback met verwijderhistorie is geblokkeerd. Installatie/upgrade vanuit de oudere identiteitmigratie blijft getest.
- Browsertest met echte lokale API: verwijderen via profiel annuleren laat gebruiker bestaan; lijstknop bevestigen verwijdert de lokale testgebruiker en maakt diens API-profiel onbereikbaar; noodbeheerder heeft geen verwijderknop. Mobiele breedte, Pint en JS-syntax gecontroleerd. Screenshot verification/olympra-user-delete.png.
- Lokale previewmigratie uitgevoerd. Geen productiegebruiker of externe account verwijderd; geen externe VM gewijzigd. Fysieke SSH-intrekking en de Linux-productie-upgrade blijven acceptatietests.

## Automatische SSH-policy en korte namen 0.16.0

- Volledige PHP-suite met echte OpenTofu/provider/encryptie en lokale Kuma-protocolfixture: 183 tests geslaagd, 1325 assertions.
- Nieuwe regressies bewaken cwi/dfr/tme, conflictsuffixen, permanente naamreservering, het behouden van bestaande namen, systeemnaamblokkering, SSH/sudo alleen voor Super user en toegewezen Beheerder, intrekken zonder actieve Super user, verouderde policytaken, rolwijziging tijdens uitvoering zonder onterechte Toegepast-status, sleutelrotatie, wijzigingen via de gebruikers-API, scheduler, ontbreken van playbookbron zonder fallback en rollbackbehoud van systeemhistorie.
- Een test leest de werkelijk aan Ansible aangeboden variabelen en bewijst dat een obsolete handmatige viewer+sudo-grant wordt genegeerd. Systeemvlaggen kunnen niet voor softwareacties of willekeurige gebruikersacties worden gebruikt.
- Browser: via echte lokale gebruikers-API een naam uit Tom van der Meer afgeleid; serverpagina met nagebootste SSH-API gecontroleerd op read-only afgeleide rechten, ontbreken van handmatige ACL-controls, lege policy-refreshpayload, automatisch verversende status en mobiele breedte. Screenshot verification/olympra-automatic-ssh.png.
- Lokale SQLite-migratie uitgevoerd; Pint, JavaScript-syntax en shellcheck van gewijzigde installer geslaagd. De bestaande Ansible-playbooks/ownership-checks blijven de uitvoerende laag; geen playbookcontractwijziging.
- Niet uitgevoerd: productie-upgrade, echte Ansible SSH/sudo-aanmaak of intrekking op een gast, Linux Docker-build. Er zijn geen externe VM’s gewijzigd. Controleer de nieuwe policy eerst op een test-VM volgens README.

## Servergebonden rollen 0.15.0

- Volledige PHP-suite: 174 tests geslaagd, 1270 assertions, met echte OpenTofu/provider/encryptietests en Kuma-protocolfixture ingeschakeld.
- Nieuwe rollenmatrix controleert globale Super user, servergebonden Beheerder, alleen-lezen Gebruiker, API-toegang tot andere servers, blokkeren van centrale instellingen/gebruikers/zelfpromotie/serververbindingen, directe servertoewijzing en intrekking, behoud van andere toewijzingen en begrenzing van SSH-kandidaten.
- Geplande Ansible- en OpenTofu-acties stoppen bij ingetrokken servertoegang. Bestaande deploymenttests bewaken actuele identiteit/serverrechten en persoonlijke GitLab-repositoryrechten.
- Servergebonden Kuma-monitors kunnen via een gedeelde monitorgroep geen servertoewijzing omzeilen. Uitgeschakelde accounts worden door het gedeelde serverbeleid geweigerd.
- Browsercontrole met echte lokale accounts/API: drie zichtbare rolnamen, Super user kan servers toewijzen, Beheerder ziet serverbeheer zonder centrale instellingen, Gebruiker ziet alleen leesfuncties, een andere server geeft 404 en intrekken van toewijzing werkt na opnieuw aanmelden. Mobiele breedte gecontroleerd; geen externe VM-writes.
- Screenshots: verification/olympra-role-server-access.png, olympra-scoped-administrator.png en olympra-readonly-user.png.
- Geen schemawijziging; bestaande interne rolwaarden en lokale/Authentik-koppelingen blijven behouden. SSH/sudo is expliciet een afzonderlijke rechtenlaag.
- Productie-upgrade, echte SSH-/sudo-wijzigingen en een externe VM-beheeractie onder de nieuwe Beheerder-rol zijn niet uitgevoerd.

## OpenTofu VM-uitrol en VM-beheer 0.14.0

- Volledige PHP-suite met de echte OpenTofu-testvariabelen en Kuma-protocolfixture: 168 tests geslaagd, 1181 assertions. Nieuwe tests controleren adminrechten, expliciete plan/apply-volgorde, beperkte planlevensduur, herhaalde aanvragen, versleutelde gewenste configuratie, gewijzigde koppeling, ingetrokken rechten, ontbrekende state, planhash, verkeerde VM-UUID en rollbackbehoud.
- Echte OpenTofu 1.13.9 op Windows amd64: init met readonly provider-lock en lokale mirror en validate van de gegenereerde VM-configuratie met de echte bpg/proxmox 0.123.0-provider. Geen Proxmox-verbinding nodig/gebruikt.
- Echte encryptieproef met ingebouwde terraform_data-resource en de door de runner gegenereerde omgeving: plan/apply, versleutelde state en plan, lezen met juiste sleutel, weigering met verkeerde sleutel. Geen externe infrastructuur aangemaakt.
- De officiële Windows/Linux amd64/Linux arm64-artifacts zijn gedownload en aan de upstream SHA256SUMS getoetst. De lock bevat de berekende cross-platform h1-checksums en upstream zh-checksums. De Docker-build controleert gepinde Linux-artifacts voordat installatie plaatsvindt.
- Browserflow op lokale preview met nagebootste infrastructuur-API: plan wijzigt niets, status wordt automatisch bijgewerkt, bevestiging annuleren doet niets, toepassen gaat één keer, mobiele breedte zonder overloop. Screenshots: verification/olympra-opentofu-plan.png, olympra-opentofu-applied.png en olympra-opentofu-mobile.png.
- Bestaande Ansible/Zabbix-instellingen, GitLab-bronselectie, gescheiden softwareprofielen, updates en Kuma-link zijn opnieuw in de browser getest. JavaScript-syntaxcontrole en Pint geslaagd; shellcheck voor de gewijzigde install-hub.sh geslaagd.
- Planfilter blokkeert delete/replace/recreate, onbekende resources, schijfverkleining en aanvullende configuratie/hardwarewijzigingen. HCL-interpolatie in tekst wordt als letterlijke data geëncodeerd. Bestaande provisioningtest bewijst dat nieuwe aanvragen geen rechtstreekse clone/config/start-writes meer doen; de Ansible-/bootstrapketen blijft intact.
- Niet uitgevoerd: echte Linux Docker-image-build/installatie, echte Proxmox-VM via OpenTofu, daadwerkelijke CPU/RAM/schijf-/powerwijziging en volledige externe Zabbix/Ansible-keten. Die blijven acceptatietests op de testomgeving. Geen klant-VM gewijzigd.

## Zabbix-hostregistratie 0.13.0

- Volledige PHP-suite: 158 tests geslaagd, 1110 assertions.
- Registratietests: standaard uit, verificatie vóór inschakelen, admin-autorisatie, TLS/CA, API 6/7/8, tokenredactie, versleuteld plan, naamconflict, verloren antwoord en expliciete veilige herhaling, uitschakelen tijdens verwerking, gewijzigd IP en rollbackbeveiliging.
- Integratietest bevestigt dat een fout bij het inplannen van Zabbix de geslaagde VM-uitrol niet laat mislukken.
- Browsercontrole met nagebootste API controleert instellen, alleen-lezen testen, hostgroep/template/proxy kiezen, inschakelen, uitschakelen en mobiele breedte.
- Geen echte klant-Zabbix aangeroepen; geen externe hosts aangemaakt. Linux-installatie en echte VM/agent/Zabbix-keten blijven acceptatietests.

## Aparte centrale Zabbix-instellingen 0.12.9

- Volledige Laravel-suite geslaagd: **143 tests / 972 assertions**. Gerichte Ansible-/Zabbix-/uitrolcontrole: 34 tests / 208 assertions. Pint en JavaScript-syntax slagen.
- Nieuwe tests controleren legacy-defaultbehoud, PSK-behoud/redactie in alle relevante instellingenresponses, versleutelde opslag, centrale voorrang bij oude Ansible-clients, pakketinstellingen zonder Zabbix-payload, adminautorisatie, adres-/PSK-validatie en behoud van bestaande VM-profielen.
- Nieuwe VM-uitroltest vraagt de centrale instellingen via de echte adminroute aan en bevestigt overname van agent inschakeling, server/proxy, actieve server, PSK en VM-eigen hostnaam in het versleutelde uitrolplan. Een latere centrale wijziging verandert het vastgelegde plan niet. Bewuste software-opt-out maakt geen softwareprofiel.
- Chromium-flow geslaagd: geen Zabbix-formulier/payload op Ansible-instellingen, aparte Zabbix-instellingen via het instellingenscherm, centraal opslaan, desktop/mobiele breedte, bestaande servertabs en afzonderlijke toepasacties, initialisatie en reboot-opt-in. Writes en uitvoering zijn lokale fixtures.
- Visueel gecontroleerd: `verification/olympra-zabbix-settings.png` en `verification/olympra-ansible-settings.png`. Geen productie-Zabbix-/VM-instellingen gewijzigd en geen daadwerkelijke agentinstallatie uitgevoerd. Geen nieuwe dependencies/schemawijzigingen; eerdere Linux-integratiebeperkingen blijven gelden.

## Serverzelflink en aparte Ansible/Zabbix-tabs 0.12.8

- Volledige Laravel-suite geslaagd: **138 tests / 927 assertions**. Gerichte Ansible-controle: 15 tests / 75 assertions. Nieuw bewijs voor afzonderlijk opslaan van pakketten/Zabbix, behoud van andere profielcomponent en PSK, volledig bevroren taakprofiel en weigeren van ongeldige component. Pint en JavaScript-syntax slagen.
- Uitgebreide monitoringbrowserflow bevestigt dat Server openen op het algemene dashboard werkt en op de eigen serverpagina ontbreekt, inclusief het verdwijnen van de lege actiekolom. Monitornaam opent nog steeds de grafiekpopup.
- Ansible-browserflow geslaagd: pakkettenvelden alleen op Ansible, Zabbix-velden alleen op Zabbix, afzonderlijke payloads/acties, herladen met opgeslagen Zabbix-waarde, initialisatie, software, updates/reboot-opt-in en mobiele breedte. De fixture bewaart het profiel per component; VM-writes blijven gemockt.
- Visueel gecontroleerd: `verification/olympra-zabbix-management.png`. De browserproef wacht expliciet op het voltooide opslaan en de geladen tab; een tussentijdse laadschermafbeelding is vervangen.
- Geen productie-VM-writes uitgevoerd. Canonieke playbooks/dependencies/schema zijn voor deze versie niet gewijzigd; Zabbix wordt nog steeds via dezelfde Ansible-softwaretaak toegepast. Taakhistorie bevat het gekozen onderdeel; andere componentwaarden worden onder serververgrendeling behouden. Eerdere Linux-integratiebeperkingen blijven gelden.

## Centrale achtergrondinventaris en interval 0.12.7

- Volledige Laravel-regressie geslaagd: **137 tests / 916 assertions**, inclusief de lokale Socket.IO-protocolproef. Gerichte inventaris-/schedulercontrole: 12 tests / 85 assertions. Pint en JavaScript-syntax slagen.
- Bewezen met database/queue/Target-fixtures: scheduler zonder gebruikers of Authentik-sessie, ontdubbeling, standaard-/gewijzigd interval, cooldown na fout, uitstellen bij lopende deployment, stop/cancel bij uitgeschakeld, behoud van handmatige rechten, blokkeren van systeemcontext voor deployment of persoonsgebonden taken, adminvalidatie van instellingen en behoud van andere configuratie.
- Migratie heen/terug met bestaande persoonsgebonden taken gecontroleerd. Een rollback met systeemhistorie wordt vóór schemawijziging geweigerd; historie blijft behouden. Nieuwe veldtoewijzing via de publieke refresh-API kan geen systeemtaak kiezen.
- Chromium: instelling via Instellingen → Inventarisatie bereikbaar, interval opgeslagen, uitschakelen/herinschakelen, mobiele breedte, geen automatische POST vanuit de serverpagina, achtergrondresultaat automatisch zichtbaar, handmatige refresh, foutmelding met behoud van eerdere gegevens, open tab/formulier en navigatieannulering geslaagd. Eerdere monitoring-/popup-/gebruikerscontroles slagen in dezelfde flow.
- Visueel gecontroleerd: `verification/olympra-inventory-settings.png`. Browserinstellingenwrites en achtergrondresultaten zijn fixtures. De lokale previewdatabase is gemigreerd; geen productieconfiguratie of productie-VM aangepast.
- `artisan schedule:list` bevestigt zowel de centrale inventarisopdracht als de Kuma-opdracht iedere minuut. Bestaande Chromium-hoofdflow na de wijziging eveneens geslaagd.
- Geen echte Linux/Docker-scheduler- of SSH-praktijkproef uitgevoerd. De bestaande scheduler- en workercontainers voeren de nieuwe opdracht na upgrade uit; de installer stopt ze vóór migraties. Reële queuecapaciteit en interval bij veel servers blijven een praktijkcontrole.

## Automatische inventaris op serverpagina 0.12.6

- Volledige Laravel-suite geslaagd: 130 tests / 864 assertions, inclusief het echte lokale Socket.IO-protocol. Nieuwe gerichte inventaristests: 5 tests / 33 assertions. Getest: één queueing bij herhaalde handmatige/automatische verzoeken, actieve taak hergebruiken, verse snapshot overslaan, afkoeltijd na fout, andere servertaak uitstellen, viewer/unassigned weigeren en nieuwe snapshot opslaan via de bestaande worker met Target-fixture.
- Pint en JavaScript-syntax slagen. Chromium-hoofdflow geslaagd. De gecombineerde parallelle previewproef raakte de gedeelde lokale API-rate-limit; na wissen van uitsluitend de preview-cache is de hoofdflow geïsoleerd opnieuw geslaagd. De productie-rate-limit is niet aangepast.
- Uitgebreide Chromium-flow geslaagd: automatische inventarisaanvraag, viersecondenresultaatcontrole, nieuwe container/pakket/service zichtbaar, geen dubbele automatische aanvraag, behoud van serverformulier en actieve tab, behoud van open softwarelijsten, handmatig vernieuwen, vorige gegevens zichtbaar houden bij API-fout, en timer stoppen na navigatie. Een testfixture stond nog op mobiele breedte bij desktopnavigatie; die fixture is gecorrigeerd en de flow opnieuw geslaagd.
- Visueel gecontroleerd: `verification/olympra-auto-inventory.png`. Nieuwe meet-/pakketgegevens zijn fixtures. De eerdere monitoring-/popup-/profiel-/mobielcontroles in dezelfde flow slagen eveneens.
- Automatische collectie gebruikt de bestaande beheerautorisatie en SSH-worker; read-only gebruikers lezen alleen opgeslagen gegevens. Geen productie-VM-acties uitgevoerd; echte Linux/SSH-inventarisatie voor deze wijziging is niet uitgevoerd. De bestaande integratiebeperkingen blijven gelden.

## Automatische SSH-status op gebruikersprofiel 0.12.5

- JavaScript-syntax en uitgebreide Chromium-flow geslaagd. Nieuwe fixture controleert drie echte GET-rondes met queued → running → applied en de vertaalde statussen. Tijdens polling ingevulde naam, nieuw wachtwoord en SSH-naam blijven ongewijzigd; er wordt geen profielwrite verstuurd.
- Na de eindstatus een extra interval gewacht: geen nieuwe verzoeken. Daarna handmatig een queued-status opgehaald, naar de gebruikerslijst genavigeerd en opnieuw een interval gewacht: geen verzoeken na navigatie.
- Alleen de SSH-toewijzingssectie wordt vervangen, met behoud van toetsenbordfocus waar mogelijk. Ophalen gebruikt de bestaande adminroute; geen nieuwe backend- of rechtencontracten. Bij een fout krijgt de gebruiker een expliciete melding en een begrensde tiensecondenretry.
- Visueel gecontroleerd: `verification/olympra-user-ssh-status.png`. Statussen en server in deze controle zijn fixtures. Bestaande browsercontroles voor monitoring, popup, profiel, mobiel en herstel slagen eveneens. Geen productie-VM-writes of echte Ansible-uitvoering voor deze wijziging.

## Ansible-status, monitoringlijst/popup en achtergrond 0.12.4

- JavaScript-syntax en bestaande Chromium-hoofdflow slagen. Uitgebreide Chromium-flow opnieuw geslaagd: lijst zonder inline grafiek, popup met echte grafiekcomponenten/fixturehistorie, 24-uurskeuze, gecentreerde positie, Escape, focusbehoud/focusterugkeer, mobiele breedte, serverfiltering en geen groene status bij verouderde metingen.
- Ansible-weergave gecontroleerd voor meegeleverde bron, onvolledig GitLab en compleet GitLab. Configuratie wordt via de bestaande adminroute opgehaald; token/PSK blijven geredigeerd. Het dashboard labelt de configuratie, geen bewezen uitvoering op een gast.
- Dezelfde browserflow controleert gekoppelde Kuma-status, instellingen/monitorrechten opslaan, profielpagina, persoonlijke SSH-naam en VM-herstelknop met fixtures. Geen productie-VM- of Kuma-writes.
- Visuele controle van `verification/olympra-monitoring-dashboard.png`, `verification/olympra-monitoring-popup.png` en mobiele weergave. Bij controle gevonden rasterpositionering en popupcentrering gecorrigeerd; extra geometriechecks en volledige flow daarna geslaagd.
- Sitebrede achtergrond gebruikt de bestaande brandingvariabele met dezelfde observatoriumfallback; eigen branding blijft voorgaan. Login-/accountkoppeling gebruiken die variabele al. Geen nieuwe backend-, migratie- of dependencywijziging; bestaande Linux-integratiebeperkingen blijven gelden.

## Werkruimtedashboard en monitoringinstellingen 0.12.3

- Livepagina’s op de opgegeven Olympra-host alleen-lezen bekeken via de bestaande browsersessie. Geconstateerd: grote banner op workspace, reeds gekoppelde Kuma met volledig herverbindingsformulier, werkende collector en geregistreerde test-VM-monitor. Geen productie-instellingen of VM’s gewijzigd.
- JavaScript-syntax geslaagd. Bestaande Chromium-hoofdflow geslaagd zonder browserfouten; de flow kiest nu expliciet de Containers-tab omdat Overzicht sinds 0.12.1 de standaard is.
- Uitgebreide Chromium-flow geslaagd: compact dashboard, Kuma bij Jouw koppelingen, expliciete gekoppelde status/laatste controle, gesloten herverbindingsformulier, uitklappen, instellingen opslaan, monitorrechten opslaan, mobiele breedte, echte grafiekcomponenten met fixtures, foutstatus zonder groen, serverdetails, gebruikersprofielen en herstelactie. Monitoringwrites in deze test zijn lokale HTTP-fixtures.
- Visueel gecontroleerd: `verification/olympra-monitoring-dashboard.png` en `verification/olympra-monitoring-settings-compact.png`. Meetwaarden zijn fixtures. Een gevonden mobiele kaartkopoverflow is hersteld en de volledige browserflow is opnieuw geslaagd.
- Alleen frontendindeling en pakketversie gewijzigd; geen nieuwe PHP/databasecontracten of dependencies. Daarom geen herhaalde volledige backendregressie. Bestaand backendbewijs en Linux-praktijkbeperkingen blijven gelden.

## Compact dashboard en leesbare monitornamen 0.12.2

- Gerichte monitoringtests: 7 geslaagd / 87 assertions; optionele echte Socket.IO-test niet uitgevoerd in deze gerichte run. Nieuwe test bevestigt leesbare naam in dashboard en instellingen, behoud van originele naam/marker intern en behoud van normale tekst tussen haken.
- Pint en JavaScript-syntax slagen. Chromium controleert serveroverzicht standaardtab, echte componentrendering met fixtures, filtering naar server, mobiele breedte, profielpagina en herstelknop. Compacte header en tweekolomsweergave visueel gecontroleerd in `verification/olympra-server-overview.png`.
- Alleen presentatie van de naam wijzigt; er wordt geen monitor in Kuma hernoemd of opnieuw aangemaakt. De UUID blijft intern beschikbaar voor idempotente registratie. De Linux-praktijkbeperkingen van 0.12.1 blijven gelden.

## Serverdashboard en beheersherstel 0.12.1

- Volledige Laravel-regressie: 124 tests / 821 assertions geslaagd. De aanvullende resource-ACL-controle daarna gericht uitgevoerd: 4 hersteltests / 33 assertions geslaagd. Pint, JavaScript-syntax, ShellCheck en 18 Python-tests slagen.
- Hersteltests bewijzen met HTTP-/Ansible-fixtures: expliciete adminbevestiging, één queueing, geslaagde registratie op dezelfde VM, geen clone/start/config/delete, weigering bij gewijzigde hostidentiteit, verkeerde cluster, te vroege mislukking, gestopte VM of oude losse SSH-accounts. Serverresources zijn voor ongeautoriseerde gebruikers onzichtbaar.
- Chromium: Overzicht standaard geselecteerd, VM-status/resources, servergebonden monitoring, mobiele breedte en herstelbevestiging geslaagd. Visueel gecontroleerd: `verification/olympra-server-overview.png`. Meetwaarden zijn fixtures.
- Geen productie-VM-writes uitgevoerd. Linux-bootstrap en echte hersteluitvoering blijven niet uitgevoerd; de operator test VM 102 na upgrade. Bestaande succesvolle VM 103 hoeft niet hersteld te worden.

## Dashboard, gebruikersprofielen en serverdetails 0.12.0

- 120 Laravel-tests / 792 assertions geslaagd, inclusief autorisatie/redactie van monitoring, historische naamreservering, eigen SSH-namen en idempotente monitorregistratie. Pint en JavaScript-syntax slagen. 18 Python-tests slagen.
- Het native PHP Engine.IO/Socket.IO-pollingtransport is tegen een echte lokale Socket.IO 4.8.1-server getest (authenticatie, events, hartslagen, uptime en add/ack). Dit is geen volledige Uptime Kuma 2.5.11-integratieproef.
- Chromium controleert dashboardstatussen, grafiek, verouderde metingen zonder groen, serverdrilldown, Proxmox-only details, losse profielpagina, configureerbare SSH-naam en mobiele breedte. Monitoring en Proxmox zijn fixtures; lokale gebruikers/sleutels zijn echt. Eerdere hoofdflow en lokale IAM-flow slagen eveneens.
- Visueel gecontroleerd: `verification/olympra-monitoring-dashboard.png` en `verification/olympra-user-profile.png`. Getoonde meetwaarden zijn testdata.
- Geen productie-VM’s gewijzigd. Ubuntu-installatie, Linux-containerbuild, echte Ansible/SSH/sudo/apt-uitvoering en volledige Kuma-service-integratie zijn niet uitgevoerd. De eerdere beperkingen blijven gelden.
- Migraties voegen monitorhistorie, registratiemetadata en SSH-naamreserveringen toe. Bestaande namen worden overgenomen. De upgrade vereist bijgewerkte GitLab-playbooks voor nieuwe SSH-namen. Oude ingebouwde taakplannen worden vóór uitvoering geweigerd.
- G1/G3/G4/G5/G7: gerichte contract-, autorisatie-, redactie-, databehoud- en browsercontroles geslaagd. G2/G6: lokale syntax/formatter en pakketcontrole geslaagd; Linux-build en praktijkuitrol blijven niet uitgevoerd.

## Ansible uit GitLab, VM-updates en centrale Kuma-service 0.11.0

- 109 Laravel-tests / 679 assertions in de volledige regressiesuite geslaagd; de gewijzigde Ansible-/SSH-/provisioningpaden daarna gericht opnieuw gecontroleerd. Pint en JavaScript-syntax slagen.
- Nieuwe Laravel-tests controleren: admin-autorisatie, GitLab-token-/PSK-redactie, vaste commit en archief-SHA na refwijziging, geen fallback bij GitLab-uitval, bronwijziging, veilige ZIP-paden, reboot opt-in, centrale Zabbix-PSK, taak-idempotentie, ingetrokken actor, bootstrap alleen bij initialisatie, strikte SSH-inventory, opschonen van tijdelijke bestanden, weigeren van een playbook zonder doelhost, overslaan van oude softwareprofielen en databehoud bij migratie/rollback.
- 18 Python-tests geslaagd. De oude drie Python-ACL-uitvoerdertests zijn vervangen door drie tests voor de nieuwe YAML/Jinja-playbooks, het update-/rebootcontract en uitsluitend veilige callbacksamenvattingen. De YAML-parser accepteert ook Ansible-specifieke tags door syntax te parsen zonder die tags uit te voeren. Dit bewijst geen volledige Ansible-module-uitvoering.
- Chromium: hoofdflow/VM-wizard, persoonlijke sleutelgeneratie/download en replayweigering slagen. Nieuwe flow test GitLab-instellingen, Zabbix-defaults, broncommit-test, Ansible-initialisatie, softwareprofiel, updates zonder en met expliciete reboot, Kuma-link en mobiele breedte. GitLab- en VM-uitvoering zijn in deze browserflow gemockt; de backendtests controleren bronophalen apart.
- Schermen visueel gecontroleerd: `verification/olympra-ansible-settings.png`, `verification/olympra-ansible-management.png`, `verification/olympra-monitoring-service.png`. Fixtureadressen en broncommits zijn testdata.
- ShellCheck op installatie-/bootstrapresources (`-s bash -x -S warning`) en Python-/YAML-/Jinja-controles slagen. De Docker Hub-registry bood bij controle `php:8.4-cli-trixie` en `louislam/uptime-kuma:2.5.11` voor Linux/amd64.
- Ansible 2.21.6 en afhankelijkheden zijn voor lokale parserproeven onder `.tools` geïnstalleerd; deze zitten niet in het ZIP-pakket. De echte CLI-syntaxcheck kon op de Windows/Python 3.15-werkplek niet draaien (Windows stdin/stdout/POSIX- en Python-compatibiliteitsbeperkingen). Er is geen werkende lokale Docker-/WSL-distributie. Het Linux-image voert daarom verplicht Ansible-syntaxchecks uit bij de build; de GitLab-CI bevat dezelfde controle. Deze Linux-build/CI is hier **niet uitgevoerd**.
- Echte SSH-/sudo-/apt-/Zabbix-uitvoering, reboot, Kuma-start/HTTPS/WebSockets en Ubuntu-installatie blijven **niet uitgevoerd**. Er zijn geen beheerwrites op de bestaande Proxmox-VM’s gedaan. Een pakket is geen bewijs dat de Linux-praktijkproef al is geslaagd.
- Tijdelijke Ansible-workspaces zijn private tmpfs op de provisioner; PSK-profielen en plannen zijn versleuteld in de database. Alleen tellingen, modulenaam, broncommit en rebootstatus worden opgeslagen. Bij falen volgt geen automatische herhaling van de beheeractie.

## Persoonlijke SSH-sleutels en VM-ACL 0.10.0

- 95 Laravel-tests / 615 assertions geslaagd. De nieuwe featuretests gebruiken echte Ed25519-generatie via de aanwezige OpenSSH-client, SQLite-opslag en de echte routes/middleware. Ze controleren eigenaar/wachtwoord/HTTPS, éénmaligheid, verval, disabled account, ontbreken van private key in adminrespons/modelserialisatie, vervanging en queueing, behoud van bestaande accounts/serverdata bij migratie en rollback, sudo per VM, job-autorisatie en bescherming tegen een achterhaalde ACL-revisie.
- Proxmox-HTTP-fixtures bewijzen dat een afwijkende SSH-hostsleutel geen gast-write veroorzaakt; alleen een passende geregistreerde resource mag de begrensde Guest-Agent-uitvoerder krijgen. Dit is geen live Proxmox-uitvoering.
- 18 Python-tests geslaagd, waaronder drie nieuwe tests die het werkelijke SSH-script uitvoeren met een tijdelijk bestandssysteem en gesimuleerde Linux-account-/procesfuncties. Getest: herhaalde toepassing, sudo geven/intrekken, SSH intrekken en opnieuw geven, weigeren van bestaande onbeheerde accounts en ongeldige/root-accountnamen. Linux/OpenSSH-daemonintegratie is hiermee niet bewezen.
- Chromium: bestaande hoofdflow, lokale IAM en sessieverloop slagen. Nieuwe browserflow maakt via de UI een gebruiker met echte sleutel aan, kiest sudo op een serverpagina, downloadt als eigenaar en weigert een tweede download. De VM-write is gemockt. Alleen voor de lokale HTTP-preview simuleert de test Apache's HTTPS-proxyheader; productie-TLS is niet lokaal getest.
- Pint, JavaScript-syntax en ShellCheck (`-s bash -x -S warning` voor de samengestelde guest-bootstrap) slagen. Windows-regelafbrekingen van de shellresource zijn naar LF genormaliseerd.
- Schermafbeeldingen: `verification/olympra-ssh-acl.png`, `verification/olympra-personal-ssh.png`, vernieuwd `verification/olympra-vm-wizard.png`. De weergave is visueel gecontroleerd; fixturegebruikers zijn geen productieaccounts.
- Productie-installatie op Ubuntu, Docker-build/tmpfs, echte Guest Agent, SSH-login en sudo op een gast zijn **niet uitgevoerd**. Op de bestaande VM 102 zijn geen herstel- of beheerschrijfacties gedaan. Het pakket hervat mislukte uitrollen niet automatisch.
- Beheercontract: private keys versleuteld in app-tmpfs, één download, maximaal zeven dagen; containerherstart wist ze eerder. De healthcheck ruimt verlopen bestanden op. Vervanging, intrekking en disabled accounts werken via een ingeplande gasttaak en vereisen een bereikbare VM. Intrekken van reeds bestaande root-processen of externe sudo-/toegangsregels valt buiten deze ACL.

## Lokaal beheer en vereenvoudiging 0.9.0

- 85 Laravel-tests / 556 assertions geslaagd; Pint en JavaScript-syntax slagen.
  Tests van de verwijderde templatebouwer zijn verwijderd; nieuwe tests dekken
  lokaal gebruikers-/groepsbeheer, rollen, accountblokkering, ACL-intrekking,
  eigen beheerder beschermen en lokale login/achtergrondtoegang zonder Authentik.
- OIDC-tests met Socialite-fixtures: overeenkomend e-mailadres geeft nog geen
  sessie; lokaal wachtwoord is verplicht. Verkeerd wachtwoord, verlopen koppeling,
  providerwijziging, hergebruik, een al elders gekoppeld subject, disabled account
  en breakglass worden geweigerd. Koppelen behoudt account-ID, subject, wachtwoord,
  rol en groepen. Latere logins gebruiken issuer/subject, ook bij ander emailadres.
  Tokens blijven versleuteld en een oud refresh token gaat niet naar een andere
  issuer. Onbekende identiteiten worden niet automatisch aangemaakt. De lokale
  admin kan de provider testen zonder afhankelijkheid van externe rolgroepen.
- Echte SQLite-upgradeproef vanaf de oude vijf migrations met bestaande users,
  ACL's, applicaties, versleutelde GitLab-/provider-tokens en templatebouwtaken:
  IDs/rechten/ciphers behouden, lokale noodlogin blijft aanwezig, groepen overgenomen,
  oude bouwtaken afgesloten. Een vóór de migratie gemaakte databasekopie heeft
  integrity_check=ok en de oude secrets blijven leesbaar met dezelfde APP_KEY.
  Dit bewijst de database-upgrade, niet de volledige Ubuntu/Docker-rollback.
- Chromium: lokaal gebruiker/groep aanmaken, inloggen zonder Authentik, groeps-
  toegang tot een server, admin-API afschermen, lokaal wachtwoordformulier en
  intrekken sessies bij blokkeren slagen. Dashboardstatussen onderscheiden deels
  ingesteld, ingesteld/niet actief en actief. 401 en HTML-419 leiden naar login;
  403 blijft een rechtenfout, geen automatische replay van POSTs.
- Browserflow voor bestaande templates, standaardkeuze, dynamische opslag/bridge
  na nodewijziging, VM-request en auto-deployformulier slaagt zonder JS/HTTP-fouten.
  De verwijderde bouwer is niet meer zichtbaar. Echte read-only nodeOptions-test
  via de nieuwe PHP-client op cem-pve-01: vier geschikte storages en drie bridges.
- Startdiagnose VM 101 was read-only: VM uit, geen starttaak, wel PowerMgmt-recht.
  Gebruiker bevestigt dat handmatig starten werkt. Parameterloze POSTs met '{}'
  zijn gecorrigeerd en getest; een echte nieuwe VM-start met deze release is nog
  niet uitgevoerd. VM 101 is door ons niet gewijzigd of opnieuw ingericht.
- Nog niet uitgevoerd: echte Authentik-client end-to-end, Ubuntu/Docker-build en
  upgrade van deze release op de gebruikers-VM, echte VM-uitrol met nieuwe code.

## Proxmox-overzicht en templates 0.8.0

- Volledige Laravel-suite: 74 tests / 472 assertions geslaagd; Pint geslaagd.
- Nieuwe inventaristests: alleen beheerders zien de clusterinventaris; bestaande
  VM's/LXC blijven read-only, templates worden apart geteld, slechts expliciete
  resourcevelden komen terug, geen auto-import of extra HTTP-writes. Ontbrekende
  configuratie en HTTP-fouten worden niet als een leeg cluster gerapporteerd.
- Cloudimage 24.04 gecontroleerd met HTTP-/procesfixtures: download uit de noble-
  bron, SHA256-controle vóór virt-customize en bestaande Guest Agent-voorbereiding.
  Bestaande 22.04-tests blijven slagen. Ubuntu's echte jammy/noble SHA256SUMS zijn
  geraadpleegd; er is geen echte image gedownload, aangepast, geïmporteerd of geboot.
- Chromium: Proxmox-dashboard, status/nodefilters, zoeken, compacte serverrij,
  mobiele weergave en inline foutweergave slagen met expliciete UI-testfixtures.
  Geslaagde lege inventaris toont de rootless scope en pakket-/servicetellingen.
  Algemene UI-proef met templatekeuze 22.04/24.04, behoud eigen templatenaam,
  VM-wizard en auto-deployformulieren slaagt zonder JS-/HTTP-fouten.
- Installer-defaultnaam wordt vernieuwd; regressietest bewijst behoud van een
  zelfgekozen naam. Geen schemawijziging of automatische import van servers.
- Nog niet uitgevoerd: deze release op de gebruikers-VM installeren, nieuwe
  live-inventaris vanuit die container ophalen en een echte 24.04-template bouwen.

## Branding en Proxmox 0.7.0

- 68 Laravel-tests / 437 assertions geslaagd. Nieuwe regressies voor adminrechten,
  persistente branding, mediaheaders, SVG/te grote beelden/CSS-injectie-afwijzing,
  reset en behoud van andere instellingen. CA-import wijst private keys, niet-CA's,
  verlopen certificaten en te grote bestanden af; de HTTP-client gebruikt de CA
  voor TLS en behoudt deze bij het opslaan van dezelfde Proxmox-koppeling.
- Proxmox-fouten getest voor CA/TLS, DNS, timeout, verbinding, 401, 403 en een
  verkeerd API-responsformaat; exceptiondetails en secrets worden niet getoond.
  Actielimieten hebben eigen sleutels zodat gewone API-verzoeken een branding-
  upload of koppelingstest niet ten onrechte blokkeren.
- Chromium: echte lokale multipart-upload, preview, bewaren over reload/login,
  nieuw logo in zijmenu/login/favicon, primaire loginkleur, reset, mobiel en het
  enkele accountmenu met logout slagen zonder JS-/HTTP-fouten. Gebruik van
  testlogo en observatory-achtergrond; geen bedrijfsmateriaal in het pakket.
- Op uitdrukkelijk verzoek één echte, alleen-lezen Proxmox-test uitgevoerd vanaf
  de Windows-werkplek. Zonder opgegeven CA: issuer niet vertrouwd. Met door de
  gebruiker aangeleverde publieke CA: TLS/IP-validatie geslaagd, HTTP 200 op
  cluster/resources; 3 nodes, 19 VM's, 16 storages en 3 netwerken zichtbaar.
  Ook de nieuwe Olympra PHP-client is met de CA en het token alleen-lezen
  getest: 41 resources opgehaald met werkende TLS-validatie.
  Geen wijzigingen, VM-uitrol of schrijftoegang getest. Token niet opgeslagen
  in projectbestanden of installatiepakket. CA niet voor iedereen meegebundeld.
- Nog niet uitgevoerd: Docker-build, Apache-uploadlimiet en installatie/upgrade
  op de echte Ubuntu-VM. De echte netwerktest is geen proef vanuit die container.

## Werkruimte 0.6.0

- Chromium: login, dashboard, links menu, aparte instellingen, opslaan algemene
  instellingen, servertabs, persoonlijke GitLab, templates, VM-formulier en
  auto-deployformulier gecontroleerd. Desktop 1440px en mobiel 390px; geen
  horizontale pagina-overloop, mobiele menunavigatie werkt. Geen JavaScript-
  fouten of HTTP-fouten in deze proef. Externe Proxmox-/GitLab-acties gebruiken
  fixtures: dit bewijst de formulieren en payloads, niet een echte deployment.
- Eigen SVG-favicon gecontroleerd op de workspace; paginatitel bevat Olympra.
  Achtergrond lokaal meegeleverd, geen externe afbeeldingsdienst vereist.
- Nieuwe HTTP-overzichtstests controleren anonieme afwijzing, server-ACL,
  applicatie-eigendom, takenfilter, aantallen en afwezigheid van webhooksecrets.
- Python: 15 tests geslaagd, inclusief behoud van FQDN/IPv4/IPv6 in de proxyhost,
  aanhalingstekens en afwijzing van onveilige of incompatibele APP_URL-waarden.
- Bash-syntax, ShellCheck en bestaande HTTPS/platform/klok/preflighttests slagen.
- Geen echte Ubuntu/Docker/Foreman-installatie of Proxmox/Auth/GitLab-netwerkproef
  uitgevoerd op deze Windows-werkplek. Die integratiecontrole blijft op de VM.

## Geslaagd

- HTTPS-fout onderzocht tegen het eerder gecontroleerde Foreman 5.0.1-pakket:
  Apache `conf_enabled` is op Debian/Ubuntu standaard undef; de module leest wel
  conf.d en sites-enabled. Olympra geactiveerd als virtual host via a2ensite,
  met controle op daadwerkelijke DUMP_INCLUDES-vermelding. Shell-syntax en
  ShellCheck slagen; HTTPS-shelltests slagen voor lokale SNI/CA-check, expliciete
  proxybypass en diagnostiek bij connectiefouten. Geen echte Apache-herstart op
  de gebruikersserver uitgevoerd; diens logs bevestigen de concrete hoststatus.

- Naamgeving: actieve installer-, secrets-, status-, keyring-, Ansible- en nieuwe
  Docker-/releasepaden gebruiken Olympra. Historische namen staan uitsluitend in
  de afzonderlijke migratiemodule. Migratietests op tijdelijke mappen bewijzen
  behoud van voortgang/secrets, read-only check, conflictafwijzing, bronbehoud bij
  een corrupte kopie en hervatten na publicatie. Repositorytests bewijzen de
  keyringverwijzing en bronbehoud bij conflicten; deploymenttest controleert de
  nieuwe Docker-naam/image/labels en releasemap. Geen echte hostmigratie uitgevoerd.

- Foreman-fout uit de gebruikersinstallatie herleid tot dubbele TLS-File-resources
  in foreman_proxy/config.pp en puppet/server/config.pp. In het eerder op SHA256
  gecontroleerde 5.0.1-installerpakket zijn de betrokken voorwaarden en parameters
  geïnspecteerd: `manage_puppet_group=false` schakelt de dubbele declaratie uit;
  `groups=puppet` behoudt het benodigde groepslidmaatschap. De installer controleert
  na uitvoering de daadwerkelijke leesbaarheid van de sleutel als proxygebruiker.
  Shell-syntax gecontroleerd. Een echte Puppet-cataloguscompile/serviceproef moet
  nog op de Ubuntu-VM gebeuren; die wordt niet als lokaal geslaagd geclaimd.

- Klokcontrole aangepast: Chrony `waitsync` met begrensde wachttijd en maximale
  correctie, geen onmiddellijke afwijzing op de kernelstatus. Shellgedragstests
  met vervangende chronyc/journalctl slagen voor succes, time-out, diagnostiek en
  niet-fatale online/burst-fouten. Shell-syntax gecontroleerd met GNU Bash 5.3.15.
  Geen echte NTP-synchronisatie of klokwijziging op de gebruikersserver uitgevoerd.

- PHP 8.4.16 als lokale ontwikkelruntime; productiecontainer gebruikt PHP 8.4.
- Composer dependency-resolutie en `composer validate --strict`.
- Composer audit tijdens de lockfile-update: geen bekende advisories gemeld.
- Laravel 13.42.0, Filament 5.11.4 en Authentik-provider 5.3.0 vastgelegd in lockfile.
- `php artisan test --compact`: **85 tests, 556 assertions, geslaagd**. Daaronder
  echte Filament/Livewire-login en render, anonieme API-weigering, hostfilters,
  directe toegang tot andere hosts/apps, viewer-restricties, ingetrokken grants,
  persoonlijke versleutelde GitLab-tokens, Authentik-testvoorwaarde, actuele
  groepscontrole, verlopen identiteit, OAuth-state/PKCE en CSRF-weigering,
  Proxmox-tokengebruik en secretmaskering; volledige provisioningvolgorde via
  gecontroleerde API-responses; duplicate VMID/clonefouten; SSH-hostkeyregistratie;
  webhookregistratie, project/branch/secret-controle en deduplicatie; actuele
  branch-SHA; disable/revocation; refresh-tokenrotatie en expliciete offline-grant.
- Templatebeheer: eigen template opslaan/wissen, cloud-init-controle, beheerrechten,
  vermist/verplaatst template, clusterbinding, instellingenbehoud en wijziging
  van de Proxmox-koppeling tijdens validatie. Templatebouw: unieke VMID-reservering,
  upload/import/conversie/default via gecontroleerde API-responses, geen mutaties
  bij imagefouten, behoud van bestaande opslagcontent/digest, geen VM-verwijdering,
  gewijzigde standaard/koppeling en checksum/backing-filecontroles. De echte
  libguestfs-/QEMU-processen zijn hierbij vervangen door gecontroleerde resultaten.
- Migratie terug/vooruit getest: bestaande instellingen, wachtwoordhash,
  GitLab-token en server blijven behouden; auto-deploy start standaard uit.
- PHP formatter: Laravel Pint uitgevoerd.
- Volledige installerreview: entrypoint, platform-/klokmodules, Foreman-flags,
  TLS-/proxyrechten, Docker/systemd/rootless, bronkopie, Compose/migraties,
  SSH-hosttrust en noodlogin/hervatten doorgelopen. Concrete verliespaden bij
  known_hosts en bootstrapcredentials hersteld. Nieuwe tests bewijzen behoud van
  het wachtwoord, blokkeren bij schrijffouten/verkeerde credentials en hervatten
  na een mislukte lokale SSH-controle met hetzelfde wachtwoord.
- ShellCheck 0.11.0 (officiële GitHub-asset, SHA256 vergeleken met assetmetadata)
  uitgevoerd op alle installer-/test-shellbestanden: geen warnings/errors. Eén
  SC2034-suppressie documenteert de globale uitvoervariabelen van platform.sh.
- Extra FQDN-gedragstests slagen voor geldige namen en ongeldige labels. Python:
  **12 tests geslaagd**, inclusief migratie, deploymentnaamgeving en behoud van remote hostkeys/aliasregels,
  idempotentie en weigeren van geïnjecteerde public keys.
- Pakketmanifest bevat SHA256 per bronbestand. Inhoud/ZIP-checksum gecontroleerd;
  daarmee wordt geen afzenderauthenticiteit of volledige OS-werking geclaimd.
- Ubuntu 24.04-route: officiële Noble/5.0- en plugins/5.0-repositorymetadata
  via HTTPS gelezen; Foreman, installer en benodigde plugins beschikbaar.
  Stabiel installerpakket 5.0.1 tegen SHA256 in die metadata gecontroleerd en
  zonder uitvoering geïnspecteerd: OpenVox-defaults en gebruikte SSH/Proxmox-
  moduleparameters aanwezig. OpenVox-releasepakket voor Ubuntu 24.04 bereikbaar.
- GNU Bash 5.3.15 uit de gebundelde Git-runtime (`sh.exe`) gevonden en gebruikt
  voor syntaxcontrole van install.sh, ops/install-hub.sh, ops/platform.sh,
  ops/test_platform.sh, gastbootstrap en verify.sh. Platformgedragstests slagen:
  Noble selecteert 5.0/OpenVox; Jammy/Bookworm behouden 3.19/Puppet; vijf ongeldige
  OS/codenaamcombinaties worden geweigerd zonder oude repositorykeuze te behouden.
  Installer `--help` uitgevoerd. Dit bewijst geen Linux-package-installatie.
- Filament-assets gepubliceerd en Laravel-routes geladen.
- De drie Python-targettests slagen voor geldige GitLab-archieven,
  traversal/absolute paden/symlinks en dubbele bestanden.
- JavaScript-syntaxcheck en echte headless Chromium-browserflow: login,
  serveroverzicht, instellingen, serverdetailpagina, VM-wizard met SSH-gebruiker
  en auto-deploybediening, templatekeuze opslaan/wissen, standaardvoorselectie,
  handmatig overschrijven en het indienen van een templatebouwaanvraag.
  VM-/templateaanvragen en hookregistratie gebruiken in de browser
  lokale testfixtures; er zijn geen echte externe resources aangemaakt. Geen browserfouten of
  HTTP 4xx/5xx in die flow. Screenshots onder `verification/` in de werkmap.
- Compose-YAML inclusief aparte provisioning- en templateworker geparsed met de
  aanwezige Symfony YAML-parser; een eerste poging met Python was niet uitvoerbaar
  doordat PyYAML ontbreekt. JavaScript en de
  ingebedde gast-Pythoncode op syntax gecontroleerd. De Bash-uitvoering zelf
  blijft een Linux-integratietest.

De HTTP-integratietests gebruiken gecontroleerde GitLab/Authentik/Proxmox-
responses. Ze voeren geen acties uit op jullie externe servers. De browser-
preview gebruikt een lokale SQLite-testdatabase, geen echte Docker-data.

## Nog niet uitgevoerd

- Een echte installatie van Foreman, Docker en de hub op Debian of Ubuntu.
- Ansible-syntaxchecks en het volledige Linux-script `bash verify.sh`: er is geen
  geïnstalleerde WSL-distributie/Linux-omgeving. De bovenstaande Bash-parser- en
  platformtests zijn wel op Windows uitgevoerd. Voer verify.sh ook op Linux uit.
- Echte Foreman 5.0/OpenVox-installatie en dependencyresolutie op Ubuntu 24.04,
  AppArmor/RootlessKit-start, certificaten en reboot. De officiële quickstart
  en repositorycontrole zijn geen bewijs dat deze gecombineerde installatie slaagt.
- Docker-imagebuild/Compose-integratie en een echte rootless GitLab-build.
- De nieuwe libguestfs-builderimage, daadwerkelijke Ubuntu-download/customization,
  Proxmox QCOW2-upload/import, storage-contentwijziging en templateconversie.
  Dit zijn nog Linux/Proxmox-integratietests; de builder ondersteunt nu Ubuntu
  22.04 amd64 en verwacht importondersteuning in de Proxmox-API.
- Authentik-login tegen `auth.dero-groep.nl`, echte GitLab-webhookregistratie/
  push-delivery en Proxmox-clone/cloud-init/Guest Agent/bootstrap. Daarvoor ontbreken jullie configuraties
  en een gekoppelde testserver.
- Linux reboot, firewall, back-up/restore, performance, image-vulnerabilityscan
  en onafhankelijke securityreview.

De eerste tests werden door de Windows-sandbox geblokkeerd op tijdelijke
bestanden/loopback. Die zijn opnieuw buiten de sandbox uitgevoerd en geslaagd;
de daadwerkelijke fout in padvalidatie is daarbij hersteld met POSIX-tarpaden.
Er wordt geen Linux-installatie- of productieveiligheid geclaimd.

## Op Linux

```bash
bash verify.sh
sudo bash install.sh
cd /opt/olympra
sudo docker compose ps
sudo docker compose logs --tail=100 app worker provisioner templates
```

Voer vervolgens de acceptatiescenario's uit README.md en PLAN.md uit. Voeg voor
productie in ieder geval een geschikte PHP-webserver, back-up/restorebewijs,
retentie/quotas en echte externe-integratietests toe.

## Lokale testbuild 0.25.0

- Windows: JavaScript-syntaxcontrole en PHP-syntaxcontrole op gewijzigde bestanden.
- Chrome met gesimuleerde API: dashboard, taken, actieve taken, gebruikers, groepen, auditlog, applicaties, servers, instellingen, monitoring, databases, stack en mobiele weergave; zoekfilters en statuswijziging gecontroleerd.
- Geen echte Linux-hub of Uptime Kuma-provider getest; voer eerst acceptatiecontrole uit na een snapshot.

## Lokale testbuild 0.25.1
- TypeScript strict en gebundelde statusmodule: geslaagd.
- Chrome met gesimuleerde API: VM-, stack- en overige categorieën, categoriefilter, stacklink, dashboardgroepen, Proxmox-tab en beheerd-label gecontroleerd. Echte hub niet getest.

## Lokale testbuild 0.25.2
- PHP/JavaScript-syntaxcontrole geslaagd; Chrome-smoketest met gesimuleerde API controleert ook stackinstellingen, resourcekaarten en routeringsbediening.
- Geen live Kuma-provider getest; bevestig HTTP-resultaten op de hub.

## Lokale testbuild 0.25.3
- JavaScript-syntax en Chrome-smoketest met gesimuleerde API geslaagd, inclusief logdialoog, tabbladen en mobiele weergave. Stackoverzicht visueel gecontroleerd.
