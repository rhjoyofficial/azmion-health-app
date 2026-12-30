# The tests of the AI service in its own image, then every wall of its container from inside (plan-WP-20 decision 1, threat T39).
#   pwsh -NoProfile -File scripts/check-ai-service.ps1                 both parts, about two minutes
#   pwsh -NoProfile -File scripts/check-ai-service.ps1 -Only Tests     what scripts/check.ps1 runs
# It starts a service of its own from infra/local/compose.yaml, with the same limits, and removes it at the end. The running one is not touched.
param(
    [ValidateSet('All', 'Tests', 'Walls')] [string] $Only = 'All',
    [string] $Name = 'ai-check',
    # Leaves the service running for AiServiceContainerTest, which says how to reach it. Then: -Remove.
    [switch] $Keep,
    [switch] $Remove
)
$ErrorActionPreference = 'Stop'
if ($Name -cnotmatch '^ai-[a-z0-9-]+$') { Write-Host 'REFUSED: the name begins with ai-.' -ForegroundColor Red; exit 1 }
$root = Split-Path -Parent $PSScriptRoot
$service = Join-Path $root 'services/ai'
$compose = Join-Path $root 'infra/local/compose.yaml'
$container = "$Name-ai-1"
$script:broken = 0

# Compose wants a value for every service of the file. This project starts `ai` alone, with the test secrets of phpunit.xml.
$env:DB_PASSWORD = $env:GARAGE_RPC_SECRET = $env:GARAGE_ADMIN_TOKEN = $env:S3_ACCESS_KEY = $env:S3_SECRET_KEY = 'not-used-here'
$env:LIVEKIT_API_KEY = $env:LIVEKIT_API_SECRET = 'not-used-here'
$env:AI_REQUEST_SECRET = 'request-secret-for-the-tests-0123456789'
$env:AI_ANSWER_SECRET = 'answer-secret-for-the-tests-01234567890'
$noFile = @('-p', $Name, '-f', $compose, '--env-file', (Join-Path $root 'infra/local/.env.example'))

function Test-Inside([string] $what, [string] $python, [string] $expected) {
    $said = ($python | & docker exec -i $container python - 2>&1 | Out-String).Trim()
    if ($said -cmatch $expected) {
        Write-Host "  ok      $what"
    } else {
        Write-Host "  BROKEN  $what" -ForegroundColor Red
        Write-Host "          expected /$expected/, got: $said"
        $script:broken++
    }
}
function Remove-Mine {
    & docker compose @noFile down --remove-orphans 2>&1 | Out-Null
}

if ($Remove) { Remove-Mine; exit 0 }
$result = 1
try {
    if ($Only -ne 'Walls') {
        Write-Host '==> Python: ruff, mypy, pytest' -ForegroundColor Cyan
        & docker build -q --target test -t dorodi-ai:test $service
        if ($LASTEXITCODE -ne 0) { throw 'The test image was not built.' }
        & docker run --rm --network none dorodi-ai:test
        if ($LASTEXITCODE -ne 0) { throw 'A check or a test of the service is red.' }
    }
    if ($Only -ne 'Tests') {
        & docker compose @noFile up -d --no-deps --build --wait ai
        if ($LASTEXITCODE -ne 0) { throw 'The service did not start.' }
        Write-Host '==> The service from inside' -ForegroundColor Cyan
        # A name that is found or a door that opens would print OPEN. The addresses are those of the world, of this PC and of our services.
        Test-Inside 'no way out: not the world, not this PC, none of our services' @'
import socket
tried = [("1.1.1.1", 443), ("8.8.8.8", 53), ("api.openai.com", 443), ("api.anthropic.com", 443), ("pypi.org", 443), ("host.docker.internal", 55432),
         ("postgres", 5432), ("valkey", 6379), ("garage", 3900), ("livekit", 7880), ("mailpit", 1025), ("app", 8000), ("pdf", 3000)]
for host, port in tried:
    try:
        socket.create_connection((host, port), timeout=2).close()
        print("OPEN", host, port)
    except OSError:
        pass
print("shut", len(tried))
'@ '^shut 13$'
        Test-Inside 'one network and no way to another' 'print(len([l for l in open("/proc/net/route")][1:]), [l.split()[1] for l in open("/proc/net/route")][1:].count("00000000"))' '^1 0$'
        Test-Inside 'it is a user without a right' @'
import os
print(os.getuid(), *sorted({line.split()[1] for line in open("/proc/1/status") if line.startswith(("CapPrm", "CapEff", "CapBnd", "CapAmb"))}))
'@ '^10001 0000000000000000$'
        Test-Inside 'nobody becomes more than he is' 'print([l.split()[1] for l in open("/proc/1/status") if l.startswith("NoNewPrivs")])' "^\['1'\]$"
        Test-Inside 'nothing can be written, so no sound ever lies on a disk' @'
for folder in ("/srv", "/tmp", "/var/tmp", "/home", "/"):
    try:
        open(f"{folder}/x", "w").close()
        print("WRITTEN", folder)
    except OSError:
        pass
print("nowhere")
'@ '^nowhere$'
        Test-Inside 'its surroundings hold two secrets and none of ours' @'
print(*sorted(line.split("=")[0] for line in open("/proc/1/environ").read().split("\0") if any(word in line.split("=")[0] for word in ("SECRET", "KEY", "PASSWORD", "TOKEN", "DB_", "AWS", "REDIS"))))
'@ '^AI_ANSWER_SECRET AI_REQUEST_SECRET$'
        Test-Inside 'the practice AI in a bad mood is not in this image, nor pip, nor a test' @'
import importlib.util
print([name for name in ("testing.moody", "tests", "pip", "pytest", "httpx") if importlib.util.find_spec(name.split(".")[0])])
'@ '^\[\]$'
        Test-Inside 'memory, processor and processes end somewhere' 'print(*[open(f"/sys/fs/cgroup/{n}").read().strip() for n in ("memory.max", "memory.swap.max", "cpu.max", "pids.max")])' '^536870912 0 100000 100000 64$'
        $ports = (& docker port $container | Out-String).Trim()
        if ($ports -eq '') { Write-Host '  ok      no door to this PC' } else { Write-Host "  BROKEN  a door to this PC: $ports" -ForegroundColor Red; $script:broken++ }
        if ($script:broken -gt 0) { throw "$($script:broken) of the walls do not stand." }
    }
    $result = 0
} catch {
    Write-Host "FAILED: $_" -ForegroundColor Red
} finally {
    if ($Only -ne 'Tests' -and -not $Keep) { Remove-Mine }
}
Write-Host $(if ($result -eq 0) { 'THE AI SERVICE IS AS IT SHOULD BE' } else { 'CHECK FAILED' }) -ForegroundColor $(if ($result -eq 0) { 'Green' } else { 'Red' })
exit $result
