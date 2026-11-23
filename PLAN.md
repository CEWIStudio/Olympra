# Olympra — installatie- en testplan

**One place to oversee it all.**

## Aanvulling 0.22.0

Centrale Traefik/cloudflared-VM in Docker, instellingen met afzonderlijke SSH-sleutel/hostkey en domeinnamespace. Eenmalige beperkte edge-helper; bestaande Docker Compose-configuratie wordt bewust niet herschreven. Cloudflare-dashboardtunnel krijgt na bevestiging een wildcard en proxied CNAME, met tijdelijk API-token zonder opslag. Bestaande andere regels blijven behouden; conflicten en gewijzigde versies worden geweigerd.

Per stack is intern standaard; extern vraagt centrale toestemming, wildcard en bevestiging. De helper schrijft interne en externe routes naar afzonderlijke entrypoints, met atomaire bestanden en versies. Bij een wijziging blijft de laatst bevestigde exposure zichtbaar. Verhuizen schrijft het nieuwe doel vóór cutover; herstel schrijft de bron. Acceptatie: echte beperkte SSH-login, Docker-directorywatch, beide entrypoints, Cloudflare TLS/DNS, externe 404 voor een interne stack, LAN-hostnaam en netwerkfirewall, uitschakel-/foutproef en cold move met domein. Geen productieclaim op basis van API-fakes.

## Aanvulling 0.21.0

Catalogusrecepten worden als secretvrije Compose-sjablonen naar de eigen GitLab-repository gebracht en per vaste commit gevalideerd. Runtimegrenzen worden voor alle services samen gecontroleerd; native Dockerfile-apps krijgen Coolify-limieten. Centrale SQL-provisioning is expliciet aan/uit, TLS-getest, per-stack gescheiden en blokkeert herhaling bij onzekere writes. Alle configuratie en credentials blijven versleuteld op de bestaande hub; geen extra beheerserver.

Acceptatie: echte imagebuild met PDO MySQL/PostgreSQL → TLS-test op testdatabase → beperkte testdatabase/account aanmaken → appverbinding met eigen image/CA → resourcegrenzen via Docker inspect en een begrensde belastingproef → twee stackgebruikers zonder hostrechten → herdeploy en cold move zonder credentialwijziging. Geen centrale productieprovisioning vóór deze proeven. Centrale Traefik-routering is vanaf 0.22.0 toegevoegd; zie de afzonderlijke acceptatiestappen.

## Aanvulling 0.20.0

PHP 8.6.0 en compatibele dependencies, een afzonderlijke doel-VM-applicatiebasis en een beperkt netwerkprofiel zijn toegevoegd. Nieuwe hosts gebruiken Olympra op 443; Foreman-beheerpoorten worden lokaal afgeschermd via een eigen nftables-tabel en Kuma bindt op loopback. SSH 22 blijft beschikbaar voor beheer/tunnels. Bestaande installaties schakelen alleen via OLYMPRA_NETWORK_PROFILE=restricted expliciet om. De README beschrijft gewijzigde URL’s, OIDC/webhooks en tunnels. Native Foreman/Apache/nftables-installatie en een reboot op echte Linux blijven acceptatietests.

De doel-VM-standaard staat onder Systeem en paden, geldt alleen voor nieuwe aanvragen en verplaatst geen bestaande data. Rootless apps gebruiken de gekozen apps-submap; native Docker/Coolify-paden blijven volgens hun eigen contract werken.

## Aanvulling 0.19.0

Dezelfde hubhost krijgt de interne Coolify 4.7.5-engine met private PostgreSQL/Redis. Olympra bewaakt gebruikers- en groepsrechten per stack en blijft het enige gebruikersportaal. VM-koppeling vereist expliciete Super-user-bevestiging voor een afzonderlijk technisch sudo-account. Test/Acceptatie/Productie zijn hostomgevingen; meerdere hosts per omgeving blijven mogelijk. OpenTofu beheert VM’s, Ansible de inrichting, Coolify de nieuwe applicatiestacks. Bestaande lokale deploys blijven bestaan.

