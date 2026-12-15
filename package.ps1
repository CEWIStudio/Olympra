param(
    [ValidatePattern('^[a-zA-Z0-9-]+$')]
    [string] $Label,
    [string] $OutputDirectory = (Join-Path $PSScriptRoot 'releases')
)

$ErrorActionPreference = 'Stop'
$taskRoot = [IO.Path]::GetFullPath($PSScriptRoot)
$compose = [IO.File]::ReadAllText((Join-Path $taskRoot 'portal/compose.yaml'))
if ($compose -notmatch '(?m)^\s*image: &portal-image olympra-portal:(\d+\.\d+\.\d+)\s*$') { throw 'Geen geldige portalversie in portal/compose.yaml.' }
$packageName = "Olympra-testinstallatie-$($Matches[1])"
if ($Label) { $packageName += "-$Label" }
$packageName += '.zip'
$outputPath = Join-Path $outputDirectory $packageName
Add-Type -AssemblyName System.IO.Compression

# Explicit source allowlist: no vendor runtimes, .env, databases, prototype or logs.
$included = [Collections.Generic.HashSet[string]]::new([StringComparer]::OrdinalIgnoreCase)
foreach ($relative in @('install.sh','verify.sh','package.ps1','README.md','PLAN.md','AUTHENTIK.md','VERIFICATION.md')) {
    [void]$included.Add((Join-Path $taskRoot $relative))
}
foreach ($relative in @('ansible','ops','samples','portal/app','portal/bootstrap','portal/config','portal/database/migrations','portal/database/factories','portal/database/seeders','portal/resources/views/auth','portal/resources/views/filament','portal/resources/provisioning','portal/resources/opentofu','portal/routes','portal/tests','portal/certificates','portal/public/images')) {
    Get-ChildItem -LiteralPath (Join-Path $taskRoot $relative) -Recurse -File -Force | ForEach-Object {
        if ($_.FullName -notmatch '[\\/]__pycache__[\\/]' -and $_.FullName -notmatch '[\\/]bootstrap[\\/]cache[\\/].*\.php$') {
            [void]$included.Add($_.FullName)
        }
    }
}
foreach ($relative in @('portal/artisan','portal/composer.json','portal/composer.lock','portal/phpunit.xml','portal/Dockerfile','portal/.dockerignore','portal/compose.yaml','portal/public/favicon.svg','portal/public/index.php','portal/public/css/brand.css','portal/public/css/olympra.css','portal/public/js/olympra.js','portal/public/js/orbits.js')) {
    [void]$included.Add((Join-Path $taskRoot $relative))
}
[void]$included.Add((Join-Path $taskRoot 'portal/resources/css/pgadmin-login.css'))
[void]$included.Add((Join-Path $taskRoot 'portal/public/js/status.js'))
foreach ($file in @('portal/resources/js/terminal.js','portal/public/js/terminal.js','portal/public/js/terminal.css','portal/public/js/terminal.LICENSE.txt')) {
    [void]$included.Add((Join-Path $taskRoot $file))
}
[void]$included.Add((Join-Path $taskRoot 'portal/resources/js/status.ts'))
foreach ($file in @('resources/js/code.js','resources/js/build-code.mjs','public/js/code.js','public/js/code.css','public/js/code-worker.js','public/js/code.LICENSE.txt','public/js/code.ThirdPartyNotices.txt')) {
    [void]$included.Add((Join-Path $taskRoot "portal/$file"))
}
[void]$included.Add((Join-Path $taskRoot 'portal/resources/js/package.json'))
[void]$included.Add((Join-Path $taskRoot 'portal/resources/js/package-lock.json'))

foreach ($file in $included) {
    if (-not (Test-Path -LiteralPath $file -PathType Leaf)) { throw "Bestand ontbreekt: $file" }
    if ($file.EndsWith('.sh') -or $file.EndsWith('.py')) {
        $content = [IO.File]::ReadAllText($file).Replace("`r`n", "`n")
        [IO.File]::WriteAllText($file, $content, [Text.UTF8Encoding]::new($false))
    }
}
$manifestLines = foreach ($file in ($included | Sort-Object)) {
    $entryName = $file.Substring($taskRoot.Length + 1).Replace('\', '/')
    $entryHash = (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash.ToLowerInvariant()
    "$entryHash  $entryName"
}
$manifestPath = Join-Path $taskRoot 'MANIFEST.sha256'
[IO.File]::WriteAllText($manifestPath, (($manifestLines -join "`n") + "`n"), [Text.UTF8Encoding]::new($false))
[void]$included.Add($manifestPath)
[void][IO.Directory]::CreateDirectory($outputDirectory)
$stream = [IO.File]::Open($outputPath, [IO.FileMode]::Create)
try {
    $zip = [IO.Compression.ZipArchive]::new($stream, [IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($file in ($included | Sort-Object)) {
            $entryName = $file.Substring($taskRoot.Length + 1).Replace('\', '/')
            if ($entryName.StartsWith('../') -or $entryName -match '(^|/)(\.env([^/]*)?|vendor|node_modules|archive|\.tools)(/|$)' -or $entryName -match '\.sqlite') { throw "Onverwacht pakketbestand: $entryName" }
            $entry = $zip.CreateEntry($entryName, [IO.Compression.CompressionLevel]::Optimal)
            $entryStream = $entry.Open()
            try { $bytes = [IO.File]::ReadAllBytes($file); $entryStream.Write($bytes, 0, $bytes.Length) }
            finally { $entryStream.Dispose() }
        }
    } finally { $zip.Dispose() }
} finally { $stream.Dispose() }
$hash = (Get-FileHash -LiteralPath $outputPath -Algorithm SHA256).Hash.ToLowerInvariant()
[IO.File]::WriteAllText($outputPath + '.sha256', "$hash  $packageName`n", [Text.UTF8Encoding]::new($false))
Write-Output "Pakket: $outputPath"
Write-Output "Bestanden: $($included.Count)"
Write-Output "SHA256: $hash"
