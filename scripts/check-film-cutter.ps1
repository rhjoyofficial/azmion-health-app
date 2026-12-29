# Looks at the film cutter from inside, then sends real films through it and the app (plan-WP-23 decisions 5 to 9).
#   pwsh -NoProfile -File scripts/check-film-cutter.ps1
#   pwsh -NoProfile -File scripts/check-film-cutter.ps1 -ServerPath <worktree> -EnvFile <main checkout>/infra/local/.env -TestDatabase dorodi_test_<name>
# About 15 minutes; the test films alone take 5 the first time (-KeepFilms keeps them for the next run). Needs the local services running.
#
# It starts a cutter of its own from infra/local/compose.yaml, with the same limits and with folders of its own, and removes all of it at
# the end. The running cutter and its folders are not touched. Part 1 stands here; part 2 is the test group `cutter` (FilmCutterTest,
# FilmMetadataTest).
param(
    [string] $ServerPath = '',
    [string] $EnvFile = '',
    [string] $TestDatabase = 'dorodi_test',
    # The name of the containers and volumes this run makes.
    [string] $Name = 'film-cutter-check',
    [switch] $KeepFilms,
    [switch] $OnlyInside
)
$ErrorActionPreference = 'Stop'
if ($TestDatabase -cnotmatch '^dorodi_test(_[a-z0-9_]+)?$') { Write-Host "REFUSED: '$TestDatabase' is not a test database." -ForegroundColor Red; exit 1 }
if ($Name -cnotmatch '^film-cutter-[a-z0-9-]+$') { Write-Host "REFUSED: the name begins with film-cutter-." -ForegroundColor Red; exit 1 }

$root = if ($ServerPath) { (Resolve-Path $ServerPath).Path } else { Split-Path -Parent $PSScriptRoot }
$envPath = if ($EnvFile) { (Resolve-Path $EnvFile).Path } else { Join-Path $root 'infra/local/.env' }
$files = @('-f', (Join-Path $root 'infra/local/compose.yaml'))
$override = Join-Path $root 'infra/local/compose.worktree.yaml'
$appFiles = if (Test-Path $override) { $files + @('-f', $override) } else { $files }
$cutter = "$Name-film-cutter-1"
$image = 'dorodi-film-cutter:7.1.6'
$script:broken = 0

