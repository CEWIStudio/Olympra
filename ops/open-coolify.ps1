param(
    [Parameter(Mandatory)][ValidatePattern('^[a-zA-Z0-9._-]+@[a-zA-Z0-9.-]+$')][string]$Hub,
    [ValidateRange(1024, 65535)][int]$Port = 18080
)
$ErrorActionPreference = 'Stop'
$options = @('-o', 'StrictHostKeyChecking=yes', '-o', 'ExitOnForwardFailure=yes')
$address = ssh @options $Hub 'sudo -n docker inspect coolify --format ''{{(index .NetworkSettings.Networks "olympra-coolify").IPAddress}}'''
if ($LASTEXITCODE -ne 0 -or $address -notmatch '^\d{1,3}(\.\d{1,3}){3}$') {
    throw 'Het interne adres van Coolify kon niet worden vastgesteld.'
}
Write-Host "Open http://127.0.0.1:$Port/login zodra de tunnel actief is. Sluit de tunnel met Ctrl+C."
ssh @options -N -L "127.0.0.1:${Port}:${address}:8080" $Hub
if ($LASTEXITCODE -ne 0) { throw 'De SSH-tunnel is niet beschikbaar.' }
