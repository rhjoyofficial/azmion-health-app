# Makes the sample health videos and the test clip (plan-WP-10 decisions 24a and 24b). Run by hand, only when they change:
#   pwsh -NoProfile -File scripts/make-sample-videos.ps1
# Needs ffmpeg and ffprobe on the PATH (with libx264) and `pnpm install` in apps/server (Chromium draws the pictures).
# It writes, and the files are committed:
#   apps/server/database/sample/data/videos/   four clips in two qualities, 19 covers, clips.json (what was measured)
#     afterwards, in apps/server: node_modules/.bin/vp fmt database/sample/data/videos
#   apps/server/tests/Fixtures/videos/         the test clip in two qualities: many pieces, a running clock, a tone
#
# Every file is what a health video of this product must be, checked at the end with ffprobe: one MP4, H.264 High or
# Main, yuv420p (from a drawn card ffmpeg would make 4:4:4, which Safari and Firefox do not play), a key frame at
# least every 2 seconds (jumping depends on them), AAC-LC or no sound track, the index in front of the pictures.
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true

$root = Split-Path -Parent $PSScriptRoot
$samples = Join-Path $root 'apps/server/database/sample/data/videos'
$fixtures = Join-Path $root 'apps/server/tests/Fixtures/videos'
$work = Join-Path ([IO.Path]::GetTempPath()) "dorodi-sample-videos-$PID"
New-Item -ItemType Directory -Force $samples, $fixtures, $work | Out-Null

# name, seconds, colour of the card
$clips = @(
    @('clip-1', 20, '#0e7c74'), @('clip-2', 45, '#4f7a24'), @('clip-3', 90, '#2f5f9e'), @('clip-4', 185, '#9b2f45')
)
$testSeconds = 180

