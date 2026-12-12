# One-time local setup. Safe to run again: it never overwrites an existing .env.
#   pwsh scripts/setup-local.ps1
# 1. infra/local/.env      from infra/local/.env.example, with fresh random local secrets
# 2. apps/server/.env      from apps/server/.env.example, with the same DB / S3 / LiveKit values
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot

function New-Hex([int]$bytes) {
    $b = [byte[]]::new($bytes)
    [Security.Cryptography.RandomNumberGenerator]::Fill($b)
    -join ($b | ForEach-Object { $_.ToString('x2') })
}

function Read-EnvFile([string]$path) {
    $map = [ordered]@{}
    foreach ($line in Get-Content $path) {
        if ($line -match '^\s*([A-Z0-9_]+)=(.*)$') { $map[$Matches[1]] = $Matches[2] }
    }
    $map
}

# 1. infra/local/.env
$infraExample = Join-Path $root 'infra/local/.env.example'
$infraEnv = Join-Path $root 'infra/local/.env'
if (Test-Path $infraEnv) {
    Write-Host 'infra/local/.env exists, kept as is.'
} else {
    $text = Get-Content $infraExample -Raw
    $text = $text -replace '__random_garage_key__', ('GK' + (New-Hex 16))
    $text = [regex]::Replace($text, '__random_hex32__', { param($m) New-Hex 32 })
    $text = [regex]::Replace($text, '__random__', { param($m) New-Hex 24 })
    [IO.File]::WriteAllText($infraEnv, $text)
    Write-Host 'infra/local/.env written with fresh local secrets.'
}

# 2. apps/server/.env (only once the Laravel app exists)
$serverExample = Join-Path $root 'apps/server/.env.example'
$serverEnv = Join-Path $root 'apps/server/.env'
if (-not (Test-Path $serverExample)) {
    Write-Host 'apps/server not created yet, server .env skipped.'
} elseif (Test-Path $serverEnv) {
    Write-Host 'apps/server/.env exists, kept as is.'
} else {
    $infra = Read-EnvFile $infraEnv
    $values = @{
        DB_DATABASE        = $infra.DB_DATABASE
        DB_USERNAME        = $infra.DB_USERNAME
        DB_PASSWORD        = $infra.DB_PASSWORD
        AWS_ACCESS_KEY_ID  = $infra.S3_ACCESS_KEY
        AWS_SECRET_ACCESS_KEY = $infra.S3_SECRET_KEY
        AWS_BUCKET         = $infra.S3_BUCKET
        LIVEKIT_API_KEY    = $infra.LIVEKIT_API_KEY
        LIVEKIT_API_SECRET = $infra.LIVEKIT_API_SECRET
        REVERB_APP_KEY     = (New-Hex 10)
        REVERB_APP_SECRET  = (New-Hex 20)
        HEALTH_TOKEN       = (New-Hex 32)
        AUDIT_HMAC_KEY     = (New-Hex 32)
    }
    $lines = foreach ($line in Get-Content $serverExample) {
        if ($line -match '^([A-Z0-9_]+)=' -and $values.ContainsKey($Matches[1])) {
            '{0}={1}' -f $Matches[1], $values[$Matches[1]]
        } else { $line }
    }
    [IO.File]::WriteAllText($serverEnv, (($lines -join "`n") + "`n"))
    Write-Host 'apps/server/.env written. Next: docker compose -f infra/local/compose.yaml run --rm app php artisan key:generate'
}
