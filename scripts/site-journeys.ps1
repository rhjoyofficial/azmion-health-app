# Serves the app of one checkout and walks the public website in a real browser (plan-WP-10 decision 42, part S).
# scripts/check.ps1 runs it as its last step. Alone (it then builds the pages first):
#   pwsh -NoProfile -File scripts/site-journeys.ps1 -ServerPath <worktree> -EnvFile <main checkout>/infra/local/.env -TestDatabase dorodi_test_<name>
# The journeys: apps/server/tests/site/site-journeys.mjs. The same in CI: scripts/ci-site-journeys.sh.
#
# It starts ONE container of its own and always removes it: after a pass, a failure and Ctrl+C in `finally`; and when
# this script is killed outright, because the container lives only while this script holds its input open.
# It touches no other container, no port in use and no database but <TestDatabase>_site, which it empties and fills.
param(
    [string] $ServerPath = '',
    [string] $EnvFile = '',
    [string] $TestDatabase = 'dorodi_test',
    # 0 = the first free port from 58010 to 58019. A port asked for by number is used or refused, never replaced.
    [int] $Port = 0,
    # The gate says so: its own build step has just made the pages.
    [switch] $Built
)
$ErrorActionPreference = 'Stop'

function Stop-Refused([string] $why) {
    Write-Host "REFUSED: $why" -ForegroundColor Red
    exit 1
}

function Test-PortFree([int] $number) {
    # Any listener counts, on any address: a port of another program is never shared.
    $listeners = [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    if ($listeners | Where-Object Port -EQ $number) { return $false }
    # Windows also keeps ranges of ports for itself (Hyper-V): those have no listener and still refuse one.
    $probe = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $number)
    try { $probe.Start(); $true } catch { $false } finally { $probe.Stop() }
}

function Test-Up([string] $origin) {
    try { (Invoke-WebRequest "$origin/up" -TimeoutSec 10 -NoProxy).StatusCode -eq 200 } catch { $false }
}

$root = if ($ServerPath) { (Resolve-Path $ServerPath).Path } else { Split-Path -Parent $PSScriptRoot }
$server = Join-Path $root 'apps/server'
$envPath = if ($EnvFile) { (Resolve-Path $EnvFile).Path } else { Join-Path $root 'infra/local/.env' }

# migrate:fresh empties the database it gets, so only a test database may be named here.
if ($TestDatabase -cnotmatch '^dorodi_test(_[a-z0-9_]+)?$') { Stop-Refused "'$TestDatabase' is not a test database (dorodi_test or dorodi_test_<name>)." }
# A cached config ignores the environment below, the database name included.
if (Test-Path (Join-Path $server 'bootstrap/cache/config.php')) { Stop-Refused 'apps/server/bootstrap/cache/config.php exists: run `php artisan config:clear` first.' }
# With public/hot the pages ask a Vite dev server for their scripts instead of the build under test.
if (Test-Path (Join-Path $server 'public/hot')) { Stop-Refused 'apps/server/public/hot exists: stop `pnpm dev`, or delete the file when it is not running.' }

$candidates = if ($Port) { @($Port) } else { 58010..58019 }
$freePort = $candidates | Where-Object { Test-PortFree $_ } | Select-Object -First 1
if (-not $freePort) { Stop-Refused "port $($candidates -join ', ') is in use by another program, which is left alone. Choose a free one with -Port." }
$origin = "http://127.0.0.1:$freePort"

if (-not $Built) {
    Push-Location $server
    try { & pnpm build } finally { Pop-Location }
    if ($LASTEXITCODE -ne 0) { Stop-Refused "the production build failed (exit $LASTEXITCODE)." }
}
if (-not (Test-Path (Join-Path $server 'public/build/manifest.json'))) { Stop-Refused 'there is no build in apps/server/public/build.' }

# What differs from the checkout's own .env. Cache, sessions, files and logs live inside the container and go with it,
# and jobs run at once: nothing reaches the Valkey, the queue worker or the mailbox of the running app.
# APP_DEBUG=false: with debug on, the framework's error page hides the site's own 404 and 429 pages.
$settings = @(
    'APP_ENV=local', 'APP_DEBUG=false', "APP_URL=$origin", "DB_DATABASE=${TestDatabase}_site"
    'LARAVEL_STORAGE_PATH=/tmp/site', 'CACHE_STORE=file', 'SESSION_DRIVER=file', 'LOG_CHANNEL=stderr'
    'QUEUE_CONNECTION=sync', 'BROADCAST_CONNECTION=null', 'MAIL_MAILER=array', 'PHP_CLI_SERVER_WORKERS=4'
) + ('vault', 'clinical-docs', 'recordings', 'replay-cache', 'staging', 'exports', 'public-media', 'backups', 'health-videos', 'intake' |
    ForEach-Object { "FILES_BUCKET_$($_.ToUpper().Replace('-', '_'))=dorodi-test-$_" })

