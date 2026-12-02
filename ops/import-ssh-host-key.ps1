param(
    [Parameter(Mandatory, ValueFromPipeline)]
    [string[]] $Path,
    [ValidatePattern('^[a-z_][a-z0-9_-]{0,30}$')]
    [string] $Username,
    [string] $SshDirectory = (Join-Path $env:USERPROFILE '.ssh')
)

begin {
    $ErrorActionPreference = 'Stop'
    $knownHosts = Join-Path $SshDirectory 'known_hosts'
    $sshKeygen = (Get-Command ssh-keygen -CommandType Application).Source
    [void][IO.Directory]::CreateDirectory($SshDirectory)
    if ($Username) {
        $identity = Join-Path $SshDirectory "olympra-$Username-ed25519"
        if (-not (Test-Path -LiteralPath $identity -PathType Leaf)) {
            throw "Sla je persoonlijke sleutel eerst op als $identity"
        }
        $config = Join-Path $SshDirectory 'config'
    }
}

process {
    foreach ($file in $Path) {
        $line = [IO.File]::ReadAllText((Resolve-Path -LiteralPath $file).Path).TrimEnd("`r", "`n")
        if ($line -cnotmatch '^(?<host>(?:\[[0-9.]+\]:[0-9]{1,5}|[0-9.]+)) ssh-ed25519 (?<key>[A-Za-z0-9+/]{68})$') {
            throw "Ongeldige Olympra-hostsleutel in $file"
        }
        $hostName = $Matches.host
        $key = $Matches.key
        $ip = $hostName -replace '^\[|\]:\d+$', ''
        $parsed = $null
        if (-not [Net.IPAddress]::TryParse($ip, [ref] $parsed) -or $parsed.ToString() -cne $ip) {
            throw "Ongeldig IPv4-adres in $file"
        }
        $port = if ($hostName -match ':(\d+)$') { [int] $Matches[1] } else { 22 }
        if ($port -lt 1 -or $port -gt 65535) {
            throw "Ongeldige SSH-poort in $file"
        }
        $blob = [Convert]::FromBase64String($key)
        if ([BitConverter]::ToString($blob, 0, 19) -cne '00-00-00-0B-73-73-68-2D-65-64-32-35-35-31-39-00-00-00-20') {
            throw "Ongeldige Ed25519-sleutel in $file"
        }
        $stream = [IO.File]::Open($knownHosts, [IO.FileMode]::OpenOrCreate, [IO.FileAccess]::ReadWrite, [IO.FileShare]::Read)
        try {
            $snapshot = [IO.Path]::GetTempFileName()
            try {
                $copy = [IO.File]::OpenWrite($snapshot)
                try { $stream.CopyTo($copy) } finally { $copy.Dispose() }
                $existing = & $sshKeygen -F $hostName -f $snapshot
                if ($LASTEXITCODE -notin @(0, 1)) { throw "Kan known_hosts niet controleren." }
            } finally {
                [IO.File]::Delete($snapshot)
            }
            $entries = @($existing | Where-Object { $_ -and -not $_.StartsWith('#') })
            if (@($entries | Where-Object { $_ -cnotmatch ('^\S+ ssh-ed25519 '+[regex]::Escape($key)+'(?:\s|$)') }).Count) {
                throw "Voor $hostName bestaat al een andere hostsleutel of vertrouwensregel."
            }
            if ($entries.Count -eq 0) {
                $prefix = ''
                if ($stream.Length -gt 0) {
                    $stream.Position = $stream.Length - 1
                    if ($stream.ReadByte() -ne 10) { $prefix = "`n" }
                }
                $bytes = [Text.Encoding]::ASCII.GetBytes($prefix+$line+"`n")
                $stream.Write($bytes, 0, $bytes.Length)
                "Hostsleutel geïmporteerd voor $hostName"
            }
        } finally {
            $stream.Dispose()
        }
        if ($Username) {
            $rule = "Match originalhost $ip user $Username"
            $configuration = if ([IO.File]::Exists($config)) { [IO.File]::ReadAllText($config) } else { '' }
            if ($configuration -notmatch ('(?im)^\s*'+[regex]::Escape($rule)+'\s*$')) {
                $identityPath = $identity.Replace('\', '/')
                if ($identityPath -match '["\r\n]') { throw 'Ongeldig pad naar de privésleutel.' }
                $entry = "$rule`n    IdentityFile `"$identityPath`"`n    IdentitiesOnly yes`n    Port $port`n`n"
                [IO.File]::WriteAllText($config, $entry+$configuration, [Text.UTF8Encoding]::new($false))
            }
        }
    }
}
