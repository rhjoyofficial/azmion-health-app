#!/bin/bash
# Makes the films the cutter is tried with (FilmCutterTest, FilmMetadataTest), good ones and hostile ones, into the folder $1.
# scripts/check-film-cutter.ps1 runs it once in the image of the cutter. Everything is drawn: no person, no real sound.
set -eu
cd "$1"
[ -e ready ] && exit 0
make() { ffmpeg -v error -y -nostdin -filter_threads 2 "$@"; }
# A picture that moves everywhere, with grain: hard to make small. draw <size> <pictures a second> <seconds>
draw() { DRAWN=(-f lavfi -t "$3" -i "mandelbrot=s=$1:r=$2:start_scale=2:end_scale=0.02:end_pts=1800,noise=alls=12:allf=t,format=yuv420p" -f lavfi -t "$3" -i 'sine=frequency=330:sample_rate=48000'); }
H264=(-c:v libx264 -preset ultrafast -threads 2 -c:a aac)

# What a phone writes into its film: the place, the model, the time, a name, a chapter; and what a program adds: subtitles in the picture.
draw 1280x720 30 8
printf ';FFMETADATA1\n[CHAPTER]\nTIMEBASE=1/1000\nSTART=0\nEND=4000\ntitle=SECRET-CHAPTER\n' > chapters.txt
make "${DRAWN[@]}" -i chapters.txt -map 0 -map 1 -map_chapters 2 "${H264[@]}" -b:v 4M -metadata location='+23.0-090.0/' -metadata make=SECRET-PHONE \
    -metadata title=SECRET-TITLE -metadata creation_time=2026-12-01T10:20:30Z -metadata:s:v handler_name=SECRET-HANDLER -metadata:s:a handler_name=SECRET-HANDLER \
    -movflags use_metadata_tags good.mp4
rm chapters.txt
make -i good.mp4 -an -c copy silent.mp4
make -i good.mp4 -c copy film.mov
make -display_rotation 90 -i good.mp4 -c copy upright.mp4
make -i good.mp4 -c:v copy -c:a libmp3lame mp3.mp4
make -i good.mp4 -vf scale=426:240 "${H264[@]}" small.mp4
make -i good.mp4 -vf 'scale=720:576,setsar=16/11' "${H264[@]}" wide-points.mp4

for rate in 25 30; do for seconds in 5 60; do
    draw 1920x1080 $rate $seconds
    make "${DRAWN[@]}" "${H264[@]}" -b:v 17M "hard-$rate-$seconds.mp4"
done; done

# A new phone: 4K, 10 bit, bright colours, held upright.
make -f lavfi -t 5 -i 'testsrc2=s=3840x2160:r=30,format=yuv420p10le' -c:v libx265 -preset ultrafast -b:v 30M -tag:v hvc1 \
    -x265-params 'log-level=none:pools=2:frame-threads=1:rc-lookahead=5:bframes=0:colorprim=bt2020:transfer=arib-std-b67:colormatrix=bt2020nc' \
    -color_primaries bt2020 -color_trc arib-std-b67 -colorspace bt2020nc bright0.mp4
make -display_rotation 90 -i bright0.mp4 -c copy bright.mp4
rm bright0.mp4

# Calm pictures: a film that is only long, and the one behind apps/server/tests/Fixtures/films.
calm() { make -f lavfi -t "$1" -i 'gradients=s=1280x720:r=25:n=2:c0=0x0E7C74:c1=0xF5F1E8:speed=0.01:seed=7' -f lavfi -t "$1" -i 'sine=frequency=330:sample_rate=48000' -pix_fmt yuv420p "${H264[@]}" "$2"; }
calm 6 calm.mp4
calm 62 long.mp4

# Forms a phone or an editor can give: pictures after the sound, few pictures, a strip, points eight times as wide as high.
make -itsoffset 0.4 -i good.mp4 -i good.mp4 -map 0:v -map 1:a -c copy late.mp4
draw 1280x720 2 8
make "${DRAWN[@]}" "${H264[@]}" slow.mp4
make -f lavfi -t 6 -i 'testsrc2=s=4096x1200:r=30,format=yuv420p' -c:v libx264 -preset ultrafast -threads 2 very-wide.mp4
make -f lavfi -t 6 -i 'testsrc2=s=1280x720:r=30,format=yuv420p,setsar=8/1' -c:v libx264 -preset ultrafast -threads 2 stretched.mp4

# Films that are none, or not what they say.
make -i good.mp4 -t 3 -c copy short.mp4
make -i good.mp4 -c copy -movflags +faststart front.mp4
head -c $(($(stat -c %s front.mp4) / 2)) front.mp4 > breaks-off.mp4
head -c $(($(stat -c %s good.mp4) / 2)) good.mp4 > no-index.mp4
rm front.mp4
head -c 3000000 /dev/urandom > noise.mp4
printf '#EXTM3U\n#EXT-X-TARGETDURATION:10\n#EXTINF:10,\nfile:///etc/passwd\n#EXT-X-ENDLIST\n' > playlist.mp4
printf "ffconcat version 1.0\nfile '/etc/passwd'\n" > list.mp4
printf '<!doctype html><title>film</title><script>alert(1)</script>' > page.mp4
make -i good.mp4 -c:v libvpx -b:v 1M -an -f webm web.mp4
make -i good.mp4 -vn -c copy sound.mp4
make -i good.mp4 -t 6 -c:v mjpeg -c:a copy old-pictures.mp4
make -i good.mp4 -c:v copy -c:a alac odd-sound.mp4
make -f lavfi -t 6 -i 'color=c=black:s=8000x6000:r=1' -c:v libx264 -preset ultrafast -threads 2 huge.mp4
make -i good.mp4 $(for i in 1 2 3 4 5 6 7 8; do printf -- '-map 0:a '; done) -map 0:v -c copy nine-tracks.mp4
touch ready