Acceptatievolgorde: volledige snapshot → upgrade → interne API-test → test-VM koppelen → eigen GitLab-project en read-only deploykey → standaardstack en secret → commitdeployment → rechten testen met twee gewone gebruikers → gecontroleerde cold move met persistente teller → herstelproef. Geen productiegebruik vóór deze echte netwerk-/Linuxproeven. Zie README voor de 2 GiB-volumegrens, downtime, gedeelde hostgrens, vereiste Python-versie en behouden brondata.

De installatiebasis is eenmalig OLYMPRA_ROOT, standaard /srv/olympra; bestaande opslag wordt behouden en de werkelijke paden staan readonly in de hub. Nieuwe migraties zijn niet terugrolbaar zodra de Coolify-koppelingen of verhuishistorie bestaan; herstel de volledige back-up.

## Architectuur

Eén schone Debian 12-, Ubuntu 22.04- of Ubuntu 24.04-server bevat:

```text
Apache HTTPS
  ├── 443: Foreman + PostgreSQL + lokale Smart Proxy / Ansible
  └── 8444: Olympra Laravel 13 / Filament 5
                 ├── PHP-webcontainer + deploymentworker + provisioningworker
                 ├── Eigen SQLite + versleutelde settings/tokens + versleutelde OpenTofu-state
                 ├── Bestaande Authentik (configureerbaar)
                 ├── Eigen GitLab + persoonlijke tokens
                 ├── OpenTofu → Proxmox: VM-lifecycle; API → agentbootstrap
                 └── SSH → gedwongen helper → rootless Docker
```

De lokale rootless testomgeving draait ook op deze machine. Er zijn geen extra
beheer-VM's nodig. Externe targets en Proxmox mogen overal staan waar het netwerk
en de rechten dat toestaan. De huidige installer ondersteunt niet elk OS;
Debian 12 / Ubuntu 22.04 volgen de Foreman 3.19/Puppet 8-route. Ubuntu 24.04
gebruikt de officiële Foreman 5.0/OpenVox 8-route met Noble-repositories en het
Ubuntu-AppArmor-profiel voor RootlessKit. Bestaande installaties krijgen geen
automatische Foreman-majorupgrade. Dit blijft een gecombineerde testserver;
de Foreman-handleiding adviseert een dedicated Foreman-server.

## Geleverde functies

| Functie | Status |
|---|---|
| Lokale accounts, groepen en noodbeheerder | Geïmplementeerd, HTTP-/browser-/upgradeproeven |
| Instelbare naam en slogan | Geïmplementeerd |
| Authentik-client configureren, testen, activeren | Geïmplementeerd; echte externe client nog testen |
| Admin/operator/viewer en server-ACL | Geïmplementeerd, negatieve routetests |
| Persoonlijke GitLab-koppeling en projectkeuze | Geïmplementeerd; netwerk via testresponses geverifieerd |
| Docker-/software-/servicepagina | Geïmplementeerd, lokale browserflow getest |
| GitLab-commit naar rootless container | Worker/helper geïmplementeerd; echte Linux-build nog testen |
| Lokale testserver en eerste inventarisjob | Installer/consolebootstrap geïmplementeerd |
| Proxmox-instellingen en verbindingstest | Geïmplementeerd, token-/autorisatietest |
| Foreman + plugins + Ansible-baseline | Installatiecode aanwezig; echte OS-installatie nog testen |
| Ubuntu 24.04-host | Installerprofiel 5.0/OpenVox 8, Noble-packages/plugins gecontroleerd; echte installatie nog testen |
| VM maken vanuit Olympra | Geïmplementeerd: clone → cloud-init → boot → SSH/Docker-bootstrap → registratie |
| Eigen Proxmox-template als standaard | Geïmplementeerd: live catalogus, cloud-init-controle en voorselectie |
| Automatische Foreman-resource/SSO/RBAC-sync | Niet geïmplementeerd; beheerinterface blijft apart |
| Deploy automatisch na git push | Geïmplementeerd: hookregistratie, secretcontrole, SHA-deduplicatie en headcontrole |
| Achtergrondrechten buiten browsersessie | Lokale accountstatus en ACL-controle; provider-refresh alleen waar nog nodig |
| Volledige Linux-activiteitenaudit | Niet geïnstalleerd |

Deze grenzen zijn bewust zichtbaar; plugininstallatie of een groene webtest
bewijst geen succesvolle VM-provisioning of werkende externe infrastructuur.

