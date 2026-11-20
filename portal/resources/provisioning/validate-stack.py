#!/usr/bin/env python3
"""Validate shared-host Compose without evaluating templates or executing code."""
import json
import re
import sys
import yaml


def require(condition, message):
    if not condition:
        raise ValueError(message)


def validate(document, host_port):
    require(isinstance(document, dict) and set(document) <= {'services', 'volumes', 'version'}, 'Alleen services en eigen named volumes zijn toegestaan.')
    services = document.get('services')
    require(isinstance(services, dict) and 1 <= len(services) <= 12, 'Gebruik 1 tot 12 services.')
    volumes = document.get('volumes') or {}
    require(isinstance(volumes, dict) and len(volumes) <= 20, 'Ongeldige volumes.')
    for name, options in volumes.items():
        require(re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,50}', name) and options in (None, {}), 'Alleen eigen named volumes zonder external, name of driver-opties zijn toegestaan.')
    port_used = False
    allowed = {'image', 'build', 'restart', 'ports', 'expose', 'environment', 'volumes', 'depends_on', 'healthcheck', 'command', 'entrypoint', 'working_dir', 'user', 'mem_limit', 'cpus', 'init', 'read_only', 'stop_grace_period'}
    for name, service in services.items():
        require(isinstance(name, str) and re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,50}', name), 'Ongeldige servicenaam.')
        require(isinstance(service, dict) and set(service) <= allowed, 'Onveilige of niet-ondersteunde service-opties: gebruik geen hostmounts, sockets, privileged, extra netwerken of container_name.')
        if 'image' in service:
            require(isinstance(service['image'], str) and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_./:@-]{0,249}', service['image']), 'Gebruik een vaste imageverwijzing.')
        if 'build' in service:
            build = service['build']
            require(build == '.' or isinstance(build, dict) and set(build) <= {'context', 'dockerfile', 'target', 'args'} and build.get('context', '.') == '.', 'Buildcontext moet de repository zijn, zonder externe contexts of hostnetwerk.')
            if isinstance(build, dict) and 'dockerfile' in build:
                require(isinstance(build['dockerfile'], str) and re.fullmatch(r'[A-Za-z0-9_./-]{1,150}', build['dockerfile']) and '..' not in build['dockerfile'].split('/') and not build['dockerfile'].startswith('/'), 'Ongeldig Dockerfilepad.')
        for port in service.get('ports') or []:
            require(isinstance(port, str) and re.fullmatch(r'(?:'+str(host_port)+r'|\$\{OLYMPRA_PORT\}):[0-9]{1,5}', port) and not port_used, 'Gebruik alleen de toegewezen hostpoort of ${OLYMPRA_PORT}, eenmaal per stack.')
            require(1 <= int(port.split(':')[1]) <= 65535, 'Ongeldige containerpoort.')
            port_used = True
        for mount in service.get('volumes') or []:
            require(isinstance(mount, str), 'Gebruik named-volume short syntax.')
            match = re.fullmatch(r'([A-Za-z][A-Za-z0-9_-]{0,50}):(/[A-Za-z0-9_./-]+)(:ro)?', mount)
            require(match and match[1] in volumes and '..' not in match[2].split('/'), 'Bindmounts en volumes van andere stacks zijn niet toegestaan.')
        require(service.get('restart', 'unless-stopped') in ('no', 'always', 'unless-stopped', 'on-failure'), 'Ongeldig herstartbeleid.')
    return {'ok': True, 'services': len(services), 'volumes': list(volumes)}


try:
    content = sys.stdin.read(131073)
    require(len(content.encode()) <= 131072 and content.count('\n') <= 3000, 'Composebestand is te groot.')
    require(not re.search(r'(^|\s)[&*!][A-Za-z]', content), 'YAML-tags en anchors zijn niet toegestaan.')
    result = validate(yaml.safe_load(content), int(sys.argv[1]))
    print(json.dumps(result))
except yaml.YAMLError:
    print(json.dumps({'ok': False, 'error': 'Ongeldige YAML; parserdetails worden niet opgeslagen.'}))
    sys.exit(1)
except Exception as error:
    print(json.dumps({'ok': False, 'error': str(error)[:300]}))
    sys.exit(1)
