# Every test and code check in one command. Exits non-zero on the first failure.
#   pwsh scripts/check.ps1
#   pwsh scripts/check.ps1 -ServerPath <worktree> -EnvFile <main checkout>/infra/local/.env -TestDatabase dorodi_test_<name>
# Needs the local services running: docker compose -f infra/local/compose.yaml up -d
# PHP checks run inside the `app` container (D-21); JS checks run on this PC with pnpm.
# -ServerPath: a second git worktree. The running `app` container mounts the MAIN checkout, so
# `exec app` would test the wrong code: PHP steps then run in a one-off container of that worktree
# (`run --rm --no-deps`, same project name, shared PostgreSQL and Valkey; never `up`), plan-WP-06 R12.
param(
    [string] $ServerPath = '',
    [string] $EnvFile = '',
    [string] $TestDatabase = 'dorodi_test'
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$compose = Join-Path $root 'infra/local/compose.yaml'
$envFile = if ($EnvFile) { $EnvFile } else { Join-Path $root 'infra/local/.env' }
if ($ServerPath) {
    $root = $ServerPath
}
$server = Join-Path $root 'apps/server'

# Order matters: the page tests need the Vite manifest, so the build runs before the PHP tests.
$steps = @(
    # Format and lint run as two commands capped at 4 threads, not `vp check`: on Windows, vite-plus 1.8.0
    # sometimes crashes on exit at its default 12 threads (exit 5, after printing "pass"; 5 of 50 runs at 12
    # threads, 0 of 110 at 4 or 1; 13 Dec). CI on Linux keeps `pnpm check`.
    @{ Name = 'JS format (Vite+)';           Js = @('check:fmt') }
    @{ Name = 'JS lint (Vite+, type-aware)'; Js = @('check:lint') }
    @{ Name = 'TypeScript types';            Js = @('types:check') }
    @{ Name = 'JS tests (Vite+)';            Js = @('test') }
    # Real Chromium (Playwright): axe with contrast on, keyboard walks, screenshots, page weight (R16).
    # Needs the browser once per PC: pnpm exec playwright install chromium
    @{ Name = 'JS browser tests (Vite+, Chromium)'; Js = @('test:browser') }
    @{ Name = 'Production build';            Js = @('build') }
    @{ Name = 'PHP style (Pint)';            Php = @('./vendor/bin/pint', '--test') }
    @{ Name = 'PHP static analysis (Larastan level 7)'; Php = @('./vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=1G') }
    @{ Name = 'PHP tests (Pest, parallel)';  Php = @('php', 'artisan', 'test', '--parallel') }
)

$failed = @()
foreach ($step in $steps) {
    Write-Host ''
    Write-Host "==> $($step.Name)" -ForegroundColor Cyan
    if ($step.Php) {
        if ($ServerPath) {
            $worktreeCompose = Join-Path $ServerPath 'infra/local/compose.yaml'
            & docker compose -p dorodi -f $worktreeCompose --env-file $envFile run --rm --no-deps -T -e "DB_DATABASE=$TestDatabase" app @($step.Php)
        } else {
            & docker compose -f $compose exec -T app @($step.Php)
        }
    } else {
        Push-Location $server
        try { & pnpm @($step.Js) } finally { Pop-Location }
    }
    if ($LASTEXITCODE -ne 0) {
        Write-Host "FAILED: $($step.Name) (exit $LASTEXITCODE)" -ForegroundColor Red
        $failed += $step.Name
        break
    }
}

Write-Host ''
if ($failed.Count -gt 0) {
    Write-Host "CHECK FAILED: $($failed -join ', ')" -ForegroundColor Red
    exit 1
}
Write-Host 'ALL CHECKS PASSED' -ForegroundColor Green
exit 0
