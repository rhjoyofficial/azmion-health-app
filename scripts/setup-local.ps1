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

# The PIN rules of apps/server/app/Modules/Foundation/Support/PinPolicy.php, kept in step with it: six digits, not one
# digit repeated, not a run up or down, not on the common-PIN list.
$CommonPins = @('123456','654321','111111','000000','123123','666666','121212','112233','789456','159753','888888',
    '520520','147258','123321','222222','131313','777777','696969','456789','102030')
function Test-PinAccepted([string]$pin) {
    if ($pin -notmatch '^[0-9]{6}$') { return $false }
    if ($pin -match '^(\d)\1{5}$') { return $false }
    $up = $true; $down = $true
    for ($i = 1; $i -lt 6; $i++) {
        $step = [int][string]$pin[$i] - [int][string]$pin[$i - 1]
        if ($step -ne 1) { $up = $false }
        if ($step -ne -1) { $down = $false }
    }
    if ($up -or $down) { return $false }
    return -not ($CommonPins -contains $pin)
}

# Six random digits the PIN rules accept (the sample login PIN, plan-WP-05 decision 24, plan-WP-07 R27): re-drawn
# until accepted.
function New-Pin {
    do {
        $pin = [Security.Cryptography.RandomNumberGenerator]::GetInt32(0, 1000000).ToString('D6')
    } until (Test-PinAccepted $pin)
    $pin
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
    # Kept as is, except for secrets that came later (never printed): Garage's page of numbers (plan-WP-23), the AI
    # service (plan-WP-20), the recorder's own key for the store (plan-WP-16 decision 27).
    $existing = Read-EnvFile $infraEnv
    $late = [ordered]@{ GARAGE_METRICS_TOKEN = 24; AI_REQUEST_SECRET = 32; AI_ANSWER_SECRET = 32; RECORDER_S3_KEY = 16; RECORDER_S3_SECRET = 32 }
    $lines = [Collections.Generic.List[string]](Get-Content $infraEnv)
    $added = @()
    foreach ($name in $late.Keys) {
        # A setup of 30 or 31 December gave the recorder the id of the first key.
        if ($existing[$name] -and -not ($name -eq 'RECORDER_S3_KEY' -and $existing[$name] -eq $existing['S3_ACCESS_KEY'])) { continue }
        $at = $lines.FindIndex([Predicate[string]] { param($l) $l -match "^$name=" })
        # Garage takes a key only in its own shape.
        $line = "$name=" + $(if ($name -eq 'RECORDER_S3_KEY') { 'GK' } else { '' }) + (New-Hex $late[$name])
        if ($at -ge 0) { $lines[$at] = $line } else { $lines.Add($line) }
        $added += $name
    }
    if ($added.Count -gt 0) {
        [IO.File]::WriteAllText($infraEnv, (($lines -join "`n") + "`n"))
        Write-Host "infra/local/.env exists, kept; added: $($added -join ', '). Next: docker compose -f infra/local/compose.yaml up -d --build garage ai"
    } else {
        Write-Host 'infra/local/.env exists, kept as is.'
    }
} else {
    $text = Get-Content $infraExample -Raw
    # A new one for each place: with one id for two keys the store refuses the recorder.
    $text = [regex]::Replace($text, '__random_garage_key__', { param($m) 'GK' + (New-Hex 16) })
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
    # Kept as is, except that a secret added by a later work package is appended when missing (never printed).
    $existing = Read-EnvFile $serverEnv
    $added = @()
    $late = [ordered]@{ SAMPLE_LOGIN_PIN = (New-Pin); PIN_PEPPER_KEY = (New-Hex 32); GARAGE_METRICS_TOKEN = (Read-EnvFile $infraEnv).GARAGE_METRICS_TOKEN
        AI_REQUEST_SECRET = (Read-EnvFile $infraEnv).AI_REQUEST_SECRET; AI_ANSWER_SECRET = (Read-EnvFile $infraEnv).AI_ANSWER_SECRET }
    $lines = [Collections.Generic.List[string]](Get-Content $serverEnv)
    foreach ($name in $late.Keys) {
        if ($existing[$name]) { continue }
        # An empty `NAME=` line (copied from .env.example) is filled in place: the first definition wins in Laravel.
        $at = $lines.FindIndex([Predicate[string]] { param($l) $l -match "^$name=" })
        if ($at -ge 0) { $lines[$at] = '{0}={1}' -f $name, $late[$name] } else { $lines.Add(('{0}={1}' -f $name, $late[$name])) }
        $added += $name
    }
    if ($added.Count -gt 0) { [IO.File]::WriteAllText($serverEnv, (($lines -join "`n") + "`n")) }
    if ($added.Count -gt 0) {
        Write-Host "apps/server/.env exists, kept; added: $($added -join ', ')."
    } else {
        Write-Host 'apps/server/.env exists, kept as is.'
    }
} else {
    $infra = Read-EnvFile $infraEnv
    $values = @{
        DB_DATABASE        = $infra.DB_DATABASE
        DB_USERNAME        = $infra.DB_USERNAME
        DB_PASSWORD        = $infra.DB_PASSWORD
        AWS_ACCESS_KEY_ID  = $infra.S3_ACCESS_KEY
        AWS_SECRET_ACCESS_KEY = $infra.S3_SECRET_KEY
        AWS_BUCKET         = $infra.S3_BUCKET
        GARAGE_METRICS_TOKEN = $infra.GARAGE_METRICS_TOKEN
        LIVEKIT_API_KEY    = $infra.LIVEKIT_API_KEY
        LIVEKIT_API_SECRET = $infra.LIVEKIT_API_SECRET
        AI_REQUEST_SECRET  = $infra.AI_REQUEST_SECRET
        AI_ANSWER_SECRET   = $infra.AI_ANSWER_SECRET
        REVERB_APP_KEY     = (New-Hex 10)
        REVERB_APP_SECRET  = (New-Hex 20)
        HEALTH_TOKEN       = (New-Hex 32)
        AUDIT_HMAC_KEY     = (New-Hex 32)
        BLIND_INDEX_KEY    = (New-Hex 32)
        SAMPLE_LOGIN_PIN   = (New-Pin)
        PIN_PEPPER_KEY     = (New-Hex 32)
    }
    $lines = foreach ($line in Get-Content $serverExample) {
        if ($line -match '^([A-Z0-9_]+)=' -and $values.ContainsKey($Matches[1])) {
            '{0}={1}' -f $Matches[1], $values[$Matches[1]]
        } else { $line }
    }
    [IO.File]::WriteAllText($serverEnv, (($lines -join "`n") + "`n"))
    Write-Host 'apps/server/.env written. Next: docker compose -f infra/local/compose.yaml run --rm app php artisan key:generate'
}

