# Olympra

## Lokaal deploymentprofiel voor een bestaande Git-stack

Gebruik dit voor beheerde Coolify Compose-stacks met een eerdere geslaagde uitrol, zonder webhook of promotiekoppeling. Andere stacks blijven de bestaande updater gebruiken. Bewaar hostspecificaties en geheimen buiten Git.

1. Installeer de helper via het Coolify-hostplaybook. Plaats als root onder `/etc/olympra/local-profiles/<provider_uuid>/` een vertrouwde `docker-compose.yaml`, `.env` en `profile.json`. Gebruik 0700 voor mappen en 0600 voor bestanden. Gebruik de provider-UUID als Compose-projectnaam.
2. Leg in het JSON-object de Olympra-applicatie-ID als `application`, het numerieke project-ID als `project`, de hostpoort als `port`, de servicenaam naar lokale imagenaam zonder tag als `services`, HTTP-headers als `headers` en GET-paden naar verwachte statuscode als `checks` vast. Gebruik in Compose per service de tag `${OLYMPRA_REVISION}` en vaste benoemde volumes. Houd de oude images beschikbaar.
3. Controleer met `php artisan olympra:local-profile <applicatie-id> <actieve-40-teken-sha>`. Herhaal met `--link` om de koppeling op te slaan. De koppeling wijzigt geen containers.
4. Gebruik uitsluitend vertrouwde repositories. Ga naar Repository-update en kies **Update uitvoeren**. De worker haalt het bronarchief van de bevestigde commit op met de bestaande repositorykoppeling. De host bouwt ontbrekende images met Docker BuildKit. Aanmeldgegevens en het lokale profiel komen niet in de bouwcontext. Alleen gewone bestanden en mappen worden ondersteund, tot 50 MiB gecomprimeerd en 256 MiB uitgepakt. De bouwfase heeft maximaal 285 seconden. Controleer bij problemen ook de bereikbaarheid van de benodigde registries.
5. Bij een mislukte start of HTTP-controle probeert de helper de oude images terug te zetten. Bij een onderbreking of mislukte terugval blokkeert `pending.json` verdere acties. Controleer handmatig de services, opslag en bereikbaarheid voordat je het journaal vrijgeeft. Terugval draait geen gegevensmigraties terug.

### Bouwinstellingen op de doelhost

Zonder extra instellingen gebruikt elke service het Dockerfile in de hoofdmap. Definieer bij verschillende services in `profile.json` een object `builds` met dezelfde sleutels als `services`. Paden zijn relatief aan de repository. Een voorbeeld voor twee services volgt hieronder.

```json
{
  "builds": {
    "api": {"context": ".", "dockerfile": "docker/Dockerfile", "target": "api"},
    "web": {"context": "web", "dockerfile": "web/Dockerfile"}
  }
}
```

Elke service krijgt een eigen imagenaam. De worker controleert de image-ID en het OCI-revisielabel, valideert de branch opnieuw en start daarna de bestaande Compose-uitrol. Bij een bouwfout blijven de actieve containers draaien. Laat de helper op bestaande hosts mee bijwerken vóór gebruik.

Een beheerder kan per service met `reuse` een eerder gecontroleerde eerste bouwfase vastleggen. Leg de oorspronkelijke image, revisie en image-ID vast, alle invoerpaden, de grens met de volgende fase, de bron- en doelmap en de fasenaam. Bereken de controlewaarde met `layer_digest` op de gecontroleerde bron. Veranderde invoer of bouwstappen vereisen hercontrole op een geschikte bouwmachine. Bewaar de referentie-image op de host.

**Olympra** combineert **Olympus**, de berg waar volgens de Griekse mythologie de goden woonden, met **infra**, kort voor infrastructuur. De naam verwijst naar wat de hub biedt: één plek vanwaar je je servers, applicaties en databases overziet en beheert.

Olympra is een webomgeving voor het beheren van je eigen infrastructuur. Vanuit één hub rol je VM’s uit op Proxmox, beheer je Linux-servers en deploy je applicaties vanuit GitHub, GitLab of een Docker-image via Coolify.

- **Servers** · Richt VM’s in met OpenTofu en Ansible en beheer SSH- en sudo-toegang per server.
- **Applicaties** · Rol repositorystacks en Docker-stacks uit via Coolify. Controleer updates, beheer toegang en verhuis ondersteunde stacks tussen omgevingen.
- **Databases voor Test** · Laat gebruikers hun eigen PostgreSQL-databases aanmaken en beheren via pgAdmin.
- **Monitoring** · Bekijk beschikbaarheid via Uptime Kuma en koppel desgewenst een bestaande Zabbix-server.

De hub draait op een eigen VM of fysieke server. Gebruikers melden zich aan met een lokaal account of via Authentik.

