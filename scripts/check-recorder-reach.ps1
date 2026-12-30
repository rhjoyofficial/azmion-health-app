# check-recorder-reach.ps1: what the recorder can reach (plan-WP-16, "Proof"). It reads what strangers send, so from inside it only the
# call server, its own Valkey and the file store may answer: not the app, not our Valkey, not PostgreSQL, not the internet.
# Needs the services with `docker compose -f infra/local/compose.yaml --profile recorder up -d`. Exit code 0: as it must be.
$ErrorActionPreference = 'Stop'
$compose = Join-Path (Split-Path $PSScriptRoot) 'infra/local/compose.yaml'

function Test-Reach([string]$from, [string]$target, [int]$port) {
    # bash's own /dev/tcp: no tool has to be in the image. A packet that is dropped gives no answer: three seconds are enough.
    docker compose -f $compose --profile recorder exec -T $from timeout 3 bash -c "exec 3<>/dev/tcp/$target/$port" 2>$null | Out-Null
    $LASTEXITCODE -eq 0
}

$bad = 0
foreach ($from in 'recorder', 'recorder-sender') {
    docker compose -f $compose --profile recorder exec -T $from true 2>$null | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "$from does not run: docker compose -f infra/local/compose.yaml --profile recorder up -d" }
    foreach ($one in @(
            @('livekit', 7880, $true), @('livekit-valkey', 6379, $true), @('garage', 3900, $true),
            @('app', 8000, $false), @('valkey', 6379, $false), @('postgres', 5432, $false), @('reverb', 8080, $false),
            @('mailpit', 1025, $false), @('host.docker.internal', 55432, $false), @('1.1.1.1', 443, $false))) {
        $target, $port, $may = $one
        $does = Test-Reach $from $target $port
        if ($does -ne $may) { $bad++ }
        '{0,-16} {1,-22} {2,-6} {3}{4}' -f $from, $target, $port, $(if ($does) { 'answers' } else { 'silent' }), $(if ($does -ne $may) { '   <-- WRONG' } else { '' })
    }
}
if ($bad -gt 0) { Write-Error "$bad wrong"; exit 1 }
'As it must be.'
