# Every test and code check in one command. Exits non-zero on the first failure.
#   pwsh scripts/check.ps1
#   pwsh scripts/check.ps1 -ServerPath <worktree> -EnvFile <main checkout>/infra/local/.env -TestDatabase dorodi_test_<name>
# Needs the local services running: docker compose -f infra/local/compose.yaml up -d
# PHP checks run inside the `app` container (D-21); JS checks and the spec yardstick scripts run on this PC.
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
    # The test yardsticks are regenerated from the spec text in memory and must equal the committed json (plan-WP-05 R12).
    @{ Name = 'Spec yardstick spec/02 (columns)';  Py = @('scripts/spec-columns.py', '--check') }
    @{ Name = 'Spec yardstick spec/08 (settings)'; Py = @('scripts/spec-settings.py', '--check') }
    @{ Name = 'Spec yardstick spec/03 (permissions)'; Py = @('scripts/spec-permissions.py', '--check') }
    # The AI service (plan-WP-20): its contract is the one the PHP tests hold, then ruff, mypy and pytest in its own image.
    @{ Name = 'AI service: one contract';    Py = @('scripts/ai-contract.py', '--check') }
    @{ Name = 'Settings of a server: none forgotten'; Py = @('scripts/check-server-env.py') }
    # Known holes in the packages of PHP, JavaScript and Python (plan-WP-26 part 26a). It needs the net; no answer is red, never "clean".
    @{ Name = 'Rules of the audit of our packages'; Py = @('scripts/audit/check-packages-test.py') }
    @{ Name = 'Packages without a known hole'; Py = @('scripts/check-packages.py') }
    @{ Name = 'AI service: Python checks and tests'; Script = 'scripts/check-ai-service.ps1' ; Only = 'Tests' }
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
    # A production install (`composer install --no-dev`) cannot load the sample data classes (plan-WP-05 R23).
    @{ Name = 'Production autoload has no sample data'; Php = @('sh', 'scripts/no-dev-autoload.sh') }
    @{ Name = 'PHP tests (Pest, parallel)';  Php = @('php', 'artisan', 'test', '--parallel') }
    # The public website, served by a container of its own and walked in Chromium (plan-WP-10 decision 42). It uses the
    # build made above and its own database, <TestDatabase>_site. No flag skips it; CI runs the same journeys.
    @{ Name = 'Site journeys (served app, Chromium)'; Script = 'scripts/site-journeys.ps1' }
)

$failed = @()
foreach ($step in $steps) {
    Write-Host ''
    Write-Host "==> $($step.Name)" -ForegroundColor Cyan
    if ($step.Php) {
        if ($ServerPath) {
            $worktreeCompose = Join-Path $ServerPath 'infra/local/compose.yaml'
            # A worktree whose composer packages differ keeps its own vendor volume in a git-ignored
            # override (plan-WP-07 step 0), so it never rewrites the main checkout's vendor.
            $worktreeOverride = Join-Path $ServerPath 'infra/local/compose.worktree.yaml'
            $composeFiles = @('-f', $worktreeCompose)
            if (Test-Path $worktreeOverride) { $composeFiles += @('-f', $worktreeOverride) }
            & docker compose -p dorodi @composeFiles --env-file $envFile run --rm --no-deps -T -e "DB_DATABASE=$TestDatabase" app @($step.Php)
        } else {
            & docker compose -f $compose exec -T app @($step.Php)
        }
    } elseif ($step.Py) {
        Push-Location $root
        try { & python @($step.Py) } finally { Pop-Location }
    } elseif ($step.Only) {
        & (Join-Path $root $step.Script) -Only $step.Only
    } elseif ($step.Script) {
        & (Join-Path $root $step.Script) -ServerPath $root -EnvFile $envFile -TestDatabase $TestDatabase -Built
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