- **Installatiepakket** · [0.25.10 bij GitHub Releases](https://github.com/CEWIStudio/Olympra/releases/tag/v0.25.10), met installatie-ZIP en SHA-256-checksum.

Ga naar [Installatie](#installatie) of [Eerste configuratie](#eerste-configuratie). Doorloop de [acceptatietests](#acceptatietests) in een testomgeving. De uitgevoerde controles en open praktijktests staan in [VERIFICATION.md](VERIFICATION.md).

## Inhoud

- [Wat is Olympra?](#wat-is-olympra)
- [Functies en huidige grenzen](#functies-en-huidige-grenzen)
- [Architectuur](#architectuur)
- [Gebruikers, groepen en rechten](#gebruikers-groepen-en-rechten)
- [Installatie](#installatie)
- [Eerste configuratie](#eerste-configuratie)
- [VM’s uitrollen en beheren](#vms-uitrollen-en-beheren)
- [Ansible en standaardsoftware](#ansible-en-standaardsoftware)
- [Applicaties en stacks](#applicaties-en-stacks)
- [Databasehost voor Test](#databasehost-voor-test)
- [Stackcatalogus en centrale database](#stackcatalogus-en-centrale-database)
- [Domeinroutering voor stacks](#domeinroutering-voor-stacks)
- [Stacks verhuizen](#stacks-verhuizen)
- [Stack verwijderen](#stack-verwijderen)
- [Monitoring en inventarisatie](#monitoring-en-inventarisatie)
- [Branding](#branding)
- [Mappen en persistente gegevens](#mappen-en-persistente-gegevens)
- [Beveiliging](#beveiliging)
- [Upgrades, back-ups en herstel](#upgrades-back-ups-en-herstel)
- [Ontwikkelen en testen](#ontwikkelen-en-testen)
- [Acceptatietests](#acceptatietests)
- [Publiceren op GitHub](#publiceren-op-github)
- [Versiehistorie](#versiehistorie)
- [Documentatie en licentie](#documentatie-en-licentie)

## Wat is Olympra?

Olympra geeft beheerders en gebruikers één plek voor het dagelijkse beheer van hun toegewezen infrastructuur. Een typische workflow is:

1. Een Super user koppelt Proxmox, kiest een bestaand cloud-init-template en stelt standaarden in.
2. Een bevoegde beheerder vraagt een VM aan met resources, netwerk en toegang.
3. OpenTofu maakt de VM; de bootstrap en Ansible richten de gast in.
4. De hub verzamelt inventaris en voert de ingestelde monitoringregistraties uit.
5. Een Super user kan de VM expliciet aan Coolify koppelen voor applicatiestacks.
6. Een stackeigenaar deployt vanuit een GitHub- of GitLab-repository en ziet alleen de toegestane stacks.

Olympra heeft een Laravel/PHP-backend met Filament en een eigen vormgegeven werkruimte op `/workspace`. Langdurige acties draaien in achtergrondworkers. De browser toont taakstatussen en laatst opgehaalde gegevens.

GitHub host de broncode en releases van **Olympra zelf**. Applicatiestacks kunnen ook rechtstreeks uit GitHub of GitLab komen. Eigen Ansible-playbooks gebruiken een afzonderlijke GitLab-koppeling.

## Functies en huidige grenzen

| Onderdeel | Beschikbaar in de huidige code | Grens of aandachtspunt |
| --- | --- | --- |
| Accounts | Lokale gebruikers, groepen, rollen en noodbeheerder | Authentik is optioneel |
| SSO | Authentik via OpenID Connect, met bevestigde accountkoppeling | Een gelijk e-mailadres alleen geeft geen toegang |
| Proxmox | Resourceoverzicht, templates, dynamische opslag en bridges | Een ingelezen VM is nog geen beheerde Linux-server |
| OpenTofu | Nieuwe VM's en gecontroleerde wijzigingsplannen | Verwijderen verloopt via een afzonderlijke bevestigde actie in VM-beheer |
| Ansible | SSH-policy, sudo, standaardpakketten, Zabbix-agent en pakketupdates | Eigen playbooks moeten het beheercontract blijven uitvoeren |
| GitLab-playbooks | Vaste broncommit per taak en publiceren van meegeleverde playbooks | Een push start niet vanzelf updates op alle VM’s |
| Inventarisatie | Containers binnen de beheerde deployomgeving, pakketten en services | Geen volledige Linux-activiteitenaudit |
| Uptime Kuma | Centrale service, statuslijst, grafiekpopup en VM-monitorregistratie | Eigen beheerlogin |
| Zabbix | Centrale agentinstellingen en optionele API-hostregistratie | Bestaande externe Zabbix-server/proxy nodig |
| Coolify | VM-koppeling, GitHub- en GitLab-applicaties, Compose-stacks, bediening en logs | Begrensde set native functies |
| Stackrechten | Eigenaar plus bekijken/beheren voor gebruikers en groepen | Hostbeheerders kunnen hostdata benaderen |
| Stackverhuizing | Gecontroleerde verhuizing door een superuser, met behoud van brondata | Downtime en maximaal 2 GiB aan ondersteunde lokale named volumes |
| Branding | Naam, slogan, kleuren, logo en achtergrond | Centrale instellingen |
| Foreman | Meegenomen in het installatiepakket | Eigen interface, geen automatische RBAC-synchronisatie |

## Architectuur

```mermaid
flowchart TB
    People[Gebruikers en beheerders] --> Web
    subgraph Hub[Één Olympra-server]
        Web[Apache HTTPS en Olympra Laravel / Filament]
        Web --> Queue[Workers en scheduler]
        Web --> Data[SQLite, instellingen en taakgegevens]
        Queue --> Tofu[OpenTofu]
        Queue --> Ansible[Ansible-runner]
        Queue --> Coolify[Interne Coolify-engine]
        Coolify --> NativeData[Eigen PostgreSQL en Redis]
        Web --> Kuma[Centrale Uptime Kuma]
        Foreman[Foreman en Smart Proxy]
    end
    Web -. optionele SSO .-> Authentik[Bestaande Authentik]
    Queue --> Repos[GitHub / GitLab voor applicatiecode]
    Ansible --> GitLab[GitLab voor eigen playbooks]
    Tofu --> Proxmox[Proxmox-cluster]
    Proxmox --> VMs[Test / Acceptatie / Productie VM’s]
    Ansible --> VMs
    Coolify --> VMs
    VMs --> Zabbix[Bestaande Zabbix-server of proxy]
```

De webapp, deploymentworker, provisioningworker en scheduler gebruiken dezelfde Olympra-code. OpenTofu draait binnen de provisioningomgeving; er is geen aparte OpenTofu-server of externe state-service nodig.

Coolify draait met eigen database en Redis op hetzelfde systeem. De native interface en databases hebben geen gepubliceerde poorten. Olympra communiceert via een intern Docker-netwerk. De native localhostserver wordt uitgeschakeld; de engine krijgt geen root-SSH-toegang tot de Olympra-host.

De interne Coolify-database gebruikt PostgreSQL 16.16. Bij een upgrade vanaf PostgreSQL 15 stopt de installer Coolify tijdelijk, maakt een logische back-up en herstelt die in een afzonderlijke PostgreSQL 16-datamap. De PostgreSQL 15-datamap en de back-up blijven bewaard onder `/var/lib/olympra-coolify`. Als het herstel mislukt voordat de nieuwe datamap is geplaatst, probeert de installer de eerder actieve Coolify-service te herstarten.

Foreman is een afzonderlijke beheeromgeving naast Olympra. De huidige VM-uitrol en gastinrichting lopen rechtstreeks via OpenTofu, Proxmox en Ansible. Foreman is geen voorwaarde voor een gebruiker om een serverpagina te openen.

Eén hub betekent ook één gezamenlijk uitvalpunt. Deze versie levert geen high-availability-opstelling. Capaciteit hangt af van het aantal hosts, inventarisjobs, deployments en builds.

## Gebruikers, groepen en rechten

### Serverrollen

| Rol | Serverpagina’s | Beheeracties | Persoonlijke SSH en sudo |
| --- | --- | --- | --- |
| **Super user** | Alle servers | Alle servers, centrale instellingen en accountbeheer | Op alle daarvoor beheerde VM’s, met persoonlijke sleutel |
| **Beheerder** | Toegewezen servers | Beheer op de toegewezen servers | Op dezelfde beheerde VM’s, met sudo |
| **Gebruiker** | Toegewezen servers | Alleen bekijken | Geen persoonlijke SSH of sudo via de serverrol |

Directe toewijzingen én groepen kunnen servertoegang geven. Verwijder bij intrekken alle routes die nog toegang geven. De interne rolwaarden zijn voor compatibiliteit `admin`, `operator` en `viewer`.

De automatische SSH-policy geldt voor succesvol door Olympra uitgerolde VM’s met ingerichte Ansible-beheerverbinding. Een alleen uit Proxmox ingelezen of handmatig geregistreerde host wordt niet stilzwijgend overgenomen.

Rechten worden op de API en opnieuw vóór achtergrondtaken gecontroleerd. Linux-rechten zijn pas gewijzigd als Ansible op de VM slaagt. Een onbereikbare VM kan dus nog oude Linux-rechten hebben. Reeds begonnen externe acties of eerder verkregen root-processen worden niet automatisch teruggedraaid.

### Persoonlijke SSH-sleutels

Via gebruikersbeheer kan Olympra een Ed25519-sleutelpaar genereren. De publieke sleutel kan vooraf aan beheerde VM’s worden toegewezen. De private sleutel kan uitsluitend via de eigen login één keer worden gedownload, met de vereiste wachtwoordbevestiging. Een beheerder downloadt die niet namens de gebruiker.

De tijdelijke private sleutel staat versleuteld in de app-tmpfs en heeft een beperkte geldigheid. Een app-/containerherstart kan een nog niet opgehaalde sleutel wissen. Bewaar een gedownloade sleutel zelf veilig; vervang de sleutel als de download niet meer beschikbaar is.

Linux-accountnamen worden centraal gereserveerd op basis van de voornaam en het laatste achternaamdeel:

| Naam | Standaard SSH-account |
| --- | --- |
| Jan Jansen | `jja` |
| Eva de Boer | `ebo` |
| Tim van der Meer | `tme` |

Bij een conflict volgt een suffix, bijvoorbeeld `jja2`. Bestaande namen veranderen niet vanzelf na een naamswijziging. Oude reserveringen blijven behouden. Een vreemd bestaand Linux-account op een VM wordt niet automatisch overgenomen.

### Rechten op stacks

Een stack heeft een eigenaar en kan expliciete gebruikers- en groepsrechten krijgen: **bekijken** of **beheren**. Alleen een Super user wijzigt deze ACL. Stackbeheer kan worden toegekend zonder beheer over de host of andere stacks.

Een stacktoewijzing geeft geen host-SSH of sudo. Alleen de eigenaar, Super users en gebruikers met een persoonlijke of groepsgebonden stacktoewijzing hebben toegang in Olympra. Linux-beheerders kunnen via de host wel bij hostdata. Voor onderling niet vertrouwde workloads is een afzonderlijke VM de sterkere scheiding.

De hub-ACL beveiligt de bediening in Olympra. De gepubliceerde applicatie zelf heeft waar nodig eigen authenticatie en netwerkbeveiliging nodig.

### Uitschakelen en verwijderen

Een Super user kan accounts uitschakelen of verwijderen. Je eigen account en de noodbeheerder zijn beschermd tegen verwijderen. Bij verwijderen worden lokale toegang, sessies en persoonlijke koppelingen ingetrokken en wordt SSH-intrekking ingepland.

VM’s, applicaties, taakgeschiedenis en accountnaamreserveringen blijven behouden. Er is geen herstelknop. Dezelfde persoon opnieuw aanmaken creëert een nieuwe identiteit die oude servertoewijzingen of Linux-bestanden niet overneemt.

## Installatie

### Systeemvereisten

De huidige installer accepteert deze **schone amd64-systemen met systemd**:

| Besturingssysteem | Installerprofiel |
| --- | --- |
| Ubuntu 24.04 LTS | Foreman 5.0 / OpenVox 8 |
| Ubuntu 22.04 LTS | Foreman 3.19 / Puppet 8 |
| Debian 12 | Foreman 3.19 / Puppet 8 |

Dit is de OS-allowlist van het pakket, geen bewijs dat iedere combinatie end-to-end is getest. Ubuntu 26.04 wordt door deze versie niet ondersteund.

| Resource | Installerminimum | Startpunt voor de gecombineerde testhub |
| --- | --- | --- |
| CPU | 4 vCPU | 6 vCPU |
| Geheugen | 8 GiB | 16 GiB |
| Opslag | 80 GiB disk, bij eerste installatie minstens circa 40 GB vrij onder `/var` | 120 GiB of meer, met ruimte voor images en archieven |

Deze aanbeveling is test-sizing, geen capaciteitsgarantie. De installer weigert een schone installatie bij bestaande Foreman-/Apache-/PostgreSQL-/Docker-installaties. Hij is geen algemene installer voor een bestaande applicatieserver.

Verder nodig: vast IPv4, een lowercase FQDN naar dat adres, tijdsynchronisatie en uitgaand verkeer voor pakketbronnen en registries. Doel-VM’s en externe API’s moeten vanuit de hub bereikbaar zijn.

### 1. Hostnaam en resolutie

Gebruik een eigen hostnaam. Voorbeeld:

```bash
sudo hostnamectl set-hostname olympra.example.internal
getent ahostsv4 olympra.example.internal
```

Zonder eigen DNS-server kun je de naam op de hub in `/etc/hosts` koppelen aan het **vaste VM-IP**, niet aan `127.0.0.1` of `127.0.1.1`. Zorg ook op de beheerwerkplek voor naamresolutie, bijvoorbeeld via diens hosts-bestand.

De installer configureert geen externe DNS, DHCP of firewall. Voor gebruik via alleen een IP moeten ook de openbare applicatie-URL, eventuele OIDC-redirects en de TLS-certificaatidentiteit daarmee overeenkomen. Alleen een andere URL in de adresbalk is onvoldoende.

### 2. Het volledige releasepakket uitpakken

Kopieer `Olympra-testinstallatie-0.25.10.zip` uit de gecontroleerde release naar de hub:

```bash
sudo apt-get update
sudo apt-get install -y unzip
mkdir -p "$HOME/olympra-installer"
unzip -o "$HOME/Olympra-testinstallatie-0.25.10.zip" -d "$HOME/olympra-installer"
cd "$HOME/olympra-installer"
sha256sum --check MANIFEST.sha256
sudo bash ./install.sh --check
```

Gebruik een aparte bronmap buiten de applicatie-/datamappen. Kopieer niet alleen `install.sh`: het complete pakket en bijpassende manifest zijn vereist.

`--check` controleert manifest, platform, FQDN/IP en resources zonder installatie. Het bewijst geen geslaagde APT-, Foreman-, Docker- of API-integratie. Het manifest detecteert gewijzigde bestanden; het is geen digitale handtekening van de uitgever.

### 3. Installeren

```bash
sudo bash ./install.sh
```

Een nieuwe installatie gebruikt standaard `OLYMPRA_ROOT=/srv/olympra`. Een andere basis onder `/srv` kies je vóór de eerste installatie:

```bash
sudo env OLYMPRA_ROOT=/srv/platformhub bash ./install.sh
```

De keuze wordt vastgelegd in `/etc/olympra/paths.json`. Later aanpassen van de variabele verplaatst bestaande data niet.

Het script configureert tijdsynchronisatie, Foreman, Docker, Olympra en achtergrondservices, Uptime Kuma en de interne Coolify-engine. Externe VM’s en applicaties worden pas na een bewuste actie in de hub aangemaakt.

Bij een nieuwe installatie start de JVM van Puppet Server met een heap van 1 GiB en kan die bij belasting doorgroeien tot 2 GiB. De reguliere Olympra-upgrade past de heapinstellingen van een bestaande Puppet Server niet aan. Wil je dezelfde instelling toepassen op een bestaande VM, plan dan een onderhoudsmoment voor `sudo foreman-installer --puppet-server-jvm-min-heap-size=1G --puppet-server-jvm-max-heap-size=2G`. Controleer na afloop of Puppet Server actief is en een gebruikelijke catalogusaanvraag verwerkt.

Bij een werkelijk gestarte maar afgebroken eerste installatie:

```bash
sudo bash ./install.sh --resume
```

Volg de foutmelding en het genoemde logbestand. `--resume` is niet voor een eerste run; `--upgrade` vereist een voltooide installatie.

### 4. Eerste login

Open `https://<hub-hostnaam>/workspace` bij het beperkte standaardprofiel. Bestaande legacy-installaties gebruiken `https://<hub-hostnaam>:8444/workspace`. De lokale noodbeheerder is `breakglass@olympra.local`. Het wachtwoord wordt per installatie gegenereerd:

```bash
sudo less /root/olympra-secrets/olympra-breakglass.txt
```

Er is geen publiek standaardwachtwoord. Bewaar de noodlogin in een kluis en maak een eigen individueel Super-user-account voor dagelijks beheer. Foreman en Uptime Kuma hebben hun eigen beheerlogin.

Verifieer en vertrouw de gebruikte CA of plaats een passend intern vertrouwd certificaat. Schakel certificaatcontrole niet uit om een verkeerde hostnaam of onbekende CA te omzeilen.

### Interfaces en poorten

| Interface | Adres / poort | Bereik |
| --- | --- | --- |
| Olympra | HTTPS `443` | Extern bereikbaar; legacy-profiel gebruikt 8444 |
| Foreman | HTTPS `9443`, HTTP `9080` | In restricted door firewall tot lokale verbindingen beperkt; via SSH-tunnel |
| Uptime Kuma | `127.0.0.1:8445` | Alleen lokaal; beheer via SSH-tunnel |
| SSH op de hub | TCP `22` | Systeembeheerders |
| Foreman Smart Proxy | HTTPS `8443` | In restricted alleen lokale verbindingen; externe agents vallen buiten dit profiel |
| Olympra-backend | `127.0.0.1:3100` | Alleen lokaal, achter Apache |
| Kuma-backend | `127.0.0.1:3301` | Alleen lokaal, achter Apache |
| Native Coolify / PostgreSQL / Redis | Geen gepubliceerde hostpoorten | Interne containernetwerken |
| Applicaties | Gekozen hostpoort, doorgaans `20000–40000` | Op de betreffende deployment-VM |

Het beperkte profiel installeert een eigen nftables-tabel voor IPv4 én IPv6 met alleen nieuwe TCP-verbindingen naar **22 en 443**, loopback, noodzakelijke ICMP en antwoordverkeer. De oude beheerpoorten worden expliciet afgewezen; bestaande andere firewalltabellen worden niet gewist. Een bestaande firewall kan de toegestane poorten nog steeds blokkeren. Regels worden via een eigen systemd-service hersteld na reboot. Beheer daarom ook consoletoegang en test opnieuw na een reboot; een beheerder die de regels handmatig verwijdert kan de bescherming ongedaan maken.

Deze hostregels beschermen de hub-input. Ze veranderen niet automatisch de netwerkpolicy of applicatiepoorten op doel-VM’s. Container-forwarding moet je afzonderlijk beoordelen als je later zelf publieke Docker-poorten op de hub toevoegt.

Kuma-beheer via de interne HTTP-backend in een versleutelde SSH-tunnel:

```bash
ssh -N -L 3301:127.0.0.1:3301 beheerder@<hub-hostnaam>
```

Open daarna `http://127.0.0.1:3301` op die werkplek. Kuma-dashboardgegevens blijven intern werken zonder deze tunnel. Foreman gebruikt bijvoorbeeld `-L 9443:127.0.0.1:9443`; laat de certificaathostnaam op de werkplek naar het tunneladres verwijzen. Gebruik de naam die bij het certificaat hoort, niet een TLS-controle-omzeiling. Houd rekening met Foreman-redirects en forward zo nodig ook Olympra 443 als dezelfde hostnaam lokaal wordt omgezet.

## Eerste configuratie

### Hubnaam en publieke URL

Onder **Instellingen → Algemeen** stel je de hubnaam en de publieke HTTPS-URL in. De hubnaam verschijnt op het aanmeldscherm, in de werkruimte en bij de ingebouwde hub op het dashboard. De publieke URL bepaalt de aanmeldredirects en links. Laat het veld leeg om de installatie-URL te gebruiken.

Open Olympra via de **actieve URL** en kies **Actieve URL testen** om de aanmeldredirect, het Livewire-script en het verzendadres van het formulier te controleren. Werk bij een domeinwijziging ook eventuele Authentik-callbacks en bestaande GitLab-webhooks bij. Voor het logo, de achtergrond en de kleuren ga je naar [Branding](#branding).

### SMTP en welkomstmail

Open **Instellingen → E-mail** als superuser. Stel de SMTP-server, poort, TLS-modus, afzender en eventuele inloggegevens in. Sla op en stuur een testmail naar het e-mailadres van je eigen account. Zodra dat werkt, kun je welkomstmail inschakelen.

Het onderwerp en de tekst ondersteunen `{hubnaam}`, `{naam}` en `{aanmeldlink}`. Olympra verstuurt de mail via de achtergrondworker bij het aanmaken van een actief account via Gebruikersbeheer. Het accountwachtwoord wordt niet meegestuurd.

Zodra SMTP is ingesteld kunnen gebruikers van actieve lokale accounts via **Lokaal wachtwoord vergeten?** een eenmalige resetlink aanvragen. Die blijft standaard 60 minuten geldig. Gebruikers met een gekoppelde Authentik-identiteit herstellen hun wachtwoord bij Authentik. Het standaard noodaccount heeft een `.local`-adres en kan daardoor alleen resetmail ontvangen als mailbezorging voor dat adres is ingericht.

### Proxmox

Onder **Instellingen → Proxmox**:

1. Vul de API-URL in, bijvoorbeeld `https://pve.example.internal:8006`, zonder API-pad.
2. Vul het token-ID in, bijvoorbeeld `olympra@pve!hub`, en het bijbehorende secret.
3. Sla op; test de opgeslagen verbinding.
4. Upload indien nodig de publieke Proxmox-CA. Hostnaam- en certificaatcontrole blijven actief.
5. Open **Templates** en kies een geldig template als standaard.

Een leestest bewijst geen clone-, schijf-, netwerk-, Guest Agent- of startrechten. Gebruik een apart technisch token en valideer rechten op de gekozen resources met een testuitrol.

### Lokale accounts en optioneel Authentik

Maak eerst lokale groepen en accounts aan. Olympra blijft bruikbaar zonder Authentik.

Maak voor SSO in Authentik een confidential OAuth2/OpenID-provider met authorization code en PKCE/S256. Gebruik scopes `openid`, `profile`, `email` en de exacte callback:

```text
https://<hub-hostnaam>/auth/authentik/callback
```

Voeg bij een legacy-installatie `:8444` toe aan de callback. Vul issuer, client-ID en clientsecret in bij **Instellingen → Authentik**. Test voordat je activeert. Bij een gelijk e-mailadres bevestigt een bestaande gebruiker één keer met zijn lokale wachtwoord; daarna geldt de vaste issuer/subject-koppeling. Onbekende adressen worden niet automatisch geregistreerd. De noodbeheerder blijft lokaal beschikbaar.

### GitLab

Stel bij **Instellingen → GitLab-server** de eigen GitLab-URL in. Gebruikers koppelen vervolgens onder **Mijn GitLab** hun eigen account/token. Projectkeuze en deployments gebruiken die persoonlijke identiteit.

Tokenrechten verschillen per handeling: code lezen, webhooks registreren en deploykeys aanmaken vereisen niet dezelfde bevoegdheden. De eerste Coolify-repositorykoppeling vereist `api`-scope en Maintainer-rechten op het project. De aangemaakte repository-deploykey zelf krijgt alleen leesrechten.

Bij een interne CA kunnen publieke `.crt`-certificaten vóór de build in `portal/certificates/` worden geplaatst. Bouw opnieuw via de upgrade. Voeg nooit een private CA-key toe aan de repository.

## VM’s uitrollen en beheren

### Templates blijven in Proxmox

Maak en onderhoud het basistemplate in Proxmox. Olympra selecteert bestaande templates; de eerdere eigen cloudimagebouwer is verwijderd.

De huidige OpenTofu-uitrol verwacht een schoon Debian-/Ubuntu-amd64-QEMU-template met BIOS, één systeemschijf, cloud-init-drive, OpenSSH en vooraf geïnstalleerde QEMU Guest Agent die bij gastboot start. EFI-/TPM-templates vallen buiten het huidige contract. Zorg voor unieke machine-ID’s en hostkeys bij klonen en plaats geen persoonlijke credentials of applicatiedata in het template.

Root-login via SSH staat in de beheerde gastconfiguratie uit. Eventuele lokale root-noodtoegang via de Proxmox-console richt je bewust in je template/noodprocedure in. Olympra levert geen gedeeld standaardwachtwoord daarvoor.

### Een nieuwe VM

Via **VM uitrollen** kies je template, node, VMID, hostname, resources, opslag, bridge/VLAN en DHCP of vast IPv4. Opslag en bridges worden voor de gekozen node opgehaald. Kies servertoegang en of het standaardsoftwareprofiel moet worden toegepast.

De workflow bestaat uit:

1. Template, rechten en VMID controleren.
2. OpenTofu-configuratie genereren en de VM klonen/configureren/starten.
3. Wachten op Guest Agent en cloud-init; de gast bootstrap uitvoeren.
4. Technische beheerverbindingen en SSH-hostkeyvertrouwen vastleggen.
5. Ansible voor persoonlijke toegang en ingestelde standaardsoftware uitvoeren.
6. De server registreren, inventaris verzamelen en monitoringregistraties verwerken.

Een mislukte taak verwijdert de VM niet automatisch en hergebruikt het VMID niet stilzwijgend. Bekijk de fase, Proxmox-taak en zo nodig `/var/log/olympra-bootstrap.log` op de gast. Start geen tweede uitrol over een onbekend resultaat heen.

### Bestaande of ingelezen VM’s

Een VM kan in Proxmox zichtbaar zijn zonder een gecontroleerde Olympra-beheerverbinding. Resourcegegevens kunnen dan beschikbaar zijn, maar nog geen Docker-/software-inventaris, Ansible of persoonlijke SSH-policy. Dat onderscheid wordt op de serverpagina getoond.

Er is geen automatische OpenTofu-import van bestaande VM’s. Alleen aanwezigheid in het serveroverzicht geeft Olympra geen infrastructuureigenaarschap.

#### Een bestaande VM registreren

1. Meld je aan als Super user en open **Servers → VM’s op Proxmox**. Zoek de bestaande QEMU-VM op naam of VMID.
2. Open de VM, kies **Bestaande VM registreren** en vul haar IPv4-adres in. Controleer het adres op de gast zelf. Laat **SSH-inventarisatie inschakelen** uit als de beheerverbinding nog niet is voorbereid.
3. Klik op **Registreren**. Olympra slaat de VM-identiteit op en toont status, CPU en RAM via Proxmox. De gast en schijven worden bij registratie niet aangepast. De registratie geeft geen OpenTofu-, Ansible- of Coolify-beheer.

#### SSH-inventarisatie toevoegen

1. Richt op de gast een afzonderlijk, beperkt SSH-account in, bijvoorbeeld `olympra-apps`. Installeer [de targethelper](ops/target.py) als uitvoerbaar bestand van `root` op `/usr/local/libexec/olympra-target`. Laat een root-owned wrapper uitsluitend `{"action":"inventory"}` aan de helper doorgeven. Autoriseer alleen de publieke Olympra-sleutel voor die wrapper met `restrict,command="…"`. Het inventarisatieaccount heeft geen sudo of lidmaatschap van de Docker-groep nodig.
2. Lees de ED25519-vingerafdruk uit op de console van de VM met `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`. Vergelijk die met de sleutel die de gast via SSH aanbiedt. Registreer de geverifieerde sleutel in `/var/lib/olympra/.ssh/known_hosts` op de hub.
3. Open in Olympra de server en kies **Onderdeel → SSH-inventarisatie**. Schakel inventarisatie in, vul het technische account en de SSH-poort in en sla op. Kies **Acties → Inventaris vernieuwen**. Volg de uitvoering onder **Taken**.

Na een geslaagde inventarisatie zie je de softwarepakketten en services. Het aantal containers blijft onbekend zolang er via het beperkte account geen Docker-inventaris beschikbaar is.

Voor systeem-Docker kan een lokale, door root uitgevoerde collector periodiek alleen naam, image, status en poorten publiceren naar `/run/olympra-docker-inventory/inventory.json`. De [bestaande collector](ops/hub-docker-inventory.py) schrijft dit overzicht atomair. Geef het inventarisatieaccount leesrecht op dit bestand. Het account krijgt geen toegang tot de Docker-socket.

Registreer een bereikbaarheidsmonitor via **Instellingen → Uptime Kuma**. Voor een bestaande VM maakt Olympra een TCP-monitor voor de ingestelde SSH-poort. Voor een specifieke webservice kun je in Kuma een HTTP(S)-monitor maken en die via **Monitors koppelen** aan de VM verbinden.

Voor persoonlijke SSH-toegang kies je als Super user **Onderdeel → Persoonlijke SSH → SSH-beheer inschakelen**. Dit vereist SSH op poort 22, een werkende QEMU Guest Agent en een geverifieerde hostsleutel. Olympra richt een apart technisch Ansible-account in. Wijs daarna via **Gebruikers** de VM toe aan een Beheerder met een persoonlijke SSH-sleutel. Op bestaande VM’s verleent deze toewijzing persoonlijke SSH-toegang zonder sudo. Bestaande Linux-accounts blijven buiten de Olympra-policy tenzij ze al aantoonbaar door Olympra worden beheerd.

### VM-beheer met OpenTofu

Voor nieuw door deze engine beheerde VM’s ondersteunt **VM-beheer** plannen voor vCPU, RAM, schijfvergroting en aan/uit-status. Controleer het plan en bevestig toepassing binnen de geldigheidsduur van 15 minuten.

State en plannen worden per VM versleuteld opgeslagen. Alleen gegenereerde configuratie met vastgelegde provider wordt gebruikt; willekeurige HCL uit GitLab wordt niet uitgevoerd. Delete/replace, schijfverkleining en onverwachte resourcewijzigingen worden geweigerd. Ontbrekende state leidt tot stoppen, niet tot opnieuw aanmaken.

### VM verwijderen

Een Super user opent **Servers → VM-beheer → VM verwijderen** voor een VM die Olympra met OpenTofu heeft uitgerold. Schakel de VM eerst uit. Controleer de naam, node en het VMID en typ daarna het VMID ter bevestiging. Gekoppelde applicaties, Coolify-koppelingen, uitgevoerde maar onvoltooide stackverhuizingen en actieve taken blokkeren de actie. Ontkoppel een lege VM vóór het uitschakelen via **Stacks → Lege VM ontkoppelen van Coolify**, zodat Coolify ook de SSH-sleutel op de VM kan intrekken.

Open **Verwijdering afronden** nadat Proxmox de taak heeft verwerkt. Olympra controleert de Proxmox-taak en ruimt daarna de eigen Kuma-monitor en Zabbix-hostregistratie op. Die koppelingen moeten bereikbaar zijn en hun API-account moet de eigen registratie mogen verwijderen. Handmatig gekoppelde Kuma-monitors worden losgekoppeld. Olympra bewaart de audit- en VM-historie.

Oudere VM’s zonder vastgelegde OpenTofu-identiteit verwijder je in Proxmox. Open daarna **VM verwijderen of registratie opruimen** in Olympra en kies **Registratie opruimen** nadat je het VMID in Proxmox hebt gecontroleerd. Olympra vraagt ook Proxmox te bevestigen dat het VMID vrij is. Is een eerder verwijderverzoek mislukt of onbevestigd gebleven en wil je de VM behouden, controleer de toestand in Proxmox en gebruik **VM-beheer hervatten**.

CPU/RAM-wijzigingen kunnen een aparte stop/start vereisen. Een grotere virtuele schijf betekent niet dat de gastpartitie en het bestandssysteem al zijn vergroot. Pakketupdates horen bij Ansible.

## Ansible en standaardsoftware

### Bron en versiebeheer

**Instellingen → Ansible** kiest meegeleverde playbooks of een eigen GitLab-project met project-ID, ref en leestoken. De standaardpaden zijn:

| Actie | Playbook |
| --- | --- |
| Persoonlijke SSH en sudo | `managed-access.yml` |
| Standaardpakketten en Zabbix-agent | `managed-software.yml` |
| Pakketupdates | `update.yml` |

Elke nieuwe taak resolveert de ref naar een vaste commit. De worker leest het archief van die commit. Bij een onbereikbare of gewijzigde bron volgt geen stille fallback. Een push verandert de bron voor volgende taken; hij start niet vanzelf beheeracties op alle servers.

**Meegeleverde playbooks naar GitLab** publiceert na controle en bevestiging alleen ontbrekende bestanden in één create-only commit. Identieke bestanden worden overgeslagen; afwijkende bestaande bestanden blokkeren publicatie. Het tijdelijke schrijftoken wordt niet opgeslagen. De knop selecteert of draait de playbooks niet automatisch.

Technische bootstrap en Coolify-hostinrichting blijven beschermd meegeleverd. Geef alleen vertrouwde beheerders schrijfrechten op het playbookproject: playbooks zijn uitvoerbare programmatuur met de bevoegdheden van de runner en zijn doelaccounts.

### Contract voor eigen playbooks

- Gebruik `hosts: managed`; de hostalias is `olympra_target`.
- Olympra genereert de inventory en gebruikt `olympra-automation` met strikte SSH-hostkeycontrole.
- `olympra_users`: `{name, managedId, publicKeys, sudo}` voor de actuele toegang.
- `olympra_packages`: gekozen distributiepakketten.
- `olympra_zabbix`: `{enabled, server, activeServer, hostname, psk, pskIdentity}`.
- `olympra_reboot_allowed`: toestemming voor een reboot bij de updateactie.
- Gebruik desgewenst `set_stats` met `olympra_reboot_required` en bescherm secrettaken met `no_log: true`.

Eigen playbooks moeten zelf het toegangs-, software- en rebootcontract blijven uitvoeren. Olympra installeert geen willekeurige Galaxy-/pip-dependencies uit het project.

### Software en updates

Standaardpakketten worden centraal ingesteld en kunnen op de server worden toegepast. Pakketten uit een profiel verwijderen deïnstalleert eerder geïnstalleerde pakketten niet.

Updates gebruiken in het meegeleverde playbook `apt` safe upgrade. Dit is geen distributie-release-upgrade. Een reboot vraagt expliciete toestemming; services kunnen tijdens pakketupdates wel herstarten. Na een timeout kan een gastproces nog bezig zijn: controleer de VM voordat je opnieuw start.

SSH-policywijzigingen worden automatisch ingepland en periodiek gecontroleerd. Andere beheeracties worden niet onbeperkt automatisch herhaald. De status maakt onderscheid tussen gewenst, wachtend, toegepast en mislukt.

## Applicaties en stacks

### Deploymenthost koppelen

Een Super user opent op een succesvol uitgerolde Ansible-beheerde VM **Stacks & Coolify**, kiest **Test**, **Acceptatie** of **Productie** en bevestigt het koppelen. Meerdere hosts per omgeving zijn mogelijk.

Pas door die bevestiging wordt `olympra-coolify` ingericht met een eigen SSH-sleutel en volledige wachtwoordloze sudo. Dit technische account is nodig voor het VM-beheer door Coolify. Stackgebruikers krijgen die sleutel of hostrechten niet. De VM wordt pas Gereed nadat Coolify bereikbaarheid en bruikbaarheid heeft bevestigd.

Coolify gebruikt rootful Docker op de deploymenthost. De eerdere rootless deployomgeving blijft afzonderlijk bestaan. Bestaande applicaties uit die engine worden niet automatisch naar Coolify gemigreerd.

### Een stack aanmaken en deployen

Voor zelfbediening activeert een superuser op een gereedstaande deployment-VM onder **Stacks & Coolify** de optie waarmee gebruikers met VM-toegang eigen stacks mogen uitrollen. Wijs de VM toe aan de bedoelde gebruikers of groepen.

1. Open **Stacks → Nieuwe stack uit repository**. Kies de eigenaar en bron. Voor GitLab kan de eigenaar zijn gekoppelde account gebruiken. Bij een GitHub-URL vul je het token voor die repository in. Een fine-grained GitHub-token heeft **Contents: read** nodig om bronbestanden te lezen en **Administration: write** om de alleen-lezen deploysleutel te registreren. Beperk het token tot die repository. [GitHub-documentatie over deploysleutels](https://docs.github.com/en/rest/deploy-keys/deploy-keys#create-a-deploy-key)
2. Kies de branch en klik op **Bestanden zoeken**. Olympra stelt een geschikt gebruikelijk buildbestand voor. Je kunt ook een bestand uit de lijst kiezen of het pad invullen. Bij Compose toont de voorvertoning de gevonden services, profielen en eventuele validatiefouten.
3. Kies de deployment-VM, eventuele Compose-profielen en desgewenst een stack-URL. Na het aanmaken toont **Domeinroutering** welke hostpoort Traefik nodig heeft. Een superuser ziet ook de concrete IP-adressen voor de lokale firewallregel.
4. Controleer de voorvertoning, maak de stack aan en kies **Deployen**. Bekijk daarna de taakstatus en het deploymentlog. Voor een vastgelegd domein past Olympra de Traefik-route toe nadat Coolify de deployment heeft bevestigd.
5. Geef indien nodig gebruikers of groepen toegang via **Stackrechten instellen**. Beheerrechten op de stack geven toegang tot bediening en logs.

Standaardprofielen staan bij **Instellingen → Coolify en stackprofielen** en leggen project, ref, buildtype en pad vast. Toegang tot de gekozen repository blijft nodig.

Deployments bouwen de gecontroleerde repositorycommit. Een ingediende taak krijgt pas de status **Gereed** nadat Olympra het resultaat heeft bevestigd.

Na een geslaagde deployment toont de stack de Git-commit, de images uit de bronconfiguratie en de op de VM gemeten images met hun digest of lokale image-ID. De meting gebruikt de meegeleverde hosthelper. Werk die helper op bestaande deployment-VM’s bij om ook daar metingen te krijgen. Het stackoverzicht kan op image of digest zoeken.

Op de detailpagina van een actieve repositorystack toont **Repository-update** een melding als de GitHub- of GitLab-branch afwijkt van de bevestigde deployment. Olympra controleert bij het openen en zolang de pagina openstaat ongeveer elke minuut. Met **Update uitvoeren** plant de beheerder de getoonde commit in. Als de branch intussen is gewijzigd, vraagt Olympra opnieuw te controleren. Onder **Stacks → Stackupdates** kun je ook meerdere actieve stacks per omgeving vergelijken.

```mermaid
flowchart LR
    Repo["GitHub of GitLab"] --> Compare["Vergelijk branch met bevestigde commit"]
    Compare --> Notice["Meld beschikbare update"]
    Notice --> Approve["Beheerder kiest Update uitvoeren"]
    Approve --> Queue["Valideer en plan de gekozen commit"]
    Queue --> Deploy["Coolify bouwt en deployt"]
    Deploy --> Confirm["Olympra bevestigt commit en past Traefik-route toe"]
```

Elke stack krijgt een eigen netwerk en ondersteunde named volumes. De Compose-policy weigert privileged mode, hostmounts, Docker-sockets, eigen container-namen, externe netwerken/volumes en andere hostpoorten. Niet ieder willekeurig Compose-project wordt dus ondersteund.

Voor poortmapping in Compose:

```yaml
services:
  web:
    build: .
    ports:
      - "${OLYMPRA_PORT}:8080"
    volumes:
      - data:/data
volumes:
  data:
```

`OLYMPRA_PORT` wordt door Olympra geïnjecteerd en is niet vrij overschrijfbaar. Secrets worden versleuteld opgeslagen en niet als instellingenwaarden teruggetoond. Applicatie-/buildlogs kunnen informatie bevatten die de applicatie zelf afdrukt; behandel logtoegang als beheerbevoegdheid.

### Automatisch na een push

Voor oudere lokaal beheerde applicaties kan de GitLab-webhook een deployment starten. GitLab moet de HTTPS-hook op de hub kunnen bereiken en het certificaat vertrouwen. Voor GitLab op Coolify blijft handmatige bevestiging vereist.

### GitHub-pushes automatisch uitrollen

Open de GitHub-stack in Olympra en kies onder **Instellingen** voor **Automatisch deployen via GitHub** en **Webhook instellen**. Controleer de doelomgeving en de branch. Iedereen die naar die branch kan pushen, kan hiermee een deployment starten. Bescherm de productiebranch in GitHub.

Maak in GitHub onder **Settings > Webhooks** een actieve webhook met de getoonde HTTPS-URL, de eenmalig getoonde sleutel, `application/json`, SSL-verificatie en alleen push-events. Controleer de ping en daarna een push onder **Recent Deliveries**. Bij een nieuwe geldige push naar de ingestelde branch antwoordt Olympra met HTTP 202. Controleer de commit en de eindstatus ook in Olympra. De worker slaat achterhaalde commits over.

Bij **Webhook vernieuwen** vervalt de oude sleutel direct. Werk de bestaande webhook in GitHub bij. Schakel voor het stoppen eerst automatisch deployen uit in Olympra en verwijder daarna de webhook in GitHub.

Olympra controleert hooksecret, branch, commit en dubbele leveringen. De worker controleert bevoegdheden opnieuw en slaat achterhaalde automatische commits over. Native automatische Coolify-deployments en previews staan uit, zodat deze workflow via Olympra blijft lopen.

### Voorbeeldproject

In [`samples/gitlab-stack-demo`](samples/gitlab-stack-demo/) staan een Dockerfile, Compose-bestand en webapp met persistente bezoekteller. Plaats de bestanden in een eigen GitLab-project en kies Docker Compose met pad `/docker-compose.yml`.

Het voorbeeld helpt deployments en behoud van volumedata tijdens verhuizing te controleren. Het is geen productieapplicatie of beveiligingstest.

## Databasehost voor Test

Kies bij **Nieuwe VM → VM en omgeving** het profiel **Databasehost** en de omgeving **Test**. **Acceptatie** en **Productie** zijn ook beschikbaar als omgeving. De huidige databasezelfservice werkt met Test-hosts. Na de VM-bootstrap installeert Olympra PostgreSQL 19.0 en pgAdmin 4 9.19 met aparte persistente Docker-volumes. De uitrol gaat verder zodra beide gereedheidscontroles slagen. Gebruik een superuser met een werkende SSH-sleutel om de host te testen.

Bij nieuwe Test-databasehosts met een privé-IPv4-adres is pgAdmin rechtstreeks bereikbaar op `http://<vm-ip>:5050/`. Beperk toegang tot poort 5050 met de firewall of ACL van het testnetwerk. Bestaande Test-hosts kunnen dezelfde binding krijgen door het bijgewerkte script `portal/resources/provisioning/database-host.sh` op de VM als root uit te voeren met `test` en het primaire privé-IPv4-adres als argumenten. pgAdmin wordt daarbij kort herstart met behoud van het datavolume.

Voor een SSH-tunnel gebruik je als doel het adres waarop pgAdmin is gebonden. Het voorbeeld hieronder gebruikt loopback. Vervang op een Test-host met LAN-binding het tweede adres door het privé-IP van de VM.

```bash
ssh -N -L 127.0.0.1:5050:127.0.0.1:5050 beheerder@192.0.2.50
```

Open daarna `http://127.0.0.1:5050` en meld je aan als `db-admin@example.com`. Lees de afzonderlijk gegenereerde pgAdmin- en PostgreSQL-wachtwoorden als superuser op de VM:

```bash
sudo -Hu olympra-apps cat ~olympra-apps/.olympra/database-host/pgadmin-password
sudo -Hu olympra-apps cat ~olympra-apps/.olympra/database-host/postgres-password
```

Kies in pgAdmin **PostgreSQL · Test** en gebruik het PostgreSQL-wachtwoord om te verbinden. Draai bijvoorbeeld `SELECT version();`. PostgreSQL is beschikbaar binnen het Docker-netwerk van de VM.

### Branding op pgAdmin

Nieuwe databasehosts gebruiken de ingestelde HTTPS-URL van Olympra om de actuele branding op te halen bij het openen van het pgAdmin-inlogscherm. Het eigen pgAdmin-account blijft in gebruik. Activeer de koppeling op een bestaande Test-databasehost eenmalig met `php artisan olympra:pgadmin-branding <server-ID>` in de Olympra-appcontainer. De pgAdmin-container herstart kort en behoudt zijn datavolume.

### Inrichting van persoonlijke databasetoegang

1. Rol met 0.22.27 een **Databasehost · Test** uit en selecteer die als superuser onder **Instellingen → Databases**. Sla de host op en kies **Diensten op VM testen**. De test controleert PostgreSQL, pgAdmin en de volgorde van de PostgreSQL-toegangsregels. Voor een bestaande host waarvan het datavolume deze regels nog mist, is een afzonderlijke migratie nodig. Gebruik voor de eerste test een nieuwe VM.
2. Laat interne DNS naar Traefik wijzen en richt een interne HTTPS-router voor pgAdmin in. Laat de router via een afgeschermde verbinding uitkomen op `127.0.0.1:5050` op de database-VM. Een afzonderlijke SSH-tunnel tussen de proxy en de databasehost kan die verbinding leveren. Gebruik een interne entrypoint en een certificaat dat de browser vertrouwt. De installatiepagina schrijft de DNS- en Traefik-configuratie niet zelf.
3. Open pgAdmin vanaf LAN of VPN, bevestig het adres op de installatiepagina en sla op. Laat de HTTPS-URL leeg om voor een Test-host het privé-IP op poort 5050 te gebruiken. De verbinding via dat adres gebruikt HTTP.
4. Stel onder **Databasezelfservice** de standaardlimiet in. Alle actieve Olympra-gebruikers kunnen daarna onder **Mijn account → Mijn databases** hun eigen database maken. Olympra maakt bij de eerste aanvraag een persoonlijk pgAdmin-account aan.
5. Laat beide gebruikers een database maken. Voeg in pgAdmin een server toe met host `olympra-postgres`, poort `5432` en de toegewezen databasenaam als onderhoudsdatabase. Gebruik de persoonlijke PostgreSQL-inloggegevens uit DSEHub. Maak een tabel in `public` en controleer dat het aparte applicatieaccount gegevens kan lezen en wijzigen. Dat account heeft geen DDL-rechten. PostgreSQL blijft binnen het Docker-netwerk van de VM.
6. Test met beide logins dat een verbinding naar de database van de ander wordt geweigerd. Na een expliciete intrekking kan de gebruiker via zelfservice geen nieuwe databases meer aanvragen. Bij intrekking, deactivering of verwijdering blokkeert de hub de persoonlijke databasetoegang direct in het portaal. De geplande taak probeert de pgAdmin- en persoonlijke PostgreSQL-logins uit te schakelen en PostgreSQL-sessies te beëindigen totdat de databasehost reageert. Data en applicatielogins blijven behouden.

## Stackcatalogus en centrale database

- Stackcatalogus met Web, Laravel/MariaDB/Redis, Node.js/PostgreSQL/Redis en Python/PostgreSQL. Eigen applicatiecode blijft in jullie GitLab; Coolify is de deploymentmotor.
- Eindige RAM-, CPU- en PID-budgetten per stack, plus centraal ingestelde bovengrenzen. Compose-containers tellen samen; een Dockerfile-app krijgt de native Coolify/Docker-grenzen.
- Databasekeuze: geen database, een eigen databasecontainer zonder publieke databasepoort, of automatisch een database en account op een centraal beheerde koppeling.
- Centrale databasekoppeling achter Super-user-instellingen, verbindingstest met verplichte TLS-certificaatcontrole en expliciete activering. Stackgebruikers krijgen het centrale beheeraccount niet.

### Catalogus gebruiken

1. Koppel een beheerde VM bewust aan Coolify en koppel het GitLab-account van de stackeigenaar.
2. Ga naar **Stacks → Nieuwe stack**, geef een eigen naam en kies host, eigenaar en GitLab-project.
3. Kies een catalogusprofiel, databasekeuze en totaalbudget. Standaard: 1536 MiB RAM, 2 CPU en 384 processen; binnen het centrale maximum.
4. Download het Compose-sjabloon en commit het als `docker-compose.yml` naast een eigen **HTTP-Dockerfile in de repository-root**. JSON-syntax in dit bestand is geldige YAML. De Dockerfile moet de applicatie op de gekozen containerpoort aanbieden; applicatiemigraties, appkeys, workers en eigen dependencies horen bij jullie code.
5. Maak de stack aan en deploy. Olympra leest exact de vastgelegde GitLab-commit, controleert het sjabloon en de som van alle containergrenzen en geeft alleen runtime-secrets door. De gereserveerde poort en resource-interpolatie zijn niet-geheime platformvariabelen en mogen ook tijdens buildconfiguratie beschikbaar zijn.

Een catalogussjabloon bevat uitsluitend verwijzingen zoals `${DB_PASSWORD}`, nooit wachtwoorden. Database- en Redis-wachtwoorden worden per stack willekeurig gegenereerd en versleuteld opgeslagen. MariaDB krijgt een afzonderlijk rootwachtwoord. De applicatie gebruikt de interne host `database`; Redis gebruikt `redis`. PostgreSQL in de eigen stack wordt met het initiële instance-account gestart; de centrale PostgreSQL-variant gebruikt een rol zonder clusterbeheerrechten. Redeployment en verhuizen behouden credentials. Automatische wachtwoordrotatie is niet opgenomen, omdat een nieuw wachtwoord bij een bestaande databasevolume de bestaande accountconfiguratie niet verandert.

Een eigen Compose-configuratie moet per service positieve `mem_limit` (m of g), gelijke `memswap_limit`, `cpus` en `pids_limit` bevatten. De som moet binnen het stackbudget vallen. Catalogussjablonen gebruiken hiervoor `${OLYMPRA_APP_MEMORY_MIB}` enzovoort. De eigen database krijgt 512 MiB / 0,5 CPU / 128 PID, Redis 128 MiB / 0,25 CPU / 64 PID; de applicatie krijgt het resterende budget. Het budget moet daarvoor groot genoeg zijn. Bestaande stacks zonder budget blijven bruikbaar; stel een budget in en deploy opnieuw om ze onder dit beleid te brengen. Budgetten beperken runtimecontainers, geen builds, totaal aantal stacks of schijfruimte. Een nieuwe deployment past wijzigingen toe; de interface claimt geen Docker-inspect-verificatie.

### Centrale database instellen

Onder **Instellingen → Coolify → Centrale databasekoppeling** configureert een Super user één MySQL/MariaDB- of PostgreSQL-server. Deze server wordt niet op de hub geïnstalleerd; het is een bestaande centrale databaseservice.

1. Zorg dat netwerk en firewall alleen de benodigde hub-/deploymenthosts toelaten. Gebruik een passende, vertrouwde server-CA. Voeg een eigen publieke CA vóór de imagebuild toe aan `portal/certificates`; private keys horen daar niet. Applicatie-images moeten dezelfde CA vertrouwen. PostgreSQL moet `hostssl`/passende toegangsregels gebruiken; configureer geen plaintext fallback.
2. Maak op de centrale server een afzonderlijk provisioningaccount. MySQL/MariaDB vereist database- en accountaanmaak plus het verlenen van rechten op de nieuwe databases; PostgreSQL vereist `CREATEDB` en `CREATEROLE` en voldoende rechten om de nieuwe rol als database-eigenaar te gebruiken. Bepaal de precieze grants volgens jullie serverversie; dit zijn krachtige beheerrechten, uitsluitend voor de hub. TLS en een geslaagde SELECT-test bewijzen niet dat deze aanmaakrechten aanwezig zijn.
3. Sla host, poort, engine, beheeraccount en wachtwoord **uitgeschakeld** op. Voor PostgreSQL geef je ook de bestaande beheerdatabase op, bijvoorbeeld `postgres`.
4. Test de opgeslagen TLS-verbinding en activeer daarna de koppeling. Bij gewijzigde gegevens moet opnieuw worden getest. De test maakt geen database of account aan.
5. Kies bij een passende catalogusstack **Account op centrale database**. Bij de eerste gecontroleerde deployment worden een unieke database en account aangemaakt. MySQL geeft uitsluitend rechten op die database en vereist SSL voor het account; PostgreSQL maakt een eigen databaserol zonder superuser/CREATEDB/CREATEROLE/replicatierechten. Bestaande algemene PostgreSQL-PUBLIC-grants op andere databases blijven een verantwoordelijkheid van de databasebeheerder.

De applicatie ontvangt `DB_*`, `DATABASE_URL`, TLS-modus en CA-pad, nooit het provisioningaccount. Jullie applicatie moet die variabelen ondersteunen en TLS met certificaatcontrole daadwerkelijk gebruiken; Olympra kan willekeurige applicatiecode niet aanpassen. PostgreSQL krijgt ook `PGSSLMODE`/`PGSSLROOTCERT`; Laravel/MySQL krijgt `MYSQL_ATTR_SSL_CA`.

Bij een onzekere of gedeeltelijke aanmaak blokkeert Olympra automatische herhaling. Reeds aangemaakte databases/accounts worden niet verwijderd. Laat de databasebeheerder dat onderzoeken; een herstel-/adoptieknop is nog niet opgenomen. Een bestaande klaarstaande centrale database blijft bij herdeployment en stackverhuizing dezelfde; externe databasegegevens worden niet als volume verhuisd. Uitschakelen van de koppeling blokkeert nieuwe aanmaak, geen bestaande applicatieverbindingen. Het verwijderen van een gebruiker of stack ruimt geen centrale databases automatisch op.

### Namen, rechten en domeinen

Bij **Nieuwe VM** kun je een weergavenaam invullen, bijvoorbeeld `CEM - Test Omgeving`. Die naam verschijnt in het portaal en bij **Notities** in Proxmox. Het formulier stelt `cem-test-omgeving` voor als hostnaam en naam in de Proxmox-boom. Je kunt die suggestie vóór uitrol aanpassen. Test, acceptatie en productie zijn labels voor deploymenthosts. Meerdere hosts per label zijn mogelijk.

VM-toewijzingen en stacktoewijzingen zijn afzonderlijk. Een gebruiker kan alleen stack A op een gedeelde VM beheren zonder daarmee VM-, SSH-, sudo- of stack-B-rechten te krijgen. De eigenaar en Super users behouden beheer. Het hoogste persoonlijke of groepsrecht geldt. De worker controleert de rechten opnieuw voordat Coolify de opdracht krijgt. Geef SSH en sudo alleen aan vertrouwde hostbeheerders. Containers delen een kernel. Gebruik aparte VM’s voor een harde vertrouwensgrens.

#### Toegang via Mijn stacks

Super users wijzen via **Stackrechten instellen** per gebruiker of groep Bekijken of Beheren toe. Bekijken geeft toegang tot het overzicht en de status. Controleer bij intrekken van rechten ook de groepen. Zonder eigendom of toewijzing blijft een stack voor gewone gebruikers verborgen.

Met Beheren zijn ook deze functies beschikbaar op geschikte containers.

- **Logs** haalt de laatste 100 regels per service op via Coolify.
- **Terminal** opent de beheer-CLI. Gebruik `services`, `logs <service>` of `shell <service>`. De containershell draait als UID en GID 65534. Sluit af met `exit`. De sessie stopt na vijf minuten zonder invoer of na maximaal vijftien minuten.
- **Code** toont de gedeployde code met Monaco in alleen-lezenmodus. Het geopende bestand wordt elke vijftien seconden opnieuw opgehaald. Alleen ondersteunde tekstbestanden tot 256 KiB in de applicatiemap zijn beschikbaar. Een gebouwde image kan alleen gecompileerde code bevatten.

De shell en codeviewer weigeren onder meer geprivilegieerde containers en bind mounts. De codeviewer sluit ook volumes en symbolische links uit. Geef Beheren alleen aan vertrouwde gebruikers. Bestanden, logs en omgevingsvariabelen kunnen geheimen bevatten en de shell kan netwerkdiensten binnen bereik van de container gebruiken.

Bouw de meegeleverde browserbundels vanuit de hoofdmap met `npm --prefix portal/resources/js ci`, gevolgd door `npm --prefix portal/resources/js run build:terminal` en `npm --prefix portal/resources/js run build:code`. De API-limiet van 120 verzoeken per gebruiker per minuut gebruikt de lokale bestandscache van de webapp. Deze configuratie gaat uit van één webinstantie.

Vanaf 0.22.0 beheert Olympra domeinen via jullie afzonderlijke centrale Traefik/cloudflared-VM. De native Coolify-proxy op deployment-VM’s blijft uit. Zie [Domeinroutering voor stacks](#domeinroutering-voor-stacks) voor interne en externe beschikbaarheid.

## Domeinroutering voor stacks

```mermaid
flowchart LR
    Browser["Bezoeker via HTTPS"] --> Cloudflare["Cloudflare Tunnel"]
    Cloudflare --> Traefik["Traefik kiest de hostnaam"]
    Traefik --> Backend["Stackpoort op Test of Productie"]
    Coolify["Coolify meldt bevestigde deployment"] --> Olympra
    Olympra -->|"Beperkte SSH-helper"| Traefik
```

Voor een stack uit **Docker-image** of **Compose** rolt een superuser de applicatie uit met één HTTP-hostpoort tussen 20000 en 40000, bijvoorbeeld `20080:80`. Open de stack, leg onder **Domeinroutering** het domein vast en kies **Route toepassen** zodra de stack draait. De Traefik-VM moet de gekozen hostpoort kunnen bereiken.

**Instellingen → Domeinroutering** koppelt jullie bestaande aparte Docker-VM met Traefik en cloudflared. Olympra blijft op de hub draaien. Per stack kies je **Alleen intern** (standaard) of **Extern via Cloudflare**, met een eigen domein binnen de ingestelde namespace. Een geslaagde Coolify-deployment laat de scheduler de route schrijven. Een gecontroleerde stackverhuizing wijzigt het doeladres vóór afronding; herstel zet de route terug naar de bron.

Olympra beheert zijn eigen routebestanden. Het bestaande Docker Compose-project en de Traefik-ingangen blijven in beheer van jullie infrastructuur.

### Eenmalig de Traefik-VM koppelen

1. Registreer de bestaande Traefik-VM in Olympra via **Virtuele machines** en koppel de deployment-VM's aan Coolify. De Traefik-VM gebruikt OpenSSH op poort 22, Python 3, systemd en een actieve QEMU Guest Agent. Het Proxmox-token heeft leesrechten op de VM en toegang tot Guest Agent-bestandslezing en commando-uitvoering nodig.
2. Open **Instellingen → Domeinroutering → Traefik via Proxmox koppelen**. Selecteer de VM, vul het LAN-bronadres van de Olympra-hub en de domeinbasis in en kies de Traefik-poort die cloudflared bereikt. Olympra zoekt het entrypoint op poort 80 of 8088 in de draaiende Compose-service `traefik`. Een bestaande bewaakte map kan als bindmount onder `/opt`, `/srv` of `/etc/traefik` worden hergebruikt.
   Heeft Traefik nog geen file provider en gebruikt de container commandoregelopties? Vink **Bewaakte map aanmaken** aan. Olympra valideert de Compose-configuratie, maakt de map en een Compose-override aan en herstart alleen Traefik. Bij een mislukte start probeert Olympra de oorspronkelijke service terug te zetten. Bestaande afwijkende file providers blijven in beheer van de beheerder. Bij toekomstige Compose-opdrachten met expliciete `-f`-opties moet de in de wizard getoonde override als laatste bestand mee.
3. Kies **Installeren en testen**. Olympra leest de publieke SSH-hostsleutel via Proxmox, installeert de routehelper en test de beperkte SSH-koppeling. Herhaal deze stap voor dezelfde koppeling als er nieuwe Coolify-servers bij komen.
4. Verifieer in hetzelfde scherm een bestaande Cloudflare-hostnaam of richt een wildcard in via de aparte ingang op poort 8088. Schakel daarna domeinroutering in en wijs de koppeling toe aan de gewenste omgevingen. Op een automatisch gekoppelde edge trekt **Alleen intern** de publieke route in. Een aparte interne Traefik-ingang kun je met de handmatige methode hieronder inrichten.

#### Handmatige koppeling met aparte interne ingang

1. Upgrade de hub vanuit het nieuwe pakket met `sudo bash ./install.sh --upgrade`. De installer bouwt de applicatie en voert de meegeleverde databasemigraties uit. Maak vooraf een volledige snapshot/back-up.
2. Maak onder **Instellingen → Domeinroutering** een aparte routingsleutel aan. De private sleutel blijft in de bestaande beschermde hubopslag; alleen de publieke sleutel wordt getoond.
3. Kies een **vrije domeinbasis** die uitsluitend door Olympra wordt gebruikt, bijvoorbeeld `apps.example.nl`. Bestaande losse tunneldomeinen daaronder worden niet overgenomen. Gebruik geen reeds gebruikte bedrijfsnamespace zonder afzonderlijk migratieplan.
4. Kopieer uit het uitgepakte pakket `ops/install-routing-edge.sh` en `ops/traefik-routing.py` naar dezelfde map op de Traefik-VM. Voer daar uit, met jullie eigen adressen, namespace en publieke sleutel:

```bash
sudo env OLYMPRA_HUB_IP=192.168.40.202 \
  BASE_DOMAIN=apps.example.nl \
  ALLOWED_BACKENDS=192.168.40.0/24 \
  bash ./install-routing-edge.sh 'ssh-ed25519 PUBLIEKE_ROUTINGSLEUTEL olympra-routing'
```

De hulp maakt het technische account `olympra-routing`, een forced SSH-command en `/srv/olympra-routing/{dynamic,state}`. Geen sudo-, shell-, forwarding- of Dockerrechten via deze sleutel. Het account mag uitsluitend gevalideerde Olympra-routebestanden schrijven voor het gekozen domein en de toegestane VM-netwerken. De SSH-sleutel wordt bovendien tot het opgegeven bronadres beperkt. Geef bij NAT het bronadres op zoals de Traefik-VM dat ziet. Python 3 en OpenSSH-server moeten op de edge-VM aanwezig zijn.

5. Voeg aan jullie bestaande Traefik-container deze **extra** opties toe. Behoud de bestaande opties en volumes:

```yaml
# Voeg toe aan de bestaande Traefik-service, niet als vervanging van het project.
command:
  # ... bestaande opties behouden ...
  - --entrypoints.olympra.address=:8088
  - --entrypoints.olympra-internal.address=:8089
  - --providers.file.directory=/etc/traefik/olympra
  - --providers.file.watch=true
volumes:
  # ... bestaande volumes behouden ...
  - /srv/olympra-routing/dynamic:/etc/traefik/olympra:ro
ports:
  # Alleen het echte private LAN-adres van jullie Traefik-VM gebruiken.
  - "192.168.40.10:8089:8089"
```

Traefik heeft één file-provider-directory. Bestaat die al, behoud die instelling en mount de Olympra-directory daarin als afzonderlijke subdirectory; gebruik geen tweede `providers.file.directory`-optie. Mount de directory, niet losse bestanden, zodat atomaire vervanging zichtbaar blijft. Hermaak alleen de bestaande Traefik-service met jullie eigen Compose-project. Traefik en cloudflared moeten een gedeeld Docker-netwerk hebben. **Publiceer 8088 niet als hostpoort**: cloudflared bereikt die via bijvoorbeeld `http://traefik:8088` op het Docker-netwerk. Publiceer 8089 uitsluitend op het private LAN-adres en laat geen WAN/NAT-portforward naar deze ingang toe. Gebruik voor de nieuwe interne entrypoints geen algemene redirect naar HTTPS. Configureer waar nodig `forwardedHeaders.trustedIPs` op de externe entrypoint uitsluitend voor het cloudflared-containeradres of het afgeschermde connectornetwerk, en stel de publieke URL en vertrouwde proxies in jullie applicatie in. Zo blijven HTTPS-links en callbacks correct zonder forwarded headers van willekeurige clients te vertrouwen.

6. Vul in Olympra in: SSH-adres/poort van de Traefik-VM, domeinbasis, externe entrypoint `olympra`, interne entrypoint `olympra-internal`, interne webpoort `8089` en protocol `http`. Neem de publieke hostkey vanuit een vertrouwde console over via `cat /etc/ssh/ssh_host_ed25519_key.pub`; gebruik alleen het sleuteltype en de base64-sleutel, zonder commentaar. Sla eerst uitgeschakeld op en test de beperkte SSH-helper. De test bevestigt niet of Traefik de directory daadwerkelijk leest.
7. Voor uitsluitend intern gebruik kun je nu routering inschakelen met **Externe publicatie toestaan uit**. Interne DNS moet het domein naar het LAN-adres van Traefik laten wijzen. Zonder interne DNS kun je voor een test een hosts-vermelding gebruiken, bijvoorbeeld `192.168.40.10 portaal.apps.example.nl`; gebruik dan `http://portaal.apps.example.nl:8089`. HTTPS intern kan via een zelf ingerichte TLS-entrypoint/certificaat in jullie Traefik; de hub vraagt daarbij geen certificaat aan.

### Eenmalig Cloudflare voor externe stacks voorbereiden

De bestaande losse tunneldomeinen worden via het Cloudflare-dashboard beheerd. De wizard voegt één wildcard voor de vrije Olympra-namespace toe aan die **remotely managed tunnel**; daarna zijn geen Cloudflare-writes per stack of verhuizing nodig.

Voor één bestaande tunnelhostnaam kan een Olympra-beheerder **Bestaande hostnaam gebruiken zonder Cloudflare-token** kiezen. De beheerder bevestigt zelf de tunnelbestemming en Olympra beperkt externe stackroutes op deze koppeling tot die hostnaam. Controleer de openbare HTTPS-URL na de deployment.

1. Geef in de wizard account-ID, zone-ID, tunnel-ID en de Docker-service-URL `http://traefik:8088` op; pas de servicenaam aan jullie project aan. Poort 8089 is hier bewust niet toegestaan: dat is de interne ingang.
2. Gebruik een tijdelijk API-token beperkt tot het betreffende account en de betreffende DNS-zone, met tunnelconfiguratie-lees/schrijfrechten, DNS-lees/schrijfrechten en Zone Read. Zie de officiële [Tunnel configuration API](https://developers.cloudflare.com/api/resources/zero_trust/subresources/tunnels/subresources/cloudflared/subresources/configurations/methods/update/) en [DNS Record API](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/create/). De wizard slaat het token niet op en wist de invoer na de poging. Het tunnelconnector-token uit jullie Docker-command is iets anders en wordt niet gevraagd.
3. Bevestig publicatie van de namespace. Olympra controleert account/zone en de bestaande configuratie, weigert conflicten, plaatst `*.apps.example.nl` vóór de bestaande tunnelregels en maakt een proxied wildcard-CNAME naar `<tunnel-id>.cfargotunnel.com`. Andere bestaande regels en globale opties worden behouden. Een afwijkende bestaande wildcard of een expliciet tunneldomein onder de namespace wordt niet overschreven. Host-headeroverschrijving en uitgeschakelde TLS-controle worden geweigerd.
4. Wijzig de tunnel tijdens deze eenmalige voorbereiding niet tegelijk in het Cloudflare-dashboard. De API vervangt het configuratiedocument; Olympra herleest de versie vóór schrijven en controleert het resultaat, maar de API biedt hier geen door Olympra gebruikte atomaire compare-and-swap. Dit is geen transactie over DNS en tunnelconfiguratie. Bij een onzekere of gedeeltelijke write blijven wijzigingen behouden: controleer eerst het dashboard. Opnieuw uitvoeren herkent een volledig passende bestaande wildcard zonder opnieuw te schrijven.
5. Controleer vooraf dat het Cloudflare-edgecertificaat de nieuwe hostnamen dekt. Bij een gewone full-setupzone dekt Universal SSL doorgaans alleen het hoofddomein en één subdomeinniveau; `portaal.apps.example.nl` vraagt passende aanvullende certificaatdekking. Zie [Cloudflare hostname coverage](https://developers.cloudflare.com/ssl/edge-certificates/universal-ssl/limitations/). Olympra koopt of bestelt geen certificaatproduct.
6. Schakel daarna in de centrale instellingen **Externe publicatie van stacks toestaan** in. Er wordt geen Cloudflare Access-policy aangemaakt: gebruik applicatie-authenticatie of richt Access apart in vóór publicatie.

### Per stack intern of extern kiezen

- **Alleen intern is standaard.** Met een domein krijgt de stack alleen de interne Traefik-entrypoint. Cloudflared bereikt uitsluitend de andere entrypoint, zodat de interne stack niet via deze tunnelroute wordt gepubliceerd. Een wildcard kan de naam publiek laten resolven, maar die externe ingang heeft geen route naar deze interne stack. Voor interne naamresolutie is split DNS of een hosts-vermelding nodig. Zonder domein blijft een stack via zijn bestaande private VM-/applicatiepoort benaderbaar.
- **Extern via Cloudflare** vereist een domein, centraal toegestane externe publicatie, een bevestigde wildcard en een expliciete publicatiebevestiging. Het domein is één subdomein onder de ingestelde basis. Hubrollen beschermen beheeracties; zij zijn geen bezoekerslogin voor de website.
- De firewall en netwerkinrichting blijven bepalend voor directe toegang tot de VM-poorten. Houd deployment-VM’s privé, laat geen WAN/NAT-portforwards naar applicatiepoorten toe en beperk waar nodig toegang tot LAN/VPN en de Traefik-VM. Olympra wijzigt deze firewallregels in deze release niet. Interne modus is geen algemene netwerkisolatie, VPN of bescherming tegen andere vertrouwde hostbeheerders.
- Bij een bestaande toegepaste route gaat wijzigen van extern naar intern direct via de helper, zonder app-herdeployment. Bij een fout toont Olympra de gewenste keuze én dat de laatst bevestigde route nog extern kan zijn. Pas na bevestiging mag je aannemen dat deze routewijziging is geschreven; controleer daarna de werkelijke netwerktoegang.
- Domeinen zijn uniek en blijven gereserveerd. De naam wijzigen/verwijderen en de centrale edge-VM verplaatsen vragen een afzonderlijke migratie; een gewone stackverhuizing behoudt domein en beschikbaarheidskeuze.
- Een geslaagde Coolify-deployment schrijft via de bestaande minuut-scheduler de route. De status **Routebestand bevestigd** is geen controle van Docker-mount, Traefik-reload, TLS, DNS of daadwerkelijke beschikbaarheid. Bij een fout blijft de deployment zelf geslaagd en wordt de routingfout apart vastgelegd; de stackpagina biedt opnieuw toepassen.
- Bij verhuizen wordt na de gezonde doeldeployment en jouw applicatiecontrole eerst de route naar de doel-VM bevestigd en daarna de hubkoppeling omgezet. Falen blokkeert afronding; herstel zet het doel weer naar de oorspronkelijke bron. Brondata blijven behouden volgens de bestaande cold-moveprocedure.
- Het uitschakelen van automatisering of het verbieden van nieuwe externe publicaties verwijdert bestaande routes niet. Zet een bestaande stack expliciet op intern om zijn publicatie te stoppen.
- Neem ook de edge-bestanden op in back-ups: `/etc/olympra-routing.json`, de beperkte authorized key, jullie bestaande Docker Compose-configuratie en `/srv/olympra-routing/{dynamic,state}`. De hubback-up bevat de domeinregistraties, tellers en private routingsleutel. Herstel coherent: de helper weigert oudere of afwijkende opdrachten en overschrijft geen buiten Olympra aangepaste routebestanden. Alleen de hub terugzetten verwijdert geen reeds gepubliceerde routes op de edge-VM; trek publicaties vóór een rollback gecontroleerd in of herstel de passende edge-configuratie mee.

## Stacks verhuizen

```mermaid
sequenceDiagram
    actor Beheerder
    participant Olympra
    participant Test
    participant Productie
    participant Traefik
    Beheerder->>Olympra: Maak verhuisplan en bevestig downtime
    Olympra->>Test: Stop bronstack en archiveer volumes
    Olympra->>Productie: Kopieer volumes en deploy dezelfde commit
    Beheerder->>Productie: Controleer applicatie en data
    Beheerder->>Olympra: Rond verhuizing af
    Olympra->>Traefik: Zet bestaande hostnaam om naar Productie
    Traefik-->>Olympra: Bevestig routewijziging
    Olympra->>Olympra: Koppel stack aan Productie
```

Voor behoud van dezelfde hostnaam gebruiken Test en Productie dezelfde Traefik-koppeling. Traefik moet de toegewezen TCP-poort op beide VM's kunnen bereiken. Controleer bij applicaties die een vaste hostnaam afdwingen het doel met die hostnaam. De Cloudflare-tunnel blijft naar Traefik wijzen.

De stackpagina en het verhuisplan tonen de firewallregel met Traefik als bron en de hostpoort van de gekozen VM als TCP-bestemming. Superusers zien de concrete IP-adressen uit de Traefik-koppeling en de VM-inventaris. Configureer de doelregel in je eigen firewall **vóór je de verhuizing start**. Sta retourverkeer toe en laat de bronpoort vrij. Test de verbinding apart nadat de doelstack draait.

Alleen een Super user kan een stack naar een andere gekoppelde host verhuizen. Het is een **cold move met onderbreking**:

1. Het plan controleert bron, doel, bevestigde commit, configuratie, volumes en ruimte.
2. De beheerder bevestigt downtime en uitvoering.
3. Olympra bereidt een aparte doelstack voor met dezelfde commit en beschikbare configuratie/secrets.
4. De bron wordt gestopt; ondersteunde volumes worden via gecontroleerde SSH en een checksumarchief overgedragen.
5. De doelstack wordt gedeployd. De hubkoppeling wijst nog naar de bron.
6. Na controle van de applicatie bevestigt de beheerder afronden. Alleen bij bevestigde succesvolle deployment en passende doelidentiteit schakelt de koppeling om.

De stabiele applicatie-identiteit en stack-ACL blijven behouden. Bronstack, bronvolumes en archieven worden niet automatisch verwijderd.

Blijft de verhuizing staan op **Routewissel wacht op afronding**, kies dan **Routewissel hervatten**. Olympra controleert de doelstack opnieuw en bevestigt dezelfde Traefik-opdracht voordat het de stackkoppeling omzet.

| Onderdeel | Huidige grens |
| --- | --- |
| Data | Lokale benoemde Docker-volumes, samen maximaal **2 GiB** |
| Archief | Maximaal **4 GiB** |
| Hosts | Python **3.12+**, gecontroleerde SSH-hostkeys en geschikte beheerverbinding |
| Ruimte | Bron meer dan 5 GiB vrij; aanvullende ruimte op hub/doel voor archief, volumes en reserve |
| Niet meegenomen | Bindmounts, anonieme volumes, writable containerlaag, externe databases en DNS |
| Images | Dezelfde repositorycommit wordt opnieuw gebouwd. Externe image-tags kunnen intussen gewijzigd zijn. |

Pin images/dependencies voor reproduceerbaarheid en verplaats externe data via een passende procedure. Een onbekend resultaat wordt niet automatisch opnieuw uitgevoerd.

Herstel controleert op de doelhost of de doelstack gestopt is en vraagt zo nodig een herstart van de bron aan. Kies **Bronstatus opnieuw controleren** om het herstel af te ronden zodra Coolify de bron als gezond meldt. Gewijzigde doeldata worden niet teruggekopieerd. Archieven zijn met bestandsrechten beschermd, maar niet afzonderlijk versleuteld. Beoordeel data en retentie voordat je handmatig opruimt.

## Stack verwijderen

Een superuser kiest op de stackpagina **Stack verwijderen**. Olympra trekt eerst de beheerde Traefik-route in en laat Coolify de applicatie verwijderen. Zodra Coolify bevestigt dat de applicatie weg is, geeft Olympra de naam, hostpoort en domeinreservering vrij. Zolang Coolify bezig is, blijft **Verwijdering afronden** beschikbaar. Het lokale Coolify-token moet verwijderrechten hebben. Werk de beperkte routehelper op bestaande Traefik-VM's bij voordat je een gepubliceerde stack verwijdert.

Docker-volumes, back-ups, externe databasegegevens en bestaande Cloudflare-regels blijven beschikbaar. Bewaarde volumes worden bij een nieuwe stack niet automatisch aangekoppeld. De taakgeschiedenis blijft bewaard.

```mermaid
flowchart LR
    Confirm["Superuser bevestigt verwijdering"] --> Withdraw["Olympra trekt Traefik-route in"]
    Withdraw --> Delete["Coolify verwijdert de stack"]
    Delete --> Verify["Olympra bevestigt verwijdering"]
    Verify --> Release["Naam, poort en domein komen vrij"]
    Delete -. "behoudt" .-> Data["Volumes en back-ups"]
```

## Monitoring en inventarisatie

### Achtergrondinventarisatie

De scheduler verzamelt inventaris ook zonder geopende serverpagina. Het interval is centraal instelbaar: standaard vijf minuten, bereik 1–1440 minuten. De serverpagina ververst de weergave en toont het tijdstip van de laatste waarneming.

Inventaris bevat pakketten, services en containers binnen de ondersteunde deployomgeving. Een rootless Docker-account ziet niet automatisch containers van andere accounts of een andere daemon. Een ontbrekende container betekent niet dat op de hele host niets draait.

Dit is een momentopname, geen volledige activiteitenaudit, sessieopname of continue registratie van handmatige configuratiewijzigingen.

### Uptime Kuma

Kuma draait centraal op de hub. Maak via de beheertunnel een eigen beheeraccount en koppel het via de Olympra-instellingen. Olympra bewaart het verkregen beheer-token versleuteld, niet het ingevulde wachtwoord of de eenmalige 2FA-code.

De werkruimte toont een beschikbaarheidslijst; via een monitor open je de grafiek. Koppelstatus en actuele bereikbaarheid zijn verschillende signalen. Als automatische registratie is ingeschakeld, kan een geslaagde VM-uitrol een monitor krijgen. Controleer het registratieresultaat: de koppeling alleen garandeert geen monitor voor iedere VM.

### Zabbix

**Instellingen → Zabbix** bevat centrale agentdefaults: inschakelen, passieve/actieve server of proxy, hostnamebeleid en optionele TLS-PSK. Nieuwe VM-aanvragen nemen deze over als het standaardsoftwareprofiel wordt toegepast. Het pakket installeert de distributieversie van `zabbix-agent`, niet automatisch Agent 2 of de nieuwste upstreamversie.

API-hostregistratie heeft een aparte **aan/uit-schakelaar**. Stel eerst HTTPS-API, token, hostgroepen en templates in en test de leesverbinding. Schakel registratie bewust in; een leestest bewijst geen aanmaakrechten.

Registratie volgt na geslaagde uitrol en agentconfiguratie. Een fout maakt de geslaagde VM-uitrol niet ongedaan. Naamconflicten worden niet stilzwijgend overgenomen en bestaande externe hosts niet verwijderd. Uitschakelen blokkeert volgende registraties, maar draait een al verstuurd verzoek niet terug.

## Branding

Via de instellingen kun je naam, slogan, bedrijfskleuren, logo en achtergrond instellen. De werkruimte gebruikt de achtergrond; het tabblad heeft een eigen titel en favicon.

Gebruik beeldmateriaal met passende gebruiksrechten. Organisatiespecifieke uploads horen bij runtimegegevens, niet automatisch bij de publieke bronrepository.

## Mappen en persistente gegevens

Voor nieuwe installaties is `/srv/olympra` de standaardbasis. De installer gebruikt beheerde verwijzingen voor compatibele systeemlocaties. **Bestaande echte directories blijven behouden.** De werkelijke paden staan in `/etc/olympra/paths.json` en readonly bij **Instellingen → Systeem en paden**.

| Locatie | Inhoud |
| --- | --- |
| `/srv/olympra` | Standaard nieuwe installatiebasis |
| `/opt/olympra` | Applicatie en Compose; nieuw een verwijzing naar de gekozen basis |
| `/var/lib/olympra` | Hubdata; nieuw onder de gekozen `storage/olympra` |
| `/var/lib/olympra/.ssh` | Technische sleutels en vertrouwde hostkeys |
| `/var/lib/olympra/opentofu` | Versleutelde state en plannen per VM |
| `/var/lib/olympra/stack-moves` | Beschermde migratiearchieven op de hub |
| `/var/lib/olympra-coolify` | Coolify-data; nieuw onder de gekozen `storage/coolify` |
| `/var/lib/olympra-kuma` | Persistente Kuma-data |
| `/var/lib/olympra-installer` | Installatiestatus |
| `/root/olympra-secrets` | Noodcredentials en afgeschermde installeruitvoer |
| `/run/olympra-keys` | Tijdelijke private-keydownloads in app-tmpfs |
| `/run/olympra-ansible` | Tijdelijke Ansible-bestanden in provisioner-tmpfs |
| `/data/coolify` op deployment-VM’s | Native Coolify-hoststructuur |

### Applicatiebasis op doel-VM’s

De instelling **Mappen op nieuwe doel-VM’s** accepteert één map direct onder `/srv`, bijvoorbeeld `/srv/dse` (kleine letters, cijfers, `_` en `-`). De standaard is `/srv/olympra`, onafhankelijk van een eventueel andere installatiebasis van de hub. Nieuwe aanvragen leggen deze keuze vast: later wijzigen verplaatst geen bestaande of al ingeplande VM’s.

```text
/srv/dse/
├── apps/     # Rootless applicatiereleases; alleen de deployuser
├── stacks/   # Afgeschermde reservemap; root
└── storage/  # Afgeschermde reservemap; root
```

Dit verplaatst niet de Docker-daemondata of named volumes, Coolify’s native `/data/coolify`, account-homemappen of SSH-keys. `apps` wordt daadwerkelijk door de rootless deployhelper gebruikt; de andere twee mappen reserveren structuur voor later gebruik. Ansible krijgt `olympra_paths` met de vastgelegde paden. Onbekende bestaande inhoud of symlinks wordt niet overgenomen. Oude aanvragen zonder deze instelling behouden het eerdere rootless homepad; de hub migreert die niet automatisch.

De basis op de hub bevat ook gereserveerde SSH-/stackmappen en omgevingen; niet alle native data worden daarheen verplaatst. De instellingen tonen de feitelijke locaties. Het basispad wijzigen vereist een gecontroleerde migratie; het is geen live verplaatsknop.

## Beveiliging

Belangrijke grenzen in het huidige ontwerp:

- Lokale noodtoegang blijft beschikbaar naast optioneel Authentik.
- E-mailovereenkomst koppelt accounts pas na lokale wachtwoordbevestiging.
- API’s en achtergrondtaken controleren actuele identiteit en scope.
- Persoonlijke, Ansible-, rootless-deploy- en Coolify-sleutels hebben verschillende doeleinden.
- Remote root-login staat uit in de beheerde gastconfiguratie; technische sudo-accounts blijven krachtige beheertoegang.
- TLS- en SSH-hostkeycontrole blijven aan. Vertrouw CA’s/hostkeys via een gecontroleerd kanaal.
- De hub-installatie past persoonlijke SSH-toegang periodiek lokaal toe voor actieve Olympra-superusers met een geregistreerde publieke sleutel. De sleutel en rol bepaal je in Olympra. Bewaar bij een herinstallatie de identiteitsgegevens en de publieke sleutels als je bestaande accounts wilt blijven gebruiken.
- Exporteer een hostsleutel voor je lokale `known_hosts` op de hub met `sudo docker compose exec -T app php artisan olympra:ssh-host-key <VM-IP>` vanuit `/opt/olympra`. De opdracht geeft de sleutel pas terug als die via de gekoppelde Proxmox Guest Agent overeenkomt met de geregistreerde sleutel. Een bestaande afwijkende lokale sleutel moet je apart beoordelen.
- Download voor Windows de geverifieerde hostsleutel van de geselecteerde VM of hub via **Mijn SSH-sleutel → SSH instellen in Windows → Geverifieerde hostsleutel downloaden**. Gebruik alleen bestanden die je zo over HTTPS uit je eigen Olympra-installatie hebt gedownload. Importeer ze op je pc vanuit het uitgepakte installatiepakket:

  ```powershell
  Get-ChildItem "$env:USERPROFILE\Downloads\olympra-*.known_hosts" |
    Select-Object -ExpandProperty FullName |
    .\ops\import-ssh-host-key.ps1 -Username chrisw
  ```

  Gebruik je eigen Linux-account en plaats de eerder gedownloade persoonlijke sleutel in `~/.ssh/olympra-<account>-ed25519`. De import vult ook de lokale SSH-config in voor `ssh <account>@<ip>`. Zonder `-Username` importeert het script alleen de hostsleutels. Identieke hostsleutels worden overgeslagen en afwijkende vermeldingen worden geweigerd.
- Gevoelige instellingen, tokens en plannen zijn versleuteld. De oorspronkelijke `APP_KEY` blijft essentieel voor herstel.
- De hubwebapp krijgt geen host-Docker-socket. Native services hebben beperkte netwerkexposure.
- OpenTofu-plannen en Compose worden op het ondersteunde contract gecontroleerd.
- Een stacknetwerk is geen harde VM-/kernelisolatie. Hostbeheerders kunnen hostdata benaderen.

De auditlog registreert hubacties en taakresultaten, geen volledige Linux-forensiek. Back-ups en archieven vragen een eigen toegangs-, encryptie- en retentiebeleid. Zet geen secrets of ongeschoonde logs in issues/pull requests.

## Upgrades, back-ups en herstel

### Upgrade

Maak eerst een consistente snapshot/back-up. Download klaarstaande persoonlijke private keys vóór een app-herstart. Pak het volledige nieuwe pakket in de installatiebron uit; bij root-bestandseigenaarschap kan `sudo unzip` nodig zijn.

```bash
cd "$HOME/olympra-installer"
sudo bash ./install.sh --upgrade
```

Vernieuw de browser met Ctrl+F5. Controleer:

```bash
cd /opt/olympra
sudo docker compose ps
sudo docker compose logs --tail=100 app worker provisioner scheduler
sudo docker compose --project-name olympra-coolify \
  --file /opt/olympra/coolify/compose.yaml ps
```

Een upgrade bewaart `.env`, `APP_KEY` en persistente data. Hij voert geen automatische Foreman-majorupgrade uit. Bewerk releasebestanden niet ad hoc: het manifest zal wijzigingen afwijzen.

#### Compact geheugenprofiel

Gebruik dit profiel tijdens een onderhoudsmoment als Puppet geen systemen meer beheert:

```bash
sudo env OLYMPRA_MEMORY_PROFILE=compact bash ./install.sh --upgrade
```

Na de hubupgrade herstart het script Foreman met één Puma-worker en controleert het de HTTPS-login. Daarna stopt het de lokale Puppet-agent en Puppet Server en schakelt het automatisch starten van die diensten uit. De bestaande TLS-bestanden blijven beschikbaar voor Foreman en Olympra. Regel certificaatonderhoud voordat die certificaten verlopen. Dynflow behoudt zijn orchestrator en worker.

Een upgrade zonder dit profiel voert deze stappen niet uit. Wil je ze terugdraaien op een VM waarop beide Puppet-diensten eerder actief waren, verwijder dan `/etc/systemd/system/foreman.service.d/zz-olympra-memory.conf`, voer `sudo systemctl daemon-reload` en `sudo systemctl restart foreman.service` uit, en zet Puppet terug aan met `sudo systemctl enable --now puppetserver.service puppet.service`.

### Overstappen op het beperkte netwerkprofiel

Een bestaande installatie omschakelen, na snapshot en met werkende SSH-/consoletoegang:

```bash
sudo env OLYMPRA_NETWORK_PROFILE=restricted bash ./install.sh --upgrade
```

Daarna gebruik je `https://<hub-hostnaam>/workspace`. Oude bookmarks op 8444 werken in dit profiel niet meer. Pas bij Authentik de redirect-URI en eventueel bestaande externe webhook-URL’s aan naar de nieuwe publieke URL. Download een klaarstaande private key vóór de app-herstart.

Bestaande installaties zonder profielregistratie behouden bij een gewone upgrade hun eerdere poorten. Het gekozen profiel wordt bewaard in `/etc/olympra/network-profile`. De installer biedt geen automatische terugkeer van restricted naar externe beheerpoorten.

### Back-up

Een consistente volledige hub-VM-snapshot, inclusief alle onderliggende disks, is in deze testfase de eenvoudigste herstelbasis. Neem bij een losse back-up samen mee:

- Applicatieconfiguratie, `.env` en oorspronkelijke encryptiesleutels.
- Hubdatabase, technische sleutels en vertrouwde hostkeys.
- OpenTofu-state, plannen en historie.
- Coolify-configuratie, eigen database en persistente opslag.
- Kuma-opslag, brandinguploads en installatie-/padmetadata.
- Afzonderlijke back-ups van applicatievolumes/data op deployment-VM’s.

Alleen SQLite of alleen broncode is geen volledige back-up. Een hub-snapshot bevat niet vanzelf de data op externe VM’s. Maak databases consistent en test herstel.

### Herstel en diagnose

Lees bij fouten de taakfase en controleer of de externe actie al heeft plaatsgevonden. Verwijder geen OpenTofu-state/locks of historie om opnieuw aanmaken af te dwingen.

Sommige schemamigraties blokkeren rollback zodra relevante historie bestaat. Herstel dan de volledige passende back-up. Externe VM’s of deployments kunnen sinds die back-up gewijzigd zijn; controleer die vóór nieuw beheer.

## Ontwikkelen en testen

### Repository-indeling

```text
.
├── install.sh                  # Controleren, installeren, hervatten en upgraden
├── verify.sh                   # Linux-syntax- en helpercontroles
├── package.ps1                 # Release-ZIP en SHA256-manifest
├── ansible/                    # Playbooks, rollen en taken
├── ops/                        # Platform-, installer- en servicemodules
├── portal/                     # Laravel / Filament-applicatie
│   ├── app/                    # Controllers, services, jobs en modellen
│   ├── database/               # Migraties en testfactories
│   ├── public/                 # JavaScript, CSS en assets
│   ├── resources/provisioning/ # Gast- en stackhelpers
│   ├── resources/opentofu/     # Infrastructuurconfiguratie en providerlock
│   └── tests/                  # Regressietests
├── samples/gitlab-stack-demo/  # GitLab-deploy- en verhuisvoorbeeld
├── AUTHENTIK.md                # Aanvullende OIDC-uitleg
├── PLAN.md                     # Ontwerp-/installatieplan met historie
└── VERIFICATION.md             # Bewijs en resterende praktijktests
```

### Lokale controles

De backend gebruikt PHP 8.6+, Composer, Laravel 13 en Filament 5. Gebruik de PHP-extensies uit `portal/Dockerfile`, waaronder intl, zip, pdo_sqlite en bcmath. Aanvullende tests gebruiken Python/PyYAML, SSH-tools en waar aangegeven OpenTofu of een lokale Kuma-protocolfixture. Werkruimte-assets staan rechtstreeks in `portal/public`; de installer bouwt de runtime met de Dockerfile.

Voor een nieuwe ontwikkelcheckout met geïnstalleerde vereisten (kopieer `.env.example` alleen als er nog geen lokale `.env` is):

```bash
cd portal
composer install
cp .env.example .env
php artisan key:generate
export OLYMPRA_TEST_PYTHON=python3
php artisan test --compact
vendor/bin/pint --test
```

Vanuit de repositoryroot:

```bash
python3 -m unittest discover -s ops -p 'test_*.py'
node --check portal/public/js/olympra.js
bash ./verify.sh
```

De PHP-testconfiguratie gebruikt in-memory SQLite. Sommige integratieproeven vereisen extra lokale fixtures/binaries. Controleer overgeslagen tests: een run zonder die vereisten is niet gelijkwaardig aan het volledige verificatieverslag. Gebruik `install.sh` niet op je normale werkplek om alleen unit-tests te draaien.

### Vastgelegd verificatieresultaat

Voor 0.19.0 is op **19 november 2026** vastgelegd:

| Controle | Resultaat |
| --- | --- |
| Volledige PHP-suite met lokale fixtures | 216 tests geslaagd, 2065 assertions |
| Ops/Python-suite | 20 tests geslaagd |
| PHP-stijl, JavaScript-syntax en ShellCheck | Geslaagd |
| Browser: stacks, rechten, settings, secrets, verhuisflow en mobiel | Geslaagd met lokale login en nagebootste nieuwe API’s |
| Tar-/checksum-/volumehelper | Lokale bestandsproeven met nagebootste Docker-volumes |
| Echte Linux/Coolify-bootstrap en Docker-imagebuild | Niet uitgevoerd in deze verificatieronde |
| Echte GitLab-deployment en SSH-stackverhuizing | Nog als acceptatieproef uitvoeren |

Zie [VERIFICATION.md](VERIFICATION.md). Fixtures bewijzen geen externe netwerkconnectiviteit of correcte rechten op jullie installatie.

### Releasepakket bouwen

Vanuit PowerShell in de repositoryroot:

```powershell
./package.ps1
```

Dit maakt `releases/Olympra-testinstallatie-<versie>.zip` en het bijbehorende `.sha256`-bestand. Het script leest de versie uit de image-tag in `portal/compose.yaml` en neemt `MANIFEST.sha256` op in de ZIP. Een expliciete lijst bepaalt welke bestanden in het pakket komen. Vendor-runtimes, `.env`, lokale databases en ontwikkeltools worden niet verpakt. Shell-/Python-bestanden worden naar LF genormaliseerd.

Verhoog de portalversie per uitgebracht pakket. Verhoog het laatste nummer voor fixes en onderhoud, het middelste nummer voor nieuwe functies vóór 1.0, en ga naar 1.0.0 bij de eerste stabiele release. Vermeld vereiste datamigraties in de release-opmerkingen.

Een GitHub-bronarchief is niet hetzelfde als het installatiepakket. Bouw een compleet releasepakket met bijpassend manifest voordat je de installer gebruikt of als releaseasset aanbiedt.

## Acceptatietests

Voer vóór productiegebruik deze proeven op een wegwerpopstelling uit:

1. Schone installatie, reboot, HTTPS, noodlogin, workers en scheduler controleren.
2. Proxmox koppelen, template kiezen en VM uitrollen; Guest Agent, netwerk, bootstrap en hostkey verifiëren.
3. OpenTofu-plan toepassen en fouten testen zonder VM-/stateverlies.
4. Een Beheerder aan één server koppelen, SSH/sudo testen, intrekken en na Ansible opnieuw testen.
5. Lokale login en optionele Authentik-koppeling testen, inclusief verkeerde wachtwoorden en uitgeschakelde accounts.
6. GitLab-playbooks vastleggen, toegang/software/updates uitvoeren en onbereikbare bron testen.
7. Kuma-registratie, grafiek, achtergrondinventaris en intervalwijziging controleren.
8. Zabbix-agent testen; API-registratie afzonderlijk aanzetten en uitschakelen.
9. Koppel een Test-VM aan Coolify, deploy een voorbeeldrepo en push een nieuwe commit. Controleer de updatemelding en voer de update handmatig uit.
10. Met twee accounts aantonen dat stack A geen beheer/logs van B geeft, ook niet via directe API-verzoeken.
11. Verhoog een persistente teller, verhuis de stack via Olympra en controleer data en URL. Test ook het herstellen van de bronstack.
12. Een volledige back-up terugzetten en sleutels, state, configuratie en externe identiteiten controleren.
13. Verwijder een wegwerpstack via Olympra. Controleer dat de Traefik-route weg is, de naam en poort vrijkomen en het volume bewaard blijft.

## Publiceren op GitHub

Controleer vóór publicatie welke bronbestanden en assets op GitHub mogen staan.

Controleer staged bestanden, niet alleen `.gitignore`. Lokale certificaten, screenshots, testcredentials, klantnamen en runtimebestanden kunnen buiten bestaande ignorepatronen vallen. Een publiek CA-certificaat kan interne infrastructuurgegevens bevatten, ook al is het geen private key.

Gebruik deze opdrachten om de werkmap en staged wijzigingen te bekijken.

```bash
git status --short
git diff --cached --name-only
git diff --cached
```

Publiceer geen `.env`, APP_KEY, tokens, SSH-private keys, databases, OpenTofu-state, migratiearchieven, credentialbestanden of ongeschoonde logs. Controleer ook de Git-historie: verwijderen uit de werkboom wist eerdere commits niet. Een eerder gepubliceerd geheim moet worden ingetrokken/vervangen.

Voeg screenshots pas toe na controle op persoonsgegevens, interne adressen en gebruiksrechten. Voor openbare verspreiding horen een gekozen projectlicentie en een afgesproken meldroute voor beveiligingsproblemen bij de voorbereiding.

## Versiehistorie

<details>
<summary>Wijzigingen in 0.22.1 tot en met 0.24.2</summary>

**0.24.2** · De stackwizard stelt Compose-bestanden voor en ondersteunt een eigen URL en profielen. AgentOS kan via Olympra op Test worden uitgerold. De Traefik-wizard koppelt een Proxmox-VM en kan een bewaakte map voor automatische stackroutes aanmaken.

**0.24.1** · Nieuwe stack toont beheerders welke VM’s ze aan Coolify kunnen koppelen. De repository-updatetest controleert ook het Dockerfile op de gekozen commit.

**0.24.0** · De draaiende Olympra-versie is als bron vastgelegd op GitHub.

**0.23.0** · De hub past persoonlijke SSH-toegang automatisch toe. Olympra levert geverifieerde hostsleutels voor de hub en beheerde Proxmox-VM’s. Het Windows-script importeert die sleutels en stelt desgewenst de persoonlijke SSH-configuratie in.

**0.22.73** · Het stackformulier toont compacte basisvelden, inklapbare instellingen en een groter Compose-invoerveld.

**0.22.72** · Persoonlijke SSH-toegang kan ook worden toegepast als sudo bij een expliciete weigering afsluitcode 0 teruggeeft.

**0.22.71** · Bestaande VM’s ondersteunen persoonlijke SSH-toewijzingen zonder sudo na expliciete inrichting van SSH-beheer.

**0.22.70** · Bestaande VM’s tonen systeem-Docker-inventaris en kunnen vanuit Olympra een Uptime Kuma-monitor krijgen.

**0.22.69** · Bestaande VM’s gebruiken het gewone serveroverzicht. De handleiding beschrijft SSH-inventarisatie en de foutmelding vermeldt het concrete verbindingsprobleem.

**0.22.68** · Bestaande Proxmox-VM’s registreren met status en resources. SSH-inventarisatie is optioneel.

**0.22.67** · Super users kunnen een Docker-image of Compose-configuratie controleren en via Coolify uitrollen. Deze versie bevat ook de P2-fixes, de aangepaste healthcheck en de vernieuwde README.

**0.22.66** · De takenlijst gebruikt meer verticale schermruimte.

**0.22.65** · Het dashboard toont servers en taken links en beschikbaarheid en Proxmox rechts.

**0.22.64** · Instellingen staan in één uitgelijnde lijst met sectiekoppen en zoekfunctie.

**0.22.63** · Rustiger overzicht, doorzoekbare instellingen en een vaste plek om een VM uit te rollen.

**0.22.62** · De MOTD-installatie stopt de Ubuntu-nieuwstimer voordat het bijbehorende script wordt uitgeschakeld.

**0.22.61** · Alle actieve gebruikers kunnen eigen Test-databases aanmaken met één centrale limiet per gebruiker. SSH-rechten worden afzonderlijk beheerd.

**0.22.60** · Mijn account heeft aparte onderdelen voor profiel, beveiliging, SSH en databases.

**0.22.59** · De database-instellingen ondersteunen bevestigde LAN-toegang via het privé-IP en tonen per onderdeel welke actie nog nodig is.

**0.22.58** · Het pgAdmin-inlogscherm toont de kop Aanmelden bij pgAdmin in de Olympra-stijl.

**0.22.57** · Mijn SSH-sleutel bevat een korte Windows-uitleg met een OpenSSH-configuratie per VM.

**0.22.56** · pgAdmin neemt het logo, de achtergrond en de accentkleur over uit Instellingen → Branding.

**0.22.55** · De knop pgAdmin openen staat naast de servertabs op Test-databasehosts met LAN-toegang.

**0.22.54** · pgAdmin gebruikt één binding voor poort 5050 op rootless Docker. De dienstcontrole volgt het ingestelde adres.

**0.22.53** · Na afronding van de shutdown vraagt Olympra de actuele VM-status opnieuw op.

**0.22.52** · Olympra schakelt een VM na bevestiging netjes uit, heft zo nodig de verwijderbeveiliging op en volgt de verwijdertaak in de dialoog.

**0.22.51** · Proxmox-verwijderverzoeken worden zonder JSON-body verstuurd.

**0.22.50** · Verwijderen controleert Coolify vooraf en ruimt de koppeling op nadat Proxmox de VM heeft verwijderd.

**0.22.49** · Bij het opruimen van een verdwenen VM verwijdert Coolify de koppeling zonder SSH naar de oude VM.

**0.22.48** · Een upgrade gebruikt de actuele Coolify-bootstrap bij het vernieuwen van het servicetoken.

**0.22.47** · Het Coolify-servicetoken krijgt het delete-recht voor gecontroleerde ontkoppeling. Een geweigerde verwijdering toont HTTP 403 met uitleg.

**0.22.46** · De verwijderdialoog toont de actuele VM-status en geeft bij fouten de betreffende stap of HTTP-status.

**0.22.45** · VM-verwijdering ruimt databasetoegang en lege Coolify-koppelingen op.

**0.22.44** · De tegel Actieve taken opent een overzicht van actieve taken.

**0.22.43** · De rode knop VM verwijderen staat naast de servertabs. De dialoog toont de controles, vraagt om `DELETE` en geeft feedback tijdens het verwijderverzoek.

**0.22.42** · pgAdmin is op Test-databasehosts bereikbaar via het privé-IP van de VM en poort 5050.

**0.22.41** · De teller Actieve taken telt voor superusers ook VM-uitrollen in de wachtrij en in uitvoering.

**0.22.40** · De Databasehost-wizard geeft aanpasbare vCPU- en RAM-voorstellen voor lage, gemiddelde en hoge gelijktijdige belasting. Voor Test staat Laag vooraf geselecteerd.

**0.22.39** · Het Databasehost-profiel stelt 2 vCPU, 4 GB RAM en 40 GiB schijf voor. De wizard en API vereisen minimaal 2 vCPU, 4 GB RAM en 30 GiB schijf. Voor licht testgebruik toont de wizard een indicatie van 1–5 kleine databases.

**0.22.38** · Genummerde voortgangsbalk voor VM-uitrol.

**0.22.37** · VM-uitrol in vier stappen met afzonderlijke keuzes voor VM-profiel en omgeving.

**0.22.36** · Na lokaal aanmelden opent de werkruimte op hetzelfde domein.

**0.22.35** · Compacte Ubuntu-update- en upgrademeldingen in de gedeelde SSH-banner.

**0.22.34** · Kleuraccenten in de SSH-welkomsttekst op de hub en nieuwe VM’s.

**0.22.33** · Nieuwe VM’s krijgen tijdens de bootstrap dezelfde SSH-welkomsttekst als de hub.

**0.22.32** · Olympra-contourbanner en ontdubbeling van de SSH-systeeminformatie.

**0.22.31** · De hubinstaller wacht bij pakketinstallaties maximaal vijf minuten op de dpkg-vergrendeling.

**0.22.30** · Olympra-logo in de SSH-welkomsttekst.

**0.22.29** · DSE-banner en overzichtelijke systeemgegevens bij SSH-aanmelding.

**0.22.28** · Compacte SSH-welkomsttekst op de Olympra-hub.

**0.22.27** · Installatiepagina voor Test-databases met persoonlijke pgAdmin-accounts, quota, databasezelfservice en intrekken van toegang.

**0.22.26** · Instellingenpagina voor een Test-databasehost, interne pgAdmin-URL en bereikbaarheidscontrole op de VM.

**0.22.25** · VM-profiel Databasehost · Test met PostgreSQL en pgAdmin.

**0.22.24** · Groepen, gebruikers en Proxmox-resourcepools kiezen bij een nieuwe VM.

**0.22.23** · RAM-keuzelijst van 1 tot en met 20 GB bij het aanmaken van een VM.

**0.22.22** · Proxmox-tellers in dezelfde kaartstijl als Beschikbaarheid.

**0.22.21** · Wachtwoordherstel via SMTP voor actieve lokale accounts zonder Authentik-koppeling.

**0.22.20** · SMTP-instellingen, testmail en een instelbare welkomstmail voor nieuwe accounts.

**0.22.19** · Compacter VM-uitrolscherm met ingeklapte uitrolhistorie.

**0.22.18** · Weergavenaam en bewerkbare hostnaamsuggestie bij het aanmaken van VM’s.

**0.22.17** · De ingebouwde hub volgt de ingestelde hubnaam in Beschikbaarheid, Mijn servers en Recente taken.

**0.22.16** · Het Proxmox-overzicht op het dashboard toont de tellers compacter.

**0.22.15** · Onder **Instellingen → Algemeen** bepaalt de hubnaam de naam op het aanmeldscherm en in de werkruimte. De pagina toont de actieve URL en kan vanaf die URL de aanmeldredirect en Livewire controleren.

**0.22.14** · De aanmeldtekst gebruikt de ingestelde hubnaam.

**0.22.13** · Het aanmeldformulier gebruikt de opgeslagen publieke URL ook voor Livewire, zodat de browser de aanmelding via het publieke domein kan versturen.

**0.22.12** · Het aanmeldscherm gebruikt dezelfde instelbare achtergrond als de werkruimte en geeft de afbeelding op brede schermen ruimte naast het aanmeldpaneel.

**0.22.11** · Olympra past de opgeslagen publieke URL toe voordat de authenticatiecontrole een bezoeker naar de aanmeldpagina stuurt.

**0.22.10** · Superusers kunnen onder **Instellingen → Algemeen** de publieke HTTPS-URL van Olympra instellen voor aanmeldredirects en links. Bij een leeg veld gebruikt Olympra de installatie-URL.

**0.22.9** · Het Proxmox-overzicht staat als balk over de volle breedte onder **Je infrastructuur in beeld**.

**0.22.8** · De knop **Server openen** staat rechts en verticaal gecentreerd in de beschikbaarheidslijst.

**0.22.7** · De takenteller op het overzicht toont hoeveel taken in de wachtrij staan of in uitvoering zijn.

**0.22.6** · Het serveroverzicht laat de Kuma-registratiestatus weg zodra de registratie is geslaagd.

**0.22.5** · Het beschikbaarheidspaneel ververst de Kuma-metingen automatisch. Handmatig ophalen kan via de centrale Uptime Kuma-instellingen.

**0.22.4** · Serveropties zijn gegroepeerd onder Status, Workloads, Systeem en Toegang. De groepen lopen op smalle schermen door op de volgende regel.

**0.22.3** · De hub toont bij Ansible de centrale playbookinstellingen en bij Zabbix de lokale agentstatus uit de inventaris. VM-specifieke beheeracties staan op de betrokken VM.

**0.22.2** · De installer gebruikt de officiële versietag `postgres:16.16-alpine` voor de interne Coolify-database. Dit corrigeert de imageverwijzing die het upgradepakket 0.22.1 blokkeerde.

**0.22.1** · De interne Coolify-database gaat van PostgreSQL 15 naar 16.16. De installer voert de migratie uit en bewaart de oude datamap. De portalversie staat op het overzicht naast de build-ID.

</details>

**0.22.0** · Centrale domeinroutering voor stacks via Traefik en Cloudflare.

**0.21.0** · Stackcatalogus, resourcebudgetten en centrale databasekoppeling.

**0.20.0** · Beperkt netwerkprofiel, aanpasbare paden op doel-VM’s en bijgewerkte PHP- en Composer-versies.

## Documentatie en licentie

- **Deze README:** huidige werking, installatie en operationele grenzen van de code op `main`.
- [VERIFICATION.md](VERIFICATION.md): uitgevoerde controles en open externe praktijktests.
- [AUTHENTIK.md](AUTHENTIK.md): aanvullende OIDC-/accountkoppelingsdetails; lees oudere rolbenamingen daarin volgens het huidige rechtenmodel hierboven.
- [PLAN.md](PLAN.md): ontwerp en testplan met historische onderdelen; oude vervolgstappen zijn geen actuele featuregarantie.

De repository bevat op dit moment geen afzonderlijke projectlicentie in een root-`LICENSE`-bestand. De Laravel-gebaseerde Composer-metadata vermeldt MIT; dat alleen legt niet de licentie van alle eigen code en assets vast. Stel de gewenste licentie vast vóór openbare verspreiding. De geïntegreerde componenten en dependencies behouden hun eigen licenties en voorwaarden.

### Stackmonitoring (lokale testbuild 0.25.0)

Bij ingeschakelde Kuma-integratie en automatische registratie probeert de monitoringcyclus een HTTP(S)-monitor voor een succesvol gedeployde stack met bevestigde route te registreren. De monitor gebruikt een eigen stack-ID; bij een nieuwe deployment wordt deze hergebruikt. Stoppen/starten of een gewijzigde route wordt bij de volgende cyclus verwerkt. De stackpagina toont alleen beschikbare actuele meetwaarden. Test deze koppeling eerst op de hub.

### Gebruiksvriendelijkheid 0.25.0

De lokale testbuild introduceert uniforme statusbadges en actiefeedback, live taakoverzichten, zoekfilters voor gebruikers, groepen, applicaties en auditlog, zichtbare uitrolfases, databasequota en automatische stackmonitoring. Bestaande autorisaties blijven leidend.

### 0.25.1

De statuspagina en het dashboard onderscheiden VM- en hubmonitors, applicatiestacks en overige diensten op basis van de echte koppeling. De serverpagina scheidt beheerde servers van de Proxmox-inventaris, inclusief zoekfilter en zichtbaar aantal stacks. De serverpagina toont bij een mislukte inventarisatie de opgeslagen foutmelding.

### 0.25.2
Stackinstellingen groeperen domeinroutering, resourcebudget en configuratie. HTTP-bereikbaarheid onderscheidt zich van de containerstatus. Automatische stackmonitors accepteren succesvolle HTTP-responsen en gebruikelijke redirects (301, 302, 303, 307, 308) zonder de redirect te volgen. Dit is geen healthcheck van de redirectbestemming.

### 0.25.3

Stackpagina: compacte tabnavigatie met iconen, teruglink, duidelijkere primaire actie, kopieerknoppen en logknoppen. Geen wijziging in machtigingen of deploymentlogica.

### 0.25.4

Repository-update: controleer de actuele Coolify-status in plaats van de verouderde statuscache. Toon de bevestigde deploymentcommit, de nieuwste repositorycommit en deploymentfouten. De bestaande deploymentprocedure, volumes en routering blijven behouden.

### 0.25.5

Repository-updates blijven beschikbaar wanneer de containerstatus onbekend of gestopt is, mits Coolify de identiteit van de applicatie bevestigt. Productiepromotie blijft een actieve Test-stack vereisen.

### 0.25.6

Deploymentlogs tonen de bevestigde taakstatus, commit, tijdstippen, uitvoer en foutmarkeringen. Verborgen Coolify-opdrachten worden niet naar de browser gestuurd. Het log kan worden gekopieerd en wordt tijdens actieve deployments vernieuwd.

### 0.25.7

De bulkcontrole neemt ook gestopte repositorystacks mee. Deploymentlogs behouden tekstprefixen en tonen de lokale fout als de providerhistorie ontbreekt. Logwaarden worden afgeschermd na het verwijderen van terminalcodes.

### 0.25.8

Mijn stacks heeft één omgevingsfilter, een zichtbare resultatentelling, klikbare stacknamen en duidelijkere statuslabels. Op mobiel scrollt de tabel binnen het overzicht.

### 0.25.9

Mijn stacks toont per repositorystack of de huidige deployment actueel is, er een update beschikbaar is, of de controle is mislukt. Je kunt de controle opnieuw uitvoeren vanuit het overzicht.

Dockerfile-apps hebben onder Beheren een instelbaar containerprefix. Tijdens deployment combineert Olympra dit prefix met een Git-tag van de exacte commit of met de korte commit-hash als er geen passende tag is gevonden. Met de vaste naam stopt Coolify de oude container voordat de nieuwe start. Een leeg prefix herstelt de standaardnaamgeving.

### 0.25.10

Het Status-scherm heeft een compactere kop, laatste uitlezing en statuskaarten.

Bij stackverwijdering toont Olympra voortgang en controleert het automatisch opnieuw. De stack verdwijnt uit Olympra nadat Coolify de applicatie niet meer toont en er op de deploymenthost geen draaiende stackcontainers meer worden gevonden.
