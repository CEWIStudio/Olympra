# Olympra — lokale accounts en optioneel Authentik

Olympra beheert gebruikers, groepen en rechten zelf. Je kunt volledig lokaal
 werken. Authentik is een optionele extra manier om bij een bestaand account aan
 te melden. Lokale login en de afzonderlijke noodbeheerder blijven beschikbaar.

## Lokale gebruikers en groepen

1. Meld aan met de noodbeheerder of een eigen lokaal beheeraccount.
2. Maak onder **Beheer → Groepen** de gewenste groepen aan.
3. Maak onder **Beheer → Gebruikers** een account met het echte e-mailadres,
   een rol, groepslidmaatschap en een lokaal wachtwoord van minimaal 16 tekens.
4. Koppel de groepsnaam bij een server aan de toegestane Olympra-groepen.
5. Test lokale aanmelding voordat je Authentik koppelt.

| Rol | Rechten |
|---|---|
| Beheerder | Alle servers, koppelingen, gebruikers/groepen, audit en deployments |
| Operator | Toegewezen servers, eigen applicaties deployen en inventaris verversen |
| Alleen lezen | Toegewezen servers en hun inventaris bekijken |

Groepen regelen toegang tot serverpagina's. De rol regelt welke acties zijn
 toegestaan. Dit maakt geen Linux-accounts aan: persoonlijke SSH-gebruikers en
 sudo stel je apart bij VM-uitrol in. Bij uitschakelen van een account worden
 actieve sessies ingetrokken en worden volgende acties/jobs geweigerd.

## Authentik instellen

1. Maak in jullie bestaande Authentik een Application en confidential OAuth2/
   OpenID-provider. Gebruik authorization code met PKCE/S256.
2. Stel de strict redirect URI in op
   `https://<hub-host>/auth/authentik/callback`; host en poort moeten kloppen. Legacy-installaties gebruiken nog :8444; bij omschakelen naar het beperkte 443-profiel moet de redirect worden bijgewerkt.
3. Gebruik scopes **openid, profile, email**. De gebruiker moet hetzelfde
   e-mailadres hebben als zijn lokale Olympra-account. Geef alleen gewenste
   personen toegang tot de applicatie. MFA kan via Authentik worden afgedwongen.
4. Vul onder **Beheer → Authentik** de issuer, client-ID en het clientsecret in.
   Issuervoorbeeld: `https://auth.dero-groep.nl/application/o/olympra/`.
5. Houd de modus eerst lokaal en sla op. Start vanuit het lokale beheeraccount
   **Test Authentik-login**. Een geldige aanmelding test de koppeling; er zijn
   geen speciale Authentik-beheergroepen vereist voor deze configuratietest.
6. Schakel daarna **Authentik + lokale Olympra-accounts** in en sla op.

## Een bestaand account veilig koppelen

- De gebruiker kiest **Aanmelden met Authentik** en rondt die login af.
- Als het provider-subject nog onbekend is maar het e-mailadres overeenkomt,
  verschijnt een bevestigingspagina. De gebruiker voert één keer zijn bestaande
  **lokale Olympra-wachtwoord** in.
- Daarna worden de vaste combinatie van issuer en subject aan hetzelfde
  Olympra-account gekoppeld. Gebruikers-ID, rechten, groepen, wachtwoord,
  servertoegang, GitLab-koppeling en applicaties blijven behouden.
- Latere logins gebruiken die vaste identiteit, ook als het e-mailadres bij de
  provider verandert. Een e-mailadres alleen geeft nooit toegang tot een account.
- De bevestiging verloopt na vijf minuten, is eenmalig en is aan de sessie en
  huidige providerconfiguratie gebonden. Uitgeschakelde accounts en de
  noodbeheerder kunnen niet op deze manier worden gekoppeld.
- Voor een onbekend e-mailadres moet een beheerder eerst een lokaal account
  aanmaken. Er is geen automatische registratie of roltoekenning door Authentik.

Een beheerder kan de koppeling bij de gebruiker verwijderen wanneer lokale
 toegang aanwezig is. De gebruiker kan dan lokaal blijven aanmelden.

## Upgrade van oudere versies

Bestaande gebruikers-ID's, rollen, groepsnamen, subject-ACL's en gekoppelde
 applicaties blijven behouden. Bestaande Authentik-identiteiten krijgen een
 expliciete issuer/subject-koppeling. Hun rollen en groepen worden voortaan
 lokaal beheerd: latere wijzigingen in Authentik-groepen passen Olympra-rechten
 niet automatisch aan.

Oudere Authentik-only accounts krijgen niet automatisch een bekend lokaal
 wachtwoord. Een beheerder kan bij zo'n account **Lokaal aanmelden toestaan**
 inschakelen en een nieuw wachtwoord instellen. Daarna werkt het account ook
 onafhankelijk van Authentik. Voor bestaande provider-only achtergrondtoegang
 kan offline_access/een refresh token nog nodig zijn; lokale accounts hebben
 deze afhankelijkheid niet.

## Noodbeheer en techniek

`breakglass@olympra.local` blijft een apart lokaal noodaccount. Bewaar het
 wachtwoord in jullie kluis. Het staat na installatie in
 `/root/olympra-secrets/olympra-breakglass.txt`. Gebruik een eigen individueel
 beheeraccount voor dagelijks werk. Onder Mijn account kan een lokaal wachtwoord
 worden gewijzigd; hierbij worden de eigen sessies beëindigd.

Laravel-authenticatie verzorgt lokale wachtwoorden en sessies. Socialite met
 socialiteproviders/authentik verzorgt OIDC-state en PKCE. Provider-tokens en de
 tijdelijke koppelgegevens worden versleuteld; er wordt geen eigen JWT-verifier
 toegevoegd. Sessies en wijzigingen blijven onder Laravel-CSRF-controle vallen.
 Provider-tokens worden niet tussen verschillende issuers/subjects hergebruikt.

Foreman blijft een afzonderlijke beheerinterface. Olympra maakt daarin geen
 accounts aan en synchroniseert geen Foreman-rollen.
