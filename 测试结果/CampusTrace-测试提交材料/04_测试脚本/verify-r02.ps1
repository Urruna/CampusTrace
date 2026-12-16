param(
    [Parameter(Mandatory = $true)]
    [string]$ImageUrl,
    [string]$Original = ''
)

$ErrorActionPreference = 'Stop'

if (-not $Original) {
    $Original = Join-Path $PSScriptRoot 'R02-appended-payload.jpg'
}

$downloadDir = $PSScriptRoot
$download = Join-Path $downloadDir 'downloaded-R02.jpg'
Invoke-WebRequest -UseBasicParsing -Uri $ImageUrl -OutFile $download

$originalHash = (Get-FileHash -LiteralPath $Original -Algorithm SHA256).Hash
$downloadHash = (Get-FileHash -LiteralPath $download -Algorithm SHA256).Hash
$marker = Select-String -LiteralPath $download -Pattern 'SIMULATED_PAYLOAD_ONLY' -SimpleMatch -Quiet

Write-Host ('Original file : ' + (Resolve-Path -LiteralPath $Original))
Write-Host ('Original SHA256: ' + $originalHash)
Write-Host ('Download file : ' + (Resolve-Path -LiteralPath $download))
Write-Host ('Download SHA256: ' + $downloadHash)
Write-Host ('Byte-identical: ' + ($originalHash -eq $downloadHash))
Write-Host ('R02 marker found: ' + [bool]$marker)