## Acceptatie op jullie testserver

1. Installeer op een lege VM. Controleer beide HTTPS-interfaces, de lokale login,
   de worker, inventarisatie en bereikbaarheid na een reboot. Een tweede gewone
   install.sh-run mag geen wachtwoord of sleutel veranderen.
2. Stel jullie GitLab in en koppel je eigen read_api-token. Gebruik de demo-
   repository; kies de exacte commit. Verifieer de container, gekozen poort en
   last-observed-tijd. Test een ongeldige Dockerfile en een container die crasht.
3. Maak Authentik-provider/groepen. Test de login voordat je activeert. Test
   daarna twee gebruikers met ieder een eigen repository en server-ACL.
4. Controleer dat gebruiker A server B niet via lijst, directe API, detail,
   jobs of deployments kan openen. Controleer dat een Viewer een eigen Coolify-stack
   kan aanmaken op een toegewezen VM met zelfbediening, en dat dit geen serverbeheer
   verleent. Trek een hostgrant of groepslidmaatschap in en controleer reads, writes
   en queued jobs.
5. Test tokens intrekken/ontkoppelen, verander de GitLab-URL en laat de Authentik-
   token verlopen. Geen automatische fallback naar een gedeelde GitLab-token.
6. Koppel Proxmox met minimale tokenrechten. Test TLS en de resourceweergave.
   Kies in Olympra een cloud-init-template met Guest Agent en maak een wegwerp-VM.
   Controleer accounts, hardening, rootless Docker, hostkeyregistratie en ACL's.
   Test ook een bezet VMID, ontbrekende Agent, onvoldoende rechten en mislukte clone.
7. Pas de Ansible-baseline twee keer op een gast toe. Test persoonlijke SSH-key,
   verkeerde key, keyrotatie, expliciete intrekking en sudo-toewijzing. Zorg voor
   bewezen console/noodtoegang voordat je globale SSH-instellingen verstrakt.
8. Test een consistente back-up en restore. Upgrade daarna een kopie van de
   testomgeving; controleer dat APP_KEY, accounts, tokens en data behouden blijven.

9. Registreer vanuit de apppagina een GitLab-webhook, push naar de juiste branch
   en controleer de exacte SHA en container. Test andere branch, foute secret,
   dubbele levering, nieuwe head, intrekking en uitschakelen terwijl een taak wacht.
10. Controleer lokale accounts zonder Authentik; laat bij provider-only accounts de access token verlopen terwijl de browser dicht is. Controleer
    achtergrondvernieuwing; ingetrokken refresh tokens/groepen moeten blokkeren.
11. Kies onder Templates een eigen Proxmox-template als standaard. Controleer
    voorselectie, handmatig overschrijven, wissen en een verwijderd/verplaatst template.
12. Bouw een Ubuntu-template vanuit Olympra. Test importopslag met en zonder
    expliciete toestemming voor contenttype import. Controleer checksumresultaten,
    cloud-init-drive, Guest Agent en standaardkeuze; rol daarna een wegwerp-VM uit.
    Test onvoldoende rechten, bezet VMID, importfout en workerstop zonder VM-verwijdering.

## Open vervolgstappen

Een centrale SSH-gebruikersinterface voor latere wijzigingen op bestaande hosts;
secretsbeheer voor apps; versie-/rollback-
beleid; inventarisplanning/retentie; uitgebreidere auditing en optionele
Zabbix-/ICTDesk-koppelingen. Deze uitbreidingen worden niet als geleverd geclaimd.

## Bronnen

Geraadpleegd op 16 november 2026:

- https://theforeman.org/manuals/3.19/quickstart_guide.html
- https://docs.theforeman.org/5.0/Installing_Server/index-foreman-deb.html
- https://github.com/theforeman/foreman_fog_proxmox
- https://socialiteproviders.com/Authentik/
- https://docs.goauthentik.io/add-secure-apps/providers/oauth2/
- https://filamentphp.com/docs/5.x/introduction/installation
- https://docs.docker.com/engine/security/rootless/
- https://docs.gitlab.com/user/project/integrations/webhooks/
- https://docs.gitlab.com/user/project/integrations/webhook_events/
- https://raw.githubusercontent.com/proxmox/qemu-server/master/src/PVE/API2/Qemu/Agent.pm
- https://raw.githubusercontent.com/proxmox/pve-storage/master/src/PVE/API2/Storage/Status.pm
- https://raw.githubusercontent.com/proxmox/qemu-server/master/src/PVE/API2/Qemu.pm
- https://cloud-images.ubuntu.com/jammy/current/SHA256SUMS