function Test-Inside([string] $what, [string] $command, [string] $expected) {
    $said = (& docker exec $cutter bash -c $command 2>&1 | Out-String).Trim()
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
    & docker compose -p $Name @files --env-file $envPath up -d --no-deps --build film-cutter
    if ($LASTEXITCODE -ne 0) { throw 'The cutter did not start.' }
    Start-Sleep -Seconds 3

    # ffmpeg's user, as the script starts it.
    $worker = 'setpriv --reuid=1000 --regid=1000 --clear-groups --no-new-privs'
    Write-Host '==> The cutter from inside' -ForegroundColor Cyan
    Test-Inside 'no network but itself' 'ls /sys/class/net; tail -n +2 /proc/net/route | wc -l' '^lo\s+0$'
    Test-Inside 'the script holds three rights: end a process, change the group, change the user' 'grep -E "^Cap(Prm|Eff|Bnd)" /proc/1/status | sort -u -k2 | cut -f2' '^00000000000000e0$'
    Test-Inside 'nobody becomes more than he is' 'grep NoNewPrivs /proc/1/status; find / -xdev -perm /6000 -type f 2>/dev/null | wc -l' 'NoNewPrivs:\s+1\s+0$'
    Test-Inside 'the user of ffmpeg has no right at all' "$worker grep -E '^Cap(Prm|Eff|Amb|Inh)' /proc/self/status | sort -u -k2 | cut -f2" '^0000000000000000$'
    Test-Inside 'no password and no address in its surroundings' 'tr "\0" "\n" < /proc/1/environ | cut -d= -f1 | sort | tr "\n" " "' '^(HOME|HOSTNAME|PATH|PWD|SHLVL|_| )+$'
    Test-Inside 'the system cannot be written' 'touch /x /usr/x /tmp/x 2>&1 | grep -c "Read-only file system"' '^3$'
    Test-Inside 'the folder `in` cannot be written, not even by the script' 'touch /in/x' 'Read-only file system'
    Test-Inside 'the user of ffmpeg cannot write a sign' "$worker touch /signs/done" 'Permission denied'
    Test-Inside 'nor take one away' "$worker rm -f /signs/idle" 'Permission denied'
    Test-Inside 'nor end the script' "$worker bash -c 'kill -9 1'" 'not permitted'
    Test-Inside 'nothing that lies in `out` can be started' 'cp /usr/bin/true /out/true 2>/dev/null; true' '^$'
    Test-Inside '... tried by the user of ffmpeg' "$worker cp /usr/bin/true /out/true; $worker /out/true; $worker rm -f /out/true" 'Permission denied'
    Test-Inside '`out` ends at 1 GB' "$worker dd if=/dev/zero of=/out/big bs=1M count=1100 2>&1 | grep -c 'No space left'; du -m /out/big | cut -f1; $worker rm /out/big" '^1\s+10[012]\d$'
    Test-Inside '`out` ends at its number of names' "$worker bash -c 'i=0; while : 2>/dev/null > /out/n`$i; do i=`$((i+1)); [ `$i -lt 3000 ] || break; done; echo `$i; rm -f /out/n*'" '^11\d\d$'
    Test-Inside 'at most 64 processes' 'cat /sys/fs/cgroup/pids.max' '^64$'
    Test-Inside 'at most 2.5 GB of memory, and no swap' 'cat /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory.swap.max' '^2684354560\s+0$'
    Test-Inside 'at most two processors' 'cat /sys/fs/cgroup/cpu.max' '^200000 100000$'
    Test-Inside 'it says that it has nothing to do' 'find /signs/idle -mmin -1' '^/signs/idle$'

    # An order that is none, and a process of ffmpeg's user that was left behind; the orders come from outside, as the app writes them.
    & docker run --rm --name "$Name-order" --network none -v "${Name}_films_in:/in" --entrypoint bash $image -c 'printf "1\n1\n900; touch /out/x\n" > /in/order; touch /in/go'
    Test-Inside 'an order that is not twelve numbers starts nothing' 'sleep 8; ls /out /signs | tr "\n" " "' '^/out: +/signs: idle$'
    # Fresh, so that it still lives when the sign stands there (12 seconds): what is gone then was ended by the script, not by the restart.
    & docker run --rm --name "$Name-order" --network none -v "${Name}_films_in:/in" --entrypoint bash $image -c 'rm -f /in/go; echo "no film" > /in/film; printf "%s\n" 7 1 900 10485760 720 2250 96 2500 360 225 48 300 > /in/order'
    & docker restart $cutter | Out-Null
    & docker exec -d $cutter setpriv --reuid=1000 --regid=1000 --clear-groups --no-new-privs setsid sleep 1000
    $left = 'cat $(grep -l "^Uid:.1000" /proc/[0-9]*/status 2>/dev/null) /dev/null | grep -c "^Name:.sleep"; true'
    Test-Inside 'a process of ffmpeg''s user is there before the film' $left '^1$'
    & docker run --rm --name "$Name-order" --network none -v "${Name}_films_in:/in" --entrypoint touch $image /in/go
    # One look at a time: the script ends every process but itself, a look that lasts would be among them.
    for ($i = 0; $i -lt 30; $i++) { if (& docker exec $cutter bash -c 'cat /signs/failed 2>/dev/null; true') { break }; Start-Sleep -Milliseconds 300 }
    Test-Inside 'and is gone when the sign stands there' "cat /signs/failed; $left" '^7 1 not_a_film\s+0$'
    & docker run --rm --name "$Name-order" --network none -v "${Name}_films_in:/in" --entrypoint bash $image -c 'rm -f /in/go /in/order /in/film'
    if ($script:broken -gt 0) { throw "$($script:broken) of the walls do not stand." }

    if ($OnlyInside) {
        $result = 0
    } else {
        Write-Host '==> The test films' -ForegroundColor Cyan
        & docker run --rm --name "$Name-films" --network none --memory 2g --cpus 3 -v "${Name}_films:/films" `
            -v "$(Join-Path $root 'infra/local/film-cutter/test-films.sh'):/test-films.sh:ro" --entrypoint bash $image /test-films.sh /films
        if ($LASTEXITCODE -ne 0) { throw 'The test films could not be made.' }

        Write-Host '==> Real films through the app and the cutter' -ForegroundColor Cyan
        & docker compose -p dorodi @appFiles --env-file $envPath run --rm --no-deps -T `
            -e "DB_DATABASE=$TestDatabase" -e FILM_CUTTER_FOLDER=/cutter -e FILM_CUTTER_FILMS=/films `
            -v "${Name}_films_in:/cutter/in" -v "${Name}_films_out:/cutter/out" -v "${Name}_films_signs:/cutter/signs" -v "${Name}_films:/films:ro" `
            app php artisan test --compact --group=cutter tests/Feature/Education/FilmCutterTest.php tests/Feature/Education/FilmMetadataTest.php
        $result = $LASTEXITCODE
    }
} catch {
    Write-Host "FAILED: $_" -ForegroundColor Red
} finally {
    & docker compose -p $Name @files --env-file $envPath rm -sf film-cutter 2>&1 | Out-Null
    $volumes = @("${Name}_films_in", "${Name}_films_out", "${Name}_films_signs") + $(if ($KeepFilms) { @() } else { @("${Name}_films") })
    & docker volume rm -f @volumes 2>&1 | Out-Null
}
Write-Host $(if ($result -eq 0) { 'THE FILM CUTTER IS AS IT SHOULD BE' } else { 'CHECK FAILED' }) -ForegroundColor $(if ($result -eq 0) { 'Green' } else { 'Red' })
exit $result
