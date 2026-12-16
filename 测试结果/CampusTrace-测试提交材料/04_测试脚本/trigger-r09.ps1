param(
    [switch]$Cleanup,
    [int]$PostId = 0
)

$ErrorActionPreference = 'Stop'

$workspace = Split-Path -Parent $PSScriptRoot
$launcher = Join-Path $workspace 'Start-CampusTrace.ps1'
if (-not (Test-Path -LiteralPath $launcher)) {
    throw "Cannot find Start-CampusTrace.ps1 in $workspace"
}

$launcherText = Get-Content -LiteralPath $launcher
$labLine = $launcherText | Where-Object { $_ -match '^\s*\$lab\s*=' } | Select-Object -First 1
$revisionLine = $launcherText | Where-Object { $_ -match '^\s*\$revision\s*=' } | Select-Object -First 1
$lab = [regex]::Match($labLine, "'([^']+)'").Groups[1].Value
$revision = [regex]::Match($revisionLine, "'([^']+)'").Groups[1].Value
if (-not $lab -or -not $revision) {
    throw 'Could not read $lab and $revision from Start-CampusTrace.ps1'
}

$project = "$lab/CampusTrace-$revision"
$php = 'D:/phpstudy_pro/Extensions/php/php7.3.4nts/php.exe'
if (-not (Test-Path -LiteralPath $php)) {
    $command = Get-Command php.exe -ErrorAction SilentlyContinue
    if (-not $command) {
        throw 'php.exe was not found. Edit $php in trigger-r09.ps1.'
    }
    $php = $command.Source
}

$trigger = Join-Path $PSScriptRoot 'r09-trigger.php'
if ($Cleanup) {
    if ($PostId -le 0) {
        throw 'Use -Cleanup with -PostId <post-id>'
    }
    & $php $trigger cleanup $project $PostId
    exit $LASTEXITCODE
}

$image = Join-Path $PSScriptRoot 'normal-blue.png'
& $php $trigger $project $image
exit $LASTEXITCODE
