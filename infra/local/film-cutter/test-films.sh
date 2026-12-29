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
# In 10 bit and the wide colours of a new phone. bright <transfer> [<more for x265>]
bright() {
    BRIGHT=(-c:v libx265 -preset ultrafast -tag:v hvc1 -color_primaries bt2020 -color_trc "$1" -colorspace bt2020nc
        -x265-params "log-level=none:pools=2:frame-threads=1:rc-lookahead=5:bframes=0:colorprim=bt2020:transfer=$1:colormatrix=bt2020nc${2:+:$2}")
}

# What a phone says about the light of a film, in boxes beside its pictures: the screen it was made on, the brightest point, the
# light of the room, Dolby Vision 8.4. The brightest point is 4,000 nits: at 1,000 the picture would be the same without all this.
# add_boxes <from> <to> <boxes in hex>: into the first track; the index stands at the end.
MDCV=000000206d64637633c286c41d4c0bb884d03e803d13404202625a0000000032 CLLI=0000000c636c6c690fa00190
AMVE=00000010616d7665002fe9a03d134042 DVVC=00000020647676430100102540$(printf %038d 0)
add_boxes() {
    perl -0777 -e '
        my ($from, $to, $more) = ($ARGV[0], $ARGV[1], pack "H*", $ARGV[2]);
        open my $in, "<:raw", $from or die; my $film = <$in>;
        sub inside {
            my ($text, $name, @path) = @_;
            for (my $at = 0; $at < length $text;) {
                my ($size, $type) = unpack "Na4", substr $text, $at, 8;
                if ($type =~ /^$name$/) {
                    my $head = {stsd => 16, hvc1 => 86, avc1 => 86}->{$type} // 8;
                    my $rest = substr $text, $at + $head, $size - $head;
                    $rest = @path ? inside($rest, @path) : $rest . $more;
                    substr($text, $at, $size) = pack("N", $head + length $rest) . substr($text, $at + 4, $head - 4) . $rest;
                    return $text;
                }
                $at += $size;
            }
            die "no $name in $from";
        }
        open my $out, ">:raw", $to or die; print $out inside($film, qw(moov trak mdia minf stbl stsd hvc1|avc1));' "$@"
}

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

# A new phone: 4K, 10 bit, bright colours, held upright, with all it says about the light.
bright arib-std-b67
make -f lavfi -t 5 -i 'testsrc2=s=3840x2160:r=30,format=yuv420p10le' "${BRIGHT[@]}" -b:v 30M bright0.mp4
make -display_rotation 90 -i bright0.mp4 -c copy bright1.mp4
add_boxes bright1.mp4 bright.mp4 "$MDCV$CLLI$AMVE$DVVC"
rm bright0.mp4 bright1.mp4

# The same light in small films: each box alone and all of them, once only inside the pictures (SEI), and once in a film of ordinary colours.
small=(-f lavfi -t 6 -i 'testsrc2=s=640x360:r=30,format=yuv420p10le')
bright arib-std-b67
make "${small[@]}" "${BRIGHT[@]}" hlg.mp4
bright smpte2084
make "${small[@]}" "${BRIGHT[@]}" pq.mp4
bright smpte2084 'master-display=G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(40000000,50):max-cll=4000,400'
make "${small[@]}" "${BRIGHT[@]}" light-inside.mp4
add_boxes pq.mp4 light-mdcv.mp4 "$MDCV"
add_boxes pq.mp4 light-clli.mp4 "$CLLI"
add_boxes hlg.mp4 light-amve.mp4 "$AMVE"
add_boxes hlg.mp4 light-dolby.mp4 "$AMVE$DVVC"
add_boxes pq.mp4 light-all.mp4 "$MDCV$CLLI$AMVE$DVVC"

# Calm pictures: a film that is only long, and the one behind apps/server/tests/Fixtures/films.
calm() { make -f lavfi -t "$1" -i 'gradients=s=1280x720:r=25:n=2:c0=0x0E7C74:c1=0xF5F1E8:speed=0.01:seed=7' -f lavfi -t "$1" -i 'sine=frequency=330:sample_rate=48000' -pix_fmt yuv420p "${H264[@]}" "$2"; }
calm 6 calm.mp4
calm 62 long.mp4
add_boxes calm.mp4 light-ordinary.mp4 "$MDCV$CLLI$AMVE"

# Two flat colours, for the eye of a test: red on the left, skin on the right.
make -f lavfi -t 6 -i 'color=c=0xC83232:s=1280x720:r=25,format=gbrp,drawbox=x=640:w=640:h=720:c=0xD19A6B:t=fill,scale=out_color_matrix=bt709:out_range=tv,format=yuv420p' \
    "${H264[@]}" -color_primaries bt709 -color_trc bt709 -colorspace bt709 -color_range tv colours.mp4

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
