# Olympra

**One place to oversee it all.**

Olympra is een centrale infrastructuurhub voor het uitrollen van virtuele machines, beheren van Linux-servers en deployen van applicaties vanuit GitLab. Het brengt Proxmox, OpenTofu, Ansible, Coolify en monitoring samen in één webomgeving, met lokale gebruikers, groepen en rechten per server en stack.

De beheercomponenten draaien op **één Olympra-server**. Proxmox verzorgt de virtuele machines; een eigen GitLab, een bestaande Zabbix-server en optioneel Authentik worden via de instellingen gekoppeld. De hub kan zelf een VM of fysieke server zijn.

**Huidige pakketversie: 0.19.0 · Status: ontwikkel- en testversie.**

De code bevat de beschreven functies en geautomatiseerde controles. Dat betekent niet dat alle integraties al op een echte Linux-/Proxmox-/Coolify-omgeving zijn gevalideerd. Gebruik eerst een afgeschermde testomgeving en doorloop de [acceptatietests](#acceptatietests).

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
- [Stacks verhuizen](#stacks-verhuizen)
- [Monitoring en inventarisatie](#monitoring-en-inventarisatie)
- [Branding](#branding)
- [Mappen en persistente gegevens](#mappen-en-persistente-gegevens)
- [Beveiliging](#beveiliging)
- [Upgrades, back-ups en herstel](#upgrades-back-ups-en-herstel)
- [Ontwikkelen en testen](#ontwikkelen-en-testen)
- [Acceptatietests](#acceptatietests)
- [Voorbereiden op GitHub](#voorbereiden-op-github)
- [Documentatie en licentie](#documentatie-en-licentie)

## Wat is Olympra?

Olympra geeft beheerders en gebruikers één plek voor het dagelijkse beheer van hun toegewezen infrastructuur. Een typische workflow is:

1. Een Super user koppelt Proxmox, kiest een bestaand cloud-init-template en stelt standaarden in.
2. Een bevoegde beheerder vraagt een VM aan met resources, netwerk en toegang.
3. OpenTofu maakt de VM; de bootstrap en Ansible richten de gast in.
4. De hub verzamelt inventaris en voert de ingestelde monitoringregistraties uit.
5. Een Super user kan de VM expliciet aan Coolify koppelen voor applicatiestacks.
6. Een stackeigenaar deployt vanuit zijn eigen GitLab-project en ziet alleen de toegestane stacks.

Olympra heeft een Laravel/PHP-backend met Filament en een eigen vormgegeven werkruimte op `/workspace`. Langdurige acties draaien in achtergrondworkers. De browser toont taakstatussen en laatst opgehaalde gegevens.

GitHub kan de broncode en releases van **Olympra zelf** huisvesten. De huidige integraties voor applicatierepositories en Ansible-playbooks gebruiken **GitLab**. Publiceren op GitHub voegt niet automatisch een GitHub-deploymentintegratie toe.

## Functies en huidige grenzen

| Onderdeel | Beschikbaar in de huidige code | Grens of aandachtspunt |
| --- | --- | --- |
| Accounts | Lokale gebruikers, groepen, rollen en noodbeheerder | Authentik is optioneel |
| SSO | Authentik via OpenID Connect, met bevestigde accountkoppeling | Een gelijk e-mailadres alleen geeft geen toegang |
| Proxmox | Resourceoverzicht, templates, dynamische opslag en bridges | Een ingelezen VM is nog geen beheerde Linux-server |
| OpenTofu | Nieuwe VM’s en gecontroleerde wijzigingsplannen | Geen automatische import, verwijdering, vervanging of schijfverkleining |
| Ansible | SSH-policy, sudo, standaardpakketten, Zabbix-agent en pakketupdates | Eigen playbooks moeten het beheercontract blijven uitvoeren |
| GitLab-playbooks | Vaste broncommit per taak en publiceren van meegeleverde playbooks | Een push start niet vanzelf updates op alle VM’s |
| Inventarisatie | Containers binnen de beheerde deployomgeving, pakketten en services | Geen volledige Linux-activiteitenaudit |
| Uptime Kuma | Centrale service, statuslijst, grafiekpopup en VM-monitorregistratie | Eigen beheerlogin |
| Zabbix | Centrale agentinstellingen en optionele API-hostregistratie | Bestaande externe Zabbix-server/proxy nodig |
| Coolify | VM-koppeling, GitLab-applicaties, Compose-stacks, bediening en logs | Begrensde set native functies |
| Stackrechten | Eigenaar plus bekijken/beheren voor gebruikers en groepen | Hostbeheerders kunnen hostdata benaderen |
| Stackverhuizing | Gecontroleerde cold copy met behouden bron | Ondersteunde lokale named volumes, maximaal 2 GiB samen |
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
    Queue --> GitLab[Eigen GitLab]
    Tofu --> Proxmox[Proxmox-cluster]
    Proxmox --> VMs[Test / Acceptatie / Productie VM’s]
    Ansible --> VMs
    Coolify --> VMs
    VMs --> Zabbix[Bestaande Zabbix-server of proxy]
```

De webapp, deploymentworker, provisioningworker en scheduler gebruiken dezelfde Olympra-code. OpenTofu draait binnen de provisioningomgeving; er is geen aparte OpenTofu-server of externe state-service nodig.

Coolify draait met eigen database en Redis op hetzelfde systeem. De native interface en databases hebben geen gepubliceerde poorten. Olympra communiceert via een intern Docker-netwerk. De native localhostserver wordt uitgeschakeld; de engine krijgt geen root-SSH-toegang tot de Olympra-host.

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

Een stacktoewijzing geeft geen host-SSH of sudo. Super users en beheerders van de betreffende host kunnen de stacks op die host wel beheren; hun Linux-bevoegdheden geven ook toegang tot hostdata. Voor onderling niet vertrouwde workloads is een afzonderlijke VM de sterkere scheiding.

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

Kopieer `Olympra-testinstallatie.zip` uit een gecontroleerde release naar de hub:

```bash
sudo apt-get update
sudo apt-get install -y unzip
mkdir -p "$HOME/olympra-installer"
unzip -o "$HOME/Olympra-testinstallatie.zip" -d "$HOME/olympra-installer"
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

Bij een werkelijk gestarte maar afgebroken eerste installatie:

```bash
sudo bash ./install.sh --resume
```

Volg de foutmelding en het genoemde logbestand. `--resume` is niet voor een eerste run; `--upgrade` vereist een voltooide installatie.

### 4. Eerste login

Open `https://<hub-hostnaam>:8444/workspace`. De lokale noodbeheerder is `breakglass@olympra.local`. Het wachtwoord wordt per installatie gegenereerd:

```bash
sudo less /root/olympra-secrets/olympra-breakglass.txt
```

Er is geen publiek standaardwachtwoord. Bewaar de noodlogin in een kluis en maak een eigen individueel Super-user-account voor dagelijks beheer. Foreman en Uptime Kuma hebben hun eigen beheerlogin.

Verifieer en vertrouw de gebruikte CA of plaats een passend intern vertrouwd certificaat. Schakel certificaatcontrole niet uit om een verkeerde hostnaam of onbekende CA te omzeilen.

### Interfaces en poorten

| Interface | Adres / poort | Bereik |
| --- | --- | --- |
| Olympra | HTTPS `8444` | Gebruikers en beheerders via het bedoelde netwerk |
| Foreman | HTTPS `443` | Beheerders |
| Uptime Kuma | HTTPS `8445` | Bevoegde monitoringbeheerders |
| SSH op de hub | TCP `22` | Systeembeheerders |
| Foreman Smart Proxy | HTTPS `8443` | Alleen waar infrastructuurintegratie dit nodig heeft |
| Olympra-backend | `127.0.0.1:3100` | Alleen lokaal, achter Apache |
| Kuma-backend | `127.0.0.1:3301` | Alleen lokaal, achter Apache |
| Native Coolify / PostgreSQL / Redis | Geen gepubliceerde hostpoorten | Interne containernetwerken |
| Applicaties | Gekozen hostpoort, doorgaans `20000–40000` | Op de betreffende deployment-VM |

Open alleen noodzakelijke poorten tussen de juiste netwerken. De installer maakt geen brede firewall-openingen voor applicaties.

## Eerste configuratie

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
https://<hub-hostnaam>:8444/auth/authentik/callback
```

Vul issuer, client-ID en clientsecret in bij **Instellingen → Authentik**. Test voordat je activeert. Bij een gelijk e-mailadres bevestigt een bestaande gebruiker één keer met zijn lokale wachtwoord; daarna geldt de vaste issuer/subject-koppeling. Onbekende adressen worden niet automatisch geregistreerd. De noodbeheerder blijft lokaal beschikbaar.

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

### VM-beheer met OpenTofu

Voor nieuw door deze engine beheerde VM’s ondersteunt **VM-beheer** plannen voor vCPU, RAM, schijfvergroting en aan/uit-status. Controleer het plan en bevestig toepassing binnen de geldigheidsduur van 15 minuten.

State en plannen worden per VM versleuteld opgeslagen. Alleen gegenereerde configuratie met vastgelegde provider wordt gebruikt; willekeurige HCL uit GitLab wordt niet uitgevoerd. Delete/replace, schijfverkleining en onverwachte resourcewijzigingen worden geweigerd. Ontbrekende state leidt tot stoppen, niet tot opnieuw aanmaken.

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

1. Koppel het persoonlijke GitLab-account van de eigenaar.
2. Kies onder **Stacks** een gekoppelde host en eigenaar.
3. Kies project, branch, buildtype en bestandspad, eventueel via een standaardstackprofiel.
4. Reserveer een hostpoort en sla omgevingsvariabelen/secrets op.
5. Start de deployment en controleer taakresultaat en logs.
6. Ken als Super user de gewenste gebruikers-/groepsrechten toe.

Standaardprofielen staan bij **Instellingen → Coolify en stackprofielen** en leggen project, ref, buildtype en pad vast. Een profiel maakt niet vanzelf voor iedere gebruiker dezelfde repository toegankelijk; diens GitLab-rechten blijven nodig.

Een deployment gebruikt een gecontroleerde GitLab-commit. API-aanvaarding is nog geen geslaagde build: de taak blijft ingediend totdat de engine het resultaat meldt. Start/stop/herstart en logs zijn beschikbaar voor wie de stack mag beheren. Er is geen ingebouwde browsershell.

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

Configureer automatische deployments op de applicatie en registreer de GitLab-webhook via Olympra. GitLab moet de HTTPS-hook op de hub kunnen bereiken en het certificaat vertrouwen.

Olympra controleert hooksecret, branch, commit en dubbele leveringen. De worker controleert bevoegdheden opnieuw en slaat achterhaalde automatische commits over. Native automatische Coolify-deployments en previews staan uit, zodat deze workflow via Olympra blijft lopen.

### Voorbeeldproject

In [`samples/gitlab-stack-demo`](samples/gitlab-stack-demo/) staan een Dockerfile, Compose-bestand en webapp met persistente bezoekteller. Plaats de bestanden in een eigen GitLab-project en kies Docker Compose met pad `/docker-compose.yml`.

Het voorbeeld helpt deployments en behoud van volumedata tijdens verhuizing te controleren. Het is geen productieapplicatie of beveiligingstest.

## Stacks verhuizen

Alleen een Super user kan een stack naar een andere gekoppelde host verhuizen. Het is een **cold move met onderbreking**:

1. Het plan controleert bron, doel, bevestigde commit, configuratie, volumes en ruimte.
2. De beheerder bevestigt downtime en uitvoering.
3. Olympra bereidt een aparte doelstack voor met dezelfde commit en beschikbare configuratie/secrets.
4. De bron wordt gestopt; ondersteunde volumes worden via gecontroleerde SSH en een checksumarchief overgedragen.
5. De doelstack wordt gedeployd. De hubkoppeling wijst nog naar de bron.
6. Na controle van de applicatie bevestigt de beheerder afronden. Alleen bij bevestigde succesvolle deployment en passende doelidentiteit schakelt de koppeling om.

De stabiele applicatie-identiteit en stack-ACL blijven behouden. Bronstack, bronvolumes en archieven worden niet automatisch verwijderd.

| Onderdeel | Huidige grens |
| --- | --- |
| Data | Lokale benoemde Docker-volumes, samen maximaal **2 GiB** |
| Archief | Maximaal **4 GiB** |
| Hosts | Python **3.12+**, gecontroleerde SSH-hostkeys en geschikte beheerverbinding |
| Ruimte | Bron meer dan 5 GiB vrij; aanvullende ruimte op hub/doel voor archief, volumes en reserve |
| Niet meegenomen | Bindmounts, anonieme volumes, writable containerlaag, externe databases en DNS |
| Images | Dezelfde GitLab-commit wordt opnieuw gebouwd; image-inhoud is niet vanzelf identiek |

Pin images/dependencies voor reproduceerbaarheid en verplaats externe data via een passende procedure. Een onbekend resultaat wordt niet automatisch opnieuw uitgevoerd.

Herstel stopt eerst het doel en vraagt zo nodig herstart van de bron. Gewijzigde doeldata worden niet teruggekopieerd. Archieven zijn met bestandsrechten beschermd, maar niet afzonderlijk versleuteld. Beoordeel data en retentie voordat je handmatig opruimt.

## Monitoring en inventarisatie

### Achtergrondinventarisatie

De scheduler verzamelt inventaris ook zonder geopende serverpagina. Het interval is centraal instelbaar: standaard vijf minuten, bereik 1–1440 minuten. De serverpagina ververst de weergave en toont het tijdstip van de laatste waarneming.

Inventaris bevat pakketten, services en containers binnen de ondersteunde deployomgeving. Een rootless Docker-account ziet niet automatisch containers van andere accounts of een andere daemon. Een ontbrekende container betekent niet dat op de hele host niets draait.

Dit is een momentopname, geen volledige activiteitenaudit, sessieopname of continue registratie van handmatige configuratiewijzigingen.

### Uptime Kuma

Kuma draait centraal op de hub. Maak op poort 8445 een eigen beheeraccount en koppel het via de Olympra-instellingen. Olympra bewaart het verkregen beheer-token versleuteld, niet het ingevulde wachtwoord of de eenmalige 2FA-code.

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

De basis bevat ook gereserveerde SSH-/stackmappen en omgevingen; niet alle native data worden daarheen verplaatst. De instellingen tonen de feitelijke locaties. Het basispad wijzigen vereist een gecontroleerde migratie; het is geen live verplaatsknop.

## Beveiliging

Belangrijke grenzen in het huidige ontwerp:

- Lokale noodtoegang blijft beschikbaar naast optioneel Authentik.
- E-mailovereenkomst koppelt accounts pas na lokale wachtwoordbevestiging.
- API’s en achtergrondtaken controleren actuele identiteit en scope.
- Persoonlijke, Ansible-, rootless-deploy- en Coolify-sleutels hebben verschillende doeleinden.
- Remote root-login staat uit in de beheerde gastconfiguratie; technische sudo-accounts blijven krachtige beheertoegang.
- TLS- en SSH-hostkeycontrole blijven aan. Vertrouw CA’s/hostkeys via een gecontroleerd kanaal.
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

De backend gebruikt PHP 8.4+, Composer, Laravel 13 en Filament 5. Gebruik de PHP-extensies uit `portal/Dockerfile`, waaronder intl, zip, pdo_sqlite en bcmath. Aanvullende tests gebruiken Python/PyYAML, SSH-tools en waar aangegeven OpenTofu of een lokale Kuma-protocolfixture. Werkruimte-assets staan rechtstreeks in `portal/public`; de installer bouwt de runtime met de Dockerfile.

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

Dit maakt `Olympra-testinstallatie.zip`, een bijbehorende SHA256 en `MANIFEST.sha256` met een expliciete bestandsallowlist. Vendor-runtimes, `.env`, lokale databases en ontwikkeltools worden niet verpakt. Shell-/Python-bestanden worden naar LF genormaliseerd.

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
9. Test-VM expliciet aan Coolify koppelen, voorbeeldstack deployen en push/webhook testen.
10. Met twee accounts aantonen dat stack A geen beheer/logs van B geeft, ook niet via directe API-verzoeken.
11. Persistente teller verhogen, stack verhuizen en data controleren vóór afronden; herstel apart testen.
12. Een volledige back-up terugzetten en sleutels, state, configuratie en externe identiteiten controleren.

## Voorbereiden op GitHub

Deze README is bedoeld als startpagina voor de bronrepository; er wordt niets automatisch gepubliceerd. Kies vóór de eerste push welke bronbestanden en assets publiek mogen worden.

Controleer staged bestanden, niet alleen `.gitignore`. Lokale certificaten, screenshots, testcredentials, klantnamen en runtimebestanden kunnen buiten bestaande ignorepatronen vallen. Een publiek CA-certificaat kan interne infrastructuurgegevens bevatten, ook al is het geen private key.

Als de repository al is geïnitialiseerd:

```bash
git status --short
git diff --cached --name-only
git diff --cached
```

Publiceer geen `.env`, APP_KEY, tokens, SSH-private keys, databases, OpenTofu-state, migratiearchieven, credentialbestanden of ongeschoonde logs. Controleer ook de Git-historie: verwijderen uit de werkboom wist eerdere commits niet. Een eerder gepubliceerd geheim moet worden ingetrokken/vervangen.

Voeg screenshots pas toe na controle op persoonsgegevens, interne adressen en gebruiksrechten. Voor openbare verspreiding horen een gekozen projectlicentie en een afgesproken meldroute voor beveiligingsproblemen bij de voorbereiding.

## Documentatie en licentie

- **Deze README:** huidige werking, installatie en operationele grenzen van 0.19.0.
- [VERIFICATION.md](VERIFICATION.md): uitgevoerde controles en open externe praktijktests.
- [AUTHENTIK.md](AUTHENTIK.md): aanvullende OIDC-/accountkoppelingsdetails; lees oudere rolbenamingen daarin volgens het huidige rechtenmodel hierboven.
- [PLAN.md](PLAN.md): ontwerp en testplan met historische onderdelen; oude vervolgstappen zijn geen actuele featuregarantie.

De repository bevat op dit moment geen afzonderlijke projectlicentie in een root-`LICENSE`-bestand. De Laravel-gebaseerde Composer-metadata vermeldt MIT; dat alleen legt niet de licentie van alle eigen code en assets vast. Stel de gewenste licentie vast vóór openbare verspreiding. De geïntegreerde componenten en dependencies behouden hun eigen licenties en voorwaarden.