De volledige Foreman 5.0 Debian/Ubuntu-installatiehandleiding is nog niet
gereed. De gepubliceerde 5.0-quickstart ondersteunt Ubuntu 24.04 en specificeert
OpenVox 8 en de Noble/5.0-repositories; die route wordt voor nieuwe Noble-hosts
gebruikt. De stabiele repository bood bij controle Foreman/installer 5.0.1 en
de gebruikte Ansible-, Proxmox- en Remote Execution-plugins. Controleer lifecycle,
dependencyresolutie en pluginwerking ook op de echte test-VM.

- https://docs.theforeman.org/5.0/Quickstart/index-foreman-deb.html
- https://voxpupuli.org/openvox/install/
- https://docs.docker.com/engine/install/ubuntu/
- https://docs.docker.com/engine/security/rootless/troubleshoot/


## Uitgevoerd: persoonlijke SSH-toegang (0.10.0)

- Sleutelpaar bij gebruikersaanmaak optioneel (UI standaard aan), bestaande gebruiker kan een sleutel krijgen of vervangen.
- Private key tijdelijk versleuteld in app-tmpfs, zeven dagen geldig, één download via de eigen ingelogde identiteit met lokaal wachtwoord en HTTPS. Geen admin-downloadendpoint; geen private key in de database.
- Gewenste SSH- en sudo-rechten per gebruiker/VM, selecteerbaar bij uitrol en later op de serverpagina. Status met ACL-revisie; intrekking en accountuitschakeling plannen toepassing op de gast in.
- Begrensde Guest-Agent-uitvoerder met VM-/hostkeycontrole; geen generieke root-shell-API. Geen wijziging aan bestaande productie-VM’s uitgevoerd tijdens ontwikkeling.
- Vanaf 0.11.0 zijn Ansible-softwareprofielen, Zabbix-configuratie en centrale Kuma-service opgenomen. Nog open: Kuma-grafieken/monitorstatus in het dashboard, Zabbix API-hostregistratie en adoptie van servers zonder succesvolle Olympra-uitrol.


## Uitgevoerd: GitLab/Ansible-beheer en lokale Kuma-service (0.11.0)

- Aparte lokale Ansible-runtime en technische SSH-sleutel, eerste verbinding via begrensde Guest Agent-bootstrap. Eén uitvoerder voor SSH/sudo, standaardsoftware, Zabbix-agent en VM-pakketupdates.
- Instellingen voor GitLab-project, branch en playbookpaden. Per taak vaste commit, beveiligde archiefextractie, geen impliciete lokale fallback bij GitLab-fouten. Meegeleverde playbooks en GitLab-validatiepipeline vormen het startproject.
- Centrale Zabbix-defaults met optionele PSK; versleutelde profielen en taakplannen. Updates met expliciete rebootkeuze. Status, broncommit en resultaat op de serverpagina en in het taakoverzicht.
- Uptime Kuma als centrale Docker-service op dezelfde server, met duurzame opslag en HTTPS 8445. Geen extra Kuma-VM. Nog geen dashboardgrafieken en geen Kuma/Authentik-SSO.
- Ansible/SSH-uitvoering en de nieuwe Linux-imagebuild moeten nog in de echte Ubuntu-testomgeving worden uitgevoerd. Geen automatische herstelacties op eerder mislukte VM’s.

## Aanvulling 0.12.0

Beheerders kunnen geregistreerde servers en Proxmox-only VM-details openen. Eigen gebruikersprofielen bevatten configureerbare, permanent per identiteit gereserveerde SSH-namen. Ansible past toegang en intrekking toe. Kuma heeft een begrensde Socket.IO-koppeling, versleuteld token, ACL-filtering, echte status/historie en een scheduler op dezelfde hub. Nieuwe succesvolle VM-uitrollen plannen idempotente TCP/22-monitorregistratie in. Zie README voor configuratie en upgradevolgorde; Linux-integratie blijft een uit te voeren praktijkproef.