# 24 pictures a second and a key frame every 48 of them: every 2 seconds.
$video = @('-c:v', 'libx264', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0')
$file = @('-map_metadata', '-1', '-fflags', '+bitexact', '-movflags', '+faststart')

function Measure-Clip([string] $path, [int] $seconds) {
    $name = Split-Path -Leaf $path
    $probe = & ffprobe -v error -show_streams -show_format -of json $path | ConvertFrom-Json
    $picture = @($probe.streams | Where-Object codec_type -EQ 'video')
    $sound = @($probe.streams | Where-Object codec_type -EQ 'audio')
    $keys = @(& ffprobe -v error -select_streams v:0 -skip_frame nokey -show_entries frame=pts_time -of csv=p=0 $path |
        ForEach-Object { [double]::Parse($_.TrimEnd(','), [cultureinfo]::InvariantCulture) }) + [double] $seconds
    $gap = 0
    for ($i = 1; $i -lt $keys.Count; $i++) { $gap = [Math]::Max($gap, $keys[$i] - $keys[$i - 1]) }

    # The boxes of an MP4 file in order: 4 bytes length, 4 letters name.
    $bytes = [IO.File]::ReadAllBytes($path)
    $boxes = @()
    for ($at = 0; $at + 8 -le $bytes.Length;) {
        $length = ([long] $bytes[$at] -shl 24) + ([long] $bytes[$at + 1] -shl 16) + ([long] $bytes[$at + 2] -shl 8) + $bytes[$at + 3]
        $boxes += [Text.Encoding]::ASCII.GetString($bytes, $at + 4, 4)
        if ($length -lt 8) { break }
        $at += $length
    }

    $wrong = @(
        if ($picture.Count -ne 1 -or $picture[0].codec_name -ne 'h264') { 'not one H.264 picture track' }
        if ($picture[0].profile -notin 'High', 'Main') { "profile $($picture[0].profile)" }
        if ($picture[0].pix_fmt -ne 'yuv420p') { "colour $($picture[0].pix_fmt)" }
        if ($gap -gt 2.01) { "a key frame only after $gap s" }
        if ($sound.Count -gt 1 -or ($sound.Count -eq 1 -and ($sound[0].codec_name -ne 'aac' -or $sound[0].profile -ne 'LC'))) { 'sound is not AAC-LC' }
        if ([Array]::IndexOf($boxes, 'moov') -lt 0 -or [Array]::IndexOf($boxes, 'moov') -gt [Array]::IndexOf($boxes, 'mdat')) { 'the index is not in front' }
        if ([Math]::Abs([double] $probe.format.duration - $seconds) -gt 0.2) { "$($probe.format.duration) s long, not $seconds" }
    )
    if ($wrong) { throw "${name}: $($wrong -join ', ')" }

    [ordered]@{ height = [int] $picture[0].height; kbps = [Math]::Max(1, [int][Math]::Round($bytes.Length * 8 / $seconds / 1000)) }
}

try {
    & node (Join-Path $PSScriptRoot 'draw-sample-videos.mjs') $samples $work @($clips | ForEach-Object { "$($_[0])=$($_[2])" })

    $measured = [ordered]@{}
    foreach ($clip in $clips) {
        $name, $seconds, $colour = $clip
        $measured[$name] = [ordered]@{ seconds = $seconds }
        foreach ($kind in @('standard', 720, 26), @('low_data', 360, 32)) {
            $path = Join-Path $samples "$name-$($kind[0]).mp4"
            # The card stands still, a white bar crosses it every 8 seconds: a visitor sees that it plays. No sound track.
            & ffmpeg -v error -y -loop 1 -framerate 24 -i (Join-Path $work "$name.png") -f lavfi -i 'color=c=white:s=160x12:r=24' `
                -filter_complex "[0][1]overlay=x='mod(t*180,1440)-160':y=640,scale=-2:$($kind[1]),format=yuv420p" `
                -t $seconds @video -preset veryslow -crf $kind[2] -an @file $path
            $measured[$name][$kind[0]] = Measure-Clip $path $seconds
        }
    }
    [IO.File]::WriteAllText((Join-Path $samples 'clips.json'), (($measured | ConvertTo-Json -Depth 4) -replace "`r`n", "`n") + "`n")

    # The test clip: at least 8 MB and 3 MB, so that a player must ask for many pieces. testsrc2 prints a running clock.
    foreach ($kind in @('standard', 720, 340, 64), @('low_data', 360, 110, 40)) {
        $path = Join-Path $fixtures "test-clip-$($kind[0]).mp4"
        $rate = "$($kind[2])k"
        & ffmpeg -v error -y -f lavfi -i 'testsrc2=s=1280x720:r=24' -f lavfi -i 'sine=frequency=330:sample_rate=48000' `
            -vf "scale=-2:$($kind[1]),format=yuv420p" -t $testSeconds @video -preset fast -b:v $rate -minrate $rate -maxrate $rate `
            -bufsize "$($kind[2] * 2)k" -x264-params nal-hrd=cbr -c:a aac -profile:a aac_low -b:a "$($kind[3])k" @file $path
        $null = Measure-Clip $path $testSeconds
    }
} finally {
    Remove-Item -Recurse -Force $work -ErrorAction SilentlyContinue
}

$all = Get-ChildItem $samples -File | Measure-Object Length -Sum
if ($all.Sum -gt 8MB) { throw "the sample files are $([Math]::Round($all.Sum / 1MB, 1)) MB, more than 8" }
$minimum = @{ 'test-clip-standard.mp4' = 8MB; 'test-clip-low_data.mp4' = 3MB }
foreach ($clip in Get-ChildItem $fixtures -File) {
    if ($clip.Length -lt $minimum[$clip.Name]) { throw "$($clip.Name) is only $($clip.Length) bytes" }
}
Get-ChildItem $samples, $fixtures -File | Format-Table Name, Length
'{0} sample files, {1:n1} MB' -f $all.Count, ($all.Sum / 1MB)