# PHP's own server with the framework's router file, in the background; then wait on the input. When this script ends,
# however it ends, the input closes, `cat` returns and the container is gone. 30 minutes is the most it can live.
$serve = @(
    'mkdir -p /tmp/site/framework/cache/data /tmp/site/framework/sessions /tmp/site/framework/views /tmp/site/logs storage/site-journeys'
    'cd public'
    'php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > ../storage/site-journeys/server.log 2>&1 &'
    'timeout 1800 cat > /dev/null'
) -join "`n"

$name = "dorodi-site-journeys-$PID-$(Get-Date -Format 'HHmmss')"
$start = [Diagnostics.ProcessStartInfo]::new('docker')
$start.RedirectStandardInput = $true
$start.WorkingDirectory = $root
$override = Join-Path $root 'infra/local/compose.worktree.yaml'
$composeFiles = @('-f', (Join-Path $root 'infra/local/compose.yaml'))
if (Test-Path $override) { $composeFiles += @('-f', $override) }
$arguments = @('compose', '-p', 'dorodi') + $composeFiles + @('--env-file', $envPath, 'run', '--name', $name, '--rm', '--no-deps', '-T', '-p', "127.0.0.1:${freePort}:8000")
foreach ($setting in $settings) { $arguments += @('-e', $setting) }
foreach ($argument in $arguments + @('app', 'sh', '-c', $serve)) { $start.ArgumentList.Add($argument) }

$code = 1
$holder = $null
$clock = [Diagnostics.Stopwatch]::StartNew()
try {
    Write-Host "Serving $root on $origin (container $name, database ${TestDatabase}_site)"
    $holder = [Diagnostics.Process]::Start($start)

    while (-not (Test-Up $origin)) {
        if ($holder.HasExited) { throw "the container did not start (exit $($holder.ExitCode))." }
        if ($clock.Elapsed.TotalSeconds -gt 60) { throw 'the server did not answer /up within 60 seconds: see apps/server/storage/site-journeys/server.log.' }
        Start-Sleep -Milliseconds 500
    }
    Write-Host ('/up answers after {0:n0} s' -f $clock.Elapsed.TotalSeconds)

    foreach ($artisan in @(@('migrate:fresh', '--seed'), @('sample:seed'))) {
        # Over 200 lines of migrations: shown only when one fails.
        $said = & docker exec $name php artisan @artisan --no-interaction 2>&1
        if ($LASTEXITCODE -ne 0) { $said | Out-Host; throw "php artisan $artisan failed (exit $LASTEXITCODE)." }
    }
    $said = & docker exec $name php tests/site/test-clip.php 2>&1
    if ($LASTEXITCODE -ne 0) { $said | Out-Host; throw "the test clip was not stored (exit $LASTEXITCODE)." }
    Write-Host ('Database filled after {0:n0} s' -f $clock.Elapsed.TotalSeconds)

    $env:SITE_ORIGIN = $origin
    # Here 3,000 ms (NFR-03) is hard, whatever the shell of the caller holds; only ci.yml says `warn`.
    $env:SITE_READY_RULE = 'fail'
    Push-Location $server
    try { & pnpm test:site } finally { Pop-Location }
    $code = $LASTEXITCODE
} catch {
    Write-Host "FAILED: $_" -ForegroundColor Red
} finally {
    Remove-Item Env:SITE_ORIGIN, Env:SITE_READY_RULE -ErrorAction SilentlyContinue
    if ($holder) {
        $holder.StandardInput.Close()
        # Gone twice in a row: a container that was still being created when the stop came is caught too.
        $gone = 0
        for ($try = 0; $try -lt 20 -and $gone -lt 2; $try++) {
            if (& docker ps -aq --filter "name=^$name$") { & docker rm -f $name 2>&1 | Out-Null; $gone = 0 } else { $gone++ }
            Start-Sleep -Milliseconds 500
        }
        if (-not $holder.WaitForExit(10000)) { $holder.Kill() }
        if ($gone -lt 2) { $code = 1; Write-Host "FAILED: the container $name is still there: docker rm -f $name" -ForegroundColor Red }
        else { Write-Host ('Container {0} is gone, {1:n0} s in all' -f $name, $clock.Elapsed.TotalSeconds) }
    }
}
exit $code