# 3. Garage buckets for FileStore (config/core.php files.buckets): dorodi-<bucket> for dev and
#    dorodi-test-<bucket> for tests (phpunit.xml), each readable and writable by the default key.
#    Starts garage if needed. Creates only missing buckets; granting the key again changes nothing.
$compose = Join-Path $root 'infra/local/compose.yaml'
$keyId = (Read-EnvFile $infraEnv).S3_ACCESS_KEY
docker compose -f $compose up -d --wait garage 2>$null
if ($LASTEXITCODE -ne 0) { throw 'garage did not start: see docker compose -f infra/local/compose.yaml logs garage' }

$existing = (docker compose -f $compose exec -T garage /garage bucket list 2>$null) -join "`n"
if ($LASTEXITCODE -ne 0) { throw 'garage bucket list failed' }
foreach ($prefix in 'dorodi-', 'dorodi-test-') {
    foreach ($bucket in 'vault', 'clinical-docs', 'recordings', 'replay-cache', 'staging', 'exports', 'public-media', 'backups', 'health-videos', 'intake') {
        $name = $prefix + $bucket
        if ($existing -notmatch "(?m)\s$([regex]::Escape($name))(\s|$)") {
            docker compose -f $compose exec -T garage /garage bucket create $name 2>$null | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "garage bucket create $name failed" }
            Write-Host "bucket $name created."
        }
        docker compose -f $compose exec -T garage /garage bucket allow --read --write --owner $name --key $keyId 2>$null | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "garage bucket allow $name failed" }
    }
}
Write-Host 'Garage buckets ready (10 dev + 10 test).'

# 4. The recorder's own key: it can write into `intake` and read nothing, so a stolen one shows no recording.
$recorder = Read-EnvFile $infraEnv
docker compose -f $compose exec -T garage /garage key info $recorder.RECORDER_S3_KEY 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) {
    docker compose -f $compose exec -T garage /garage key import --yes -n recorder $recorder.RECORDER_S3_KEY $recorder.RECORDER_S3_SECRET 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'garage key import (recorder) failed' }
}
docker compose -f $compose exec -T garage /garage bucket allow --write dorodi-intake --key $recorder.RECORDER_S3_KEY 2>$null | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'garage bucket allow dorodi-intake (recorder) failed' }
Write-Host 'The recorder can write into dorodi-intake.'
