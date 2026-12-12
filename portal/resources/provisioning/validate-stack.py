#!/usr/bin/env python3
"""Validate shared-host Compose without evaluating templates or executing code."""
import json
import math
import re
import sys
import yaml


def require(condition, message):
    if not condition:
        raise ValueError(message)



def validate(document, host_port, policy=None):
    policy = policy or {}
    if policy.get("expected") is not None:
        require(document == policy["expected"], "Catalogussjabloon wijkt af. Download het gekozen Compose-sjabloon opnieuw en commit het in GitLab.")
    environment = policy.get("environment", {})
    def resolve(value):
        value = str(value)
        for key, replacement in environment.items():
            value = value.replace("${" + key + "}", str(replacement))
        return value
    totals = {"memoryMiB": 0, "cpus": 0, "pids": 0}
    require(isinstance(document, dict) and set(document) <= {'services', 'volumes', 'networks', 'version'}, 'Gebruik services, eigen volumes en eigen netwerken.')
    services = document.get('services')
    require(isinstance(services, dict) and 1 <= len(services) <= 12, 'Gebruik 1 tot 12 services.')
    volumes = document.get('volumes') or {}
    require(isinstance(volumes, dict) and len(volumes) <= 20, 'Ongeldige volumes.')
    for name, options in volumes.items():
        require(re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,50}', name) and options in (None, {}), 'Alleen eigen named volumes zonder external, name of driver-opties zijn toegestaan.')
    networks = document.get('networks', {})
    require(isinstance(networks, dict) and len(networks) <= 12, 'Ongeldige stacknetwerken.')
    for name, options in networks.items():
        require(isinstance(name, str) and re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,50}', name)
                and (options is None or isinstance(options, dict) and set(options) <= {'internal'}
                     and isinstance(options.get('internal', False), bool)),
                'Gebruik alleen eigen stacknetwerken zonder external, name of driver-opties.')
    port_used = False
    dockerfiles = set()
    allowed = {'image', 'build', 'restart', 'ports', 'expose', 'environment', 'volumes', 'depends_on', 'healthcheck', 'command', 'entrypoint', 'working_dir', 'user', 'mem_limit', 'memswap_limit', 'pids_limit', 'cpus', 'init', 'read_only', 'stop_grace_period', 'networks', 'cap_drop', 'security_opt', 'profiles'}
    for name, service in services.items():
        require(isinstance(name, str) and re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,50}', name), 'Ongeldige servicenaam.')
        require(isinstance(service, dict) and set(service) <= allowed, 'Onveilige of niet-ondersteunde service-opties. Gebruik geen hostmounts, sockets, privileged of container_name.')
        profiles = service.get('profiles', [])
        require(isinstance(profiles, list) and all(isinstance(profile, str) and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{1,63}', profile) for profile in profiles), 'Ongeldige Compose-profielen.')
        attached = service.get('networks', [])
        require(isinstance(attached, list) and all(isinstance(network, str) and network in networks for network in attached),
                'Verwijs alleen naar eigen stacknetwerken.')
        require(service.get('cap_drop', []) in ([], ['ALL']), 'Gebruik cap_drop alleen met ALL.')
        require(service.get('security_opt', []) in ([], ['no-new-privileges:true']), 'Gebruik alleen no-new-privileges:true.')
        if 'image' in service:
            require(isinstance(service['image'], str) and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_./:@-]{0,249}', service['image']), 'Gebruik een vaste imageverwijzing.')
        if 'build' in service:
            build = service['build']
            require(isinstance(build, str) or isinstance(build, dict) and set(build) <= {'context', 'dockerfile', 'target', 'args'}, 'Ongeldige buildinstellingen.')
            context = build if isinstance(build, str) else build.get('context', '.')
            require(isinstance(context, str) and re.fullmatch(r'(?:\./)?[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*', context)
                    and '..' not in context.split('/'), 'Gebruik een buildcontext binnen de repository.')
            if isinstance(build, dict) and 'dockerfile' in build:
                require(isinstance(build['dockerfile'], str) and re.fullmatch(r'[A-Za-z0-9_./-]{1,150}', build['dockerfile']) and '..' not in build['dockerfile'].split('/') and not build['dockerfile'].startswith('/'), 'Ongeldig Dockerfilepad.')
            dockerfile = build.get('dockerfile', 'Dockerfile') if isinstance(build, dict) else 'Dockerfile'
            dockerfiles.add('/'.join(part for part in (context + '/' + dockerfile).split('/') if part != '.'))
        if policy.get('budget'):
            memory = resolve(service.get('mem_limit', ''))
            match = re.fullmatch(r'([0-9]+)([mMgG])', memory)
            require(match is not None, 'Iedere service moet een eindige mem_limit in MiB (m) of GiB (g) hebben.')
            memory_mib = int(match[1]) * (1024 if match[2].lower() == 'g' else 1)
            require(resolve(service.get('memswap_limit', '')) == memory and memory_mib > 0, 'Stel memswap_limit gelijk aan de positieve mem_limit.')
            cpu = float(resolve(service.get('cpus', 'nan')))
            pids_value = resolve(service.get('pids_limit', ''))
            require(math.isfinite(cpu) and cpu > 0 and re.fullmatch(r'[0-9]+', pids_value) and int(pids_value) > 0, 'Iedere service moet positieve eindige CPU- en PID-grenzen hebben.')
            totals['memoryMiB'] += memory_mib
            totals['cpus'] += cpu
            totals['pids'] += int(pids_value)
        for port in service.get('ports') or []:
            port = resolve(port)
            require(isinstance(port, str) and re.fullmatch(r'(?:'+str(host_port)+r'|\$\{OLYMPRA_PORT\}):[0-9]{1,5}', port) and not port_used, 'Gebruik alleen de toegewezen hostpoort of ${OLYMPRA_PORT}, eenmaal per stack.')
            require(1 <= int(port.split(':')[1]) <= 65535, 'Ongeldige containerpoort.')
            port_used = True
        for mount in service.get('volumes') or []:
            require(isinstance(mount, str), 'Gebruik named-volume short syntax.')
            match = re.fullmatch(r'([A-Za-z][A-Za-z0-9_-]{0,50}):(/[A-Za-z0-9_./-]+)(:ro)?', mount)
            require(match and match[1] in volumes and '..' not in match[2].split('/'), 'Bindmounts en volumes van andere stacks zijn niet toegestaan.')
        require(service.get('restart', 'unless-stopped') in ('no', 'always', 'unless-stopped', 'on-failure'), 'Ongeldig herstartbeleid.')
    if policy.get('budget'):
        for key, value in totals.items():
            require(value <= policy['budget'][key] + 0.000001, 'De som van containergrenzen overschrijdt het stackbudget.')
    return {'ok': True, 'services': len(services), 'volumes': list(volumes), 'dockerfiles': sorted(dockerfiles),
            'images': [{'service': name, 'reference': service.get('image'), 'built': 'build' in service} for name, service in services.items()]}


try:
    content = sys.stdin.read(131073)
    require(len(content.encode()) <= 131072 and content.count('\n') <= 3000, 'Composebestand is te groot.')
    require(not re.search(r'(^|\s)[&*!][A-Za-z]', content), 'YAML-tags en anchors zijn niet toegestaan.')
    result = validate(yaml.safe_load(content), int(sys.argv[1]), json.loads(sys.argv[2]) if len(sys.argv) > 2 else None)
    print(json.dumps(result))
except yaml.YAMLError:
    print(json.dumps({'ok': False, 'error': 'Ongeldige YAML; parserdetails worden niet opgeslagen.'}))
    sys.exit(1)
except Exception as error:
    print(json.dumps({'ok': False, 'error': str(error)[:300]}))
    sys.exit(1)
