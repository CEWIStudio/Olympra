<?php

return ['portal_image' => env('OLYMPRA_PORTAL_IMAGE', ''), 'network_profile' => env('OLYMPRA_NETWORK_PROFILE', 'legacy'), 'zabbix_ca_directory' => env('OLYMPRA_ZABBIX_CA_DIRECTORY', '/var/lib/olympra/zabbix-ca'), 'kuma_internal_url' => env('OLYMPRA_KUMA_INTERNAL_URL', 'http://uptime-kuma:3001'),
    'layout_file' => env('OLYMPRA_LAYOUT_FILE', '/etc/olympra/paths.json'),
    'coolify_url' => 'http://coolify:8080',
    'stack_python' => env('OLYMPRA_STACK_PYTHON', '/opt/olympra-ansible/bin/python3'),
    'stack_moves_directory' => env('OLYMPRA_STACK_MOVES_DIRECTORY', '/var/lib/olympra/stack-moves'),
    'ansible_binary' => env('OLYMPRA_ANSIBLE_BINARY', '/opt/olympra-ansible/bin/ansible-playbook'),
    'tofu_binary' => env('OLYMPRA_TOFU_BINARY', '/opt/olympra-tofu/bin/tofu'),
    'tofu_directory' => env('OLYMPRA_TOFU_DIRECTORY', '/var/lib/olympra/opentofu'),
    'tofu_provider_directory' => env('OLYMPRA_TOFU_PROVIDER_DIRECTORY', '/opt/olympra-tofu/providers'),
    'ansible_directory' => is_dir(resource_path('ansible')) ? resource_path('ansible') : base_path('../ansible'),
    'ansible_runs_directory' => env('OLYMPRA_ANSIBLE_RUNS_DIRECTORY', '/run/olympra-ansible'),
    'proxmox_ca_directory' => env('OLYMPRA_PROXMOX_CA_DIRECTORY', '/var/lib/olympra/proxmox-ca'), 'branding_directory' => env('OLYMPRA_BRANDING_DIRECTORY', '/var/lib/olympra/branding'),
    'pending_ssh_directory' => env('OLYMPRA_PENDING_SSH_DIRECTORY', '/run/olympra-keys'),
    'hub_ssh_ipv4' => env('OLYMPRA_HUB_SSH_IPV4'),
    'ssh_directory' => env('OLYMPRA_SSH_DIRECTORY', '/var/lib/olympra/.ssh')];
