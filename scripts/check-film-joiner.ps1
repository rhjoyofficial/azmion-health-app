# Looks at the film joiner from inside, then sends real pieces through it and the app (plan-WP-16 decisions 23 and 30 to 32).
#   pwsh -NoProfile -File scripts/check-film-joiner.ps1
#   pwsh -NoProfile -File scripts/check-film-joiner.ps1 -ServerPath <worktree> -EnvFile <main checkout>/infra/local/.env -TestDatabase dorodi_test_<name>
# About 5 minutes. Needs the local services running.
#
# It starts a joiner of its own from infra/local/compose.yaml, with the same limits and with folders of its own, and removes all of it at
# the end. The running joiner and its folders are not touched. Part 1 stands here; part 2 is the test group `joiner` (JoinFilmTest).
param(
    [string] $ServerPath = '',
    [string] $EnvFile = '',
    [string] $TestDatabase = 'dorodi_test',
    # The name of the containers and volumes this run makes.
    [string] $Name = 'film-joiner-check',
    [switch] $OnlyInside
)
$ErrorActionPreference = 'Stop'
if ($TestDatabase -cnotmatch '^dorodi_test(_[a-z0-9_]+)?$') { Write-Host "REFUSED: '$TestDatabase' is not a test database." -ForegroundColor Red; exit 1 }
if ($Name -cnotmatch '^film-joiner-[a-z0-9-]+$') { Write-Host "REFUSED: the name begins with film-joiner-." -ForegroundColor Red; exit 1 }

$root = if ($ServerPath) { (Resolve-Path $ServerPath).Path } else { Split-Path -Parent $PSScriptRoot }
$envPath = if ($EnvFile) { (Resolve-Path $EnvFile).Path } else { Join-Path $root 'infra/local/.env' }
$files = @('-f', (Join-Path $root 'infra/local/compose.yaml'))
$override = Join-Path $root 'infra/local/compose.worktree.yaml'
$appFiles = if (Test-Path $override) { $files + @('-f', $override) } else { $files }
$joiner = "$Name-film-joiner-1"
$image = 'dorodi-film-joiner:7.1.6'
$script:broken = 0

function Test-Inside([string] $what, [string] $command, [string] $expected) {
    $said = (& docker exec $joiner bash -c $command 2>&1 | Out-String).Trim()
    if ($said -cmatch $expected) {
        Write-Host "  ok      $what"
    } else {
        Write-Host "  BROKEN  $what" -ForegroundColor Red
        Write-Host "          expected /$expected/, got: $said"
        $script:broken++
    }
}

$result = 1
try {
    & docker compose -p $Name @files --env-file $envPath up -d --no-deps --build film-joiner
    if ($LASTEXITCODE -ne 0) { throw 'The joiner did not start.' }
    Start-Sleep -Seconds 3

    # ffmpeg's user, as the script starts it.
    $worker = 'setpriv --reuid=1000 --regid=1000 --clear-groups --no-new-privs'
    Write-Host '==> The joiner from inside' -ForegroundColor Cyan
    Test-Inside 'no network but itself' 'ls /sys/class/net; tail -n +2 /proc/net/route | wc -l' '^lo\s+0$'
    Test-Inside 'the script holds three rights: end a process, change the group, change the user' 'grep -E "^Cap(Prm|Eff|Bnd)" /proc/1/status | sort -u -k2 | cut -f2' '^00000000000000e0$'
    Test-Inside 'nobody becomes more than he is' 'grep NoNewPrivs /proc/1/status; find / -xdev -perm /6000 -type f 2>/dev/null | wc -l' 'NoNewPrivs:\s+1\s+0$'
    Test-Inside 'the user of ffmpeg has no right at all' "$worker grep -E '^Cap(Prm|Eff|Amb|Inh)' /proc/self/status | sort -u -k2 | cut -f2" '^0000000000000000$'
    Test-Inside 'the system cannot be written' 'touch /x /usr/x 2>&1 | grep -c "Read-only file system"' '^2$'
    Test-Inside 'the folder `in` cannot be written, not even by the script' 'touch /in/x' 'Read-only file system'
    Test-Inside 'the user of ffmpeg cannot write a sign' "$worker touch /signs/done" 'Permission denied'
    Test-Inside 'nor end the script' "$worker bash -c 'kill -9 1'" 'not permitted'
    Test-Inside 'nothing that lies in `out` can be started' "$worker cp /usr/bin/true /out/true; $worker /out/true" 'Permission denied'
    Test-Inside '`in` and `out` lie in memory' 'stat -f -c %T /in /out | sort -u' '^tmpfs$'
    Test-Inside 'at most 64 processes' 'cat /sys/fs/cgroup/pids.max' '^64$'
    Test-Inside 'at most 2.5 GB of memory, and no swap' 'cat /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory.swap.max' '^2684354560\s+0$'
    Test-Inside 'it says that it has nothing to do' 'find /signs/idle -mmin -1' '^/signs/idle$'

    # An order that is none starts nothing; it comes from outside, as the app writes it.
    & docker run --rm --name "$Name-order" --network none -v "${Name}_joiner_in:/in" --entrypoint bash $image -c 'echo "{\"mark\":\"x; touch /out/x\"}" > /in/order; touch /in/go'
    Test-Inside 'an order in another shape starts nothing' 'sleep 3; ls /out | grep -v "^true$" | wc -l; ls /signs | grep -c "done\|failed"' '^0\s+0$'
    & docker run --rm --name "$Name-order" --network none -v "${Name}_joiner_in:/in" --entrypoint bash $image -c 'unlink /in/go; unlink /in/order'
    if ($script:broken -gt 0) { throw "$($script:broken) of the walls do not stand." }

    if ($OnlyInside) {
        $result = 0
    } else {
        Write-Host '==> The test pieces' -ForegroundColor Cyan
        & docker run --rm --name "$Name-pieces" --network none --memory 2g --cpus 2 -v "${Name}_pieces:/pieces" `
            -v "$(Join-Path $root 'infra/local/film-joiner/test-pieces.sh'):/test-pieces.sh:ro" --entrypoint bash $image /test-pieces.sh /pieces
        if ($LASTEXITCODE -ne 0) { throw 'The test pieces could not be made.' }

        Write-Host '==> Real pieces through the app and the joiner' -ForegroundColor Cyan
        & docker compose -p dorodi @appFiles --env-file $envPath run --rm --no-deps -T `
            -e "DB_DATABASE=$TestDatabase" -e FILM_JOINER_FOLDER=/joiner -e FILM_JOINER_PIECES=/pieces `
            -v "${Name}_joiner_in:/joiner/in" -v "${Name}_joiner_out:/joiner/out" -v "${Name}_joiner_signs:/joiner/signs" -v "${Name}_pieces:/pieces:ro" `
            app php artisan test --compact --group=joiner tests/Feature/Calls/JoinFilmTest.php
        $result = $LASTEXITCODE
    }
} catch {
    Write-Host "FAILED: $_" -ForegroundColor Red
} finally {
    & docker compose -p $Name @files --env-file $envPath rm -sf film-joiner 2>&1 | Out-Null
    & docker volume rm -f "${Name}_joiner_in" "${Name}_joiner_out" "${Name}_joiner_signs" "${Name}_pieces" 2>&1 | Out-Null
}
Write-Host $(if ($result -eq 0) { 'THE FILM JOINER IS AS IT SHOULD BE' } else { 'CHECK FAILED' }) -ForegroundColor $(if ($result -eq 0) { 'Green' } else { 'Red' })
exit $result
