#!/bin/bash
# Cuts one film into its two versions and a cover, then ends; Docker starts it fresh for the next one (plan-WP-23 decisions 5 to 9).
#
#   /in      read-only: `film`, `order` (twelve numbers, see read_order) and at last `go`
#   /out     standard.mp4, low.mp4, cover.jpg; only ffmpeg's user writes here
#   /signs   only this script writes here. idle: nothing to do. started, length, done, failed, lost: "<run> <try>" of the order,
#            `length` with the seconds of the film, `failed` with one word of App\Modules\Education\Support\FailCode
#
# This script is process 1 and holds three rights: be another user, be another group, end a process. ffmpeg reads hostile files, so
# it runs as user 1000 without any right, and all its processes are ended before a sign is written. Nothing of a film is printed.
set -u
umask 022

readonly WORKER=1000 MAX_POINTS=8912896 MAX_TRACKS=8 MIN_MS=5000 LOOK_SECONDS=120 LIVES_SECONDS=12
# MP4 and MOV only, no address and no outside track, these decoders only. mp3float is the name of ffmpeg's decoder for mp3.
readonly READ=(-protocol_whitelist file -format_whitelist mov -max_streams "$MAX_TRACKS" -max_pixels "$MAX_POINTS"
    -codec_whitelist h264,hevc,aac,mp3,mp3float,amrnb,amrwb,pcm_s16le,pcm_s16be)
# Nothing of the film but one picture and one sound track: no place, phone, time, chapters, subtitles or names. The index in front.
readonly WRITE=(-map_metadata -1 -map_chapters -1 -sn -dn -fflags +bitexact -flags:v +bitexact -flags:a +bitexact -movflags +faststart -f mp4)

# ---- the order and the signs

# Twelve whole numbers, one a line: run, try, longest film in seconds, bytes of the largest cover, then for the clear and the small
# version its short side, kbps of the picture, kbps of the sound and kbps it may have in all.
read_order() {
    local text number='(0|[1-9][0-9]{0,14})'
    { IFS= read -r -d '' -n 300 text < /in/order; } 2> /dev/null
    [[ $text =~ ^($number$'\n'){12}$ ]] || return 1
    ORDER=$text
    # shellcheck disable=SC2086
    set -- $text
    RUN=$1 TRY=$2 MAX_SECONDS=$3 COVER_BYTES=$4
    CLEAR=("${@:5:4}") SMALL=("${@:9:4}")
}

# False as soon as staff gave up, or another film is ordered.
still_wanted() {
    local now
    [ -e /in/go ] || return 1
    { IFS= read -r -d '' -n 300 now < /in/order; } 2> /dev/null
    [ "$now" = "$ORDER" ]
}

# sign <name> [<word>]: whole or not at all.
sign() { printf '%s\n' "$RUN $TRY${2:+ $2}" > "/signs/.$1" && mv -f "/signs/.$1" "/signs/$1"; }

is_signed() {
    local run try
    { read -r run try _ < "/signs/$1"; } 2> /dev/null
    [ "${run:-} ${try:-}" = "$RUN $TRY" ]
}

# ---- one step of ffmpeg

# Everything but this script itself, whoever started it.
end_worker() { kill -KILL -1 2> /dev/null; }

# work <largest file in KB> <program ...>: as ffmpeg's user, with no surroundings. CODE is its exit code, SAID the end of what it
# said, plain signs only. Stops it when the time is up (LATE) or nobody wants the film any more (GONE).
work() {
    local largest=$1 pid text
    shift
    SAID='' LATE='' GONE=''
    exec 3< <(
        ulimit -c 0 -f "$largest"
        env -i PATH=/usr/bin setpriv --reuid="$WORKER" --regid="$WORKER" --clear-groups --no-new-privs "$@" < /dev/null 2>&1 \
            | tail -c 4000 | tr -cd '[:alnum:] _=.,:;"()/\n-'
        exit "${PIPESTATUS[0]}"
    )
    pid=$!
    while :; do
        IFS= read -r -d '' -t 1 -u 3 text
        local status=$?
        SAID+=$text
        [ "$status" -le 128 ] && break
        still_wanted || { GONE=1; end_worker; }
        [ "$SECONDS" -lt "$DEADLINE" ] || { LATE=1; end_worker; }
    done
    wait "$pid"
    CODE=$?
    exec 3<&-
    end_worker
    echo "run $RUN, try $TRY: $1 ended with $CODE after $SECONDS s"
    [ "$CODE" -eq 0 ] && [ -z "$LATE$GONE" ]
}

# Why the last step did not end well.
reason() {
    case "$LATE,$CODE,$SAID" in
        1,*) echo time_up ;;
        ,153,* | *'No space left'*) echo result_too_big ;;
        # ffmpeg calls a ninth track a lack of memory too, so this line stands first.
        *'max pixel count'* | *max_streams*) echo too_heavy ;;
        ,137,* | *'Cannot allocate memory'*) echo memory_up ;;
        *'Codec ('*'not on whitelist'*) echo wrong_kind ;;
        *) echo "$1" ;;
    esac
}

# value <name>: what ffprobe said about it, or nothing. "flat" writes name="value" or name=value.
value() { sed -nE "s/^$1=\"?([A-Za-z0-9_.-]{1,40})\"?\$/\1/p" <<< "$SAID" | head -1; }

# 12.345678 as 12345; nothing when it is no length.
milliseconds() {
    [[ $1 =~ ^([0-9]{1,7})(\.([0-9]{1,9}))?$ ]] || return 1
    local part="${BASH_REMATCH[3]:-0}000"
    echo $((10#${BASH_REMATCH[1]} * 1000 + 10#${part:0:3}))
}

look() {
    work 0 ffprobe -v error "${READ[@]}" -select_streams "$2" -of flat=s=_ \
        -show_entries stream=codec_name,width,height,duration,color_transfer:format=duration "$1"
}

# ---- one film

# Gives the word of the end in END, or nothing when nobody wants the film any more.
cut_film() {
    END='' DEADLINE=$((SECONDS + LOOK_SECONDS))
    local kind width height transfer length ms seconds sound

    if ! look /in/film V:0; then
        [ -n "$GONE" ] && return
        # A film that breaks off has no index, or one that leads nowhere; anything else was never a film.
        case "$SAID" in *'moov atom not found'*) END=$(reason damaged) ;; *) END=$(reason not_a_film) ;; esac
        return
    fi
    kind=$(value streams_stream_0_codec_name) width=$(value streams_stream_0_width) height=$(value streams_stream_0_height)
    transfer=$(value streams_stream_0_color_transfer)
    length=$(value streams_stream_0_duration)
    ms=$(milliseconds "$length") || { length=$(value format_duration); ms=$(milliseconds "$length") || ms=0; }

    [ -n "$kind" ] || { END=not_a_film; return; }
    case "$kind" in h264 | hevc) ;; *) END=wrong_kind; return ;; esac
    [[ $width =~ ^[0-9]{1,6}$ && $height =~ ^[0-9]{1,6}$ && $ms -gt 0 ]] || { END=damaged; return; }
    [ $((width * height)) -le "$MAX_POINTS" ] || { END=too_heavy; return; }
    [ "$ms" -ge "$MIN_MS" ] || { END=too_short; return; }
    [ "$ms" -lt $(((MAX_SECONDS + 1) * 1000)) ] || { END=too_long; return; }

    look /in/film a:0 || { [ -n "$GONE" ] || END=$(reason damaged); return; }
    sound=$(value streams_stream_0_codec_name)
    case "$sound" in '' | aac | mp3 | amr_nb | amr_wb | pcm_s16le | pcm_s16be) ;; *) END=wrong_kind; return ;; esac

    seconds=$(((ms + 500) / 1000))
    sign length "$seconds"
    DEADLINE=$((SECONDS + 600 + 8 * seconds))

    make_version standard.mp4 2 "${CLEAR[@]}" || return
    make_version low.mp4 1 "${SMALL[@]}" || return

    # The cover from our own clear version: upright, in normal colours, at one tenth of the film. A JPEG is read with the matrix of
    # bt601, whatever the film has: without the change skin turns greenish.
    work $((COVER_BYTES / 1024)) ffmpeg -v error -y -nostdin "${READ[@]}" -threads 2 -ss "$((ms / 10000)).$(printf %03d $((ms / 10 % 1000)))" \
        -i /out/standard.mp4 -vf scale=out_color_matrix=bt601:out_range=pc -frames:v 1 -update 1 -q:v 3 -map_metadata -1 -flags:v +bitexact -threads 1 -f image2 /out/cover.jpg \
        || { [ -n "$GONE" ] || END=$(reason damaged); return; }
    [ -s /out/cover.jpg ] || { END=damaged; return; }
    END=done
}

# make_version <name> <sound channels> <short side> <kbps picture> <kbps sound> <kbps in all>
make_version() {
    local name=$1 channels=$2 side=$3 picture=$4 voice=$5 all=$6 bytes made
    # As PHP counts it (VersionsFitTheFolder::ceilingBytes): 5 percent more, and 500 KB for very short films.
    bytes=$((seconds * all * 125 * 105 / 100 + 500 * 1024))

    # Made smaller only: a side is a whole and even number of points, and the turn of a film held upright is done by ffmpeg before.
    # The long side has at most three times the points of the short one (FilmOrder::LONGEST_SIDE): a strip becomes smaller as a whole.
    local fit="min(min(1,$side/min(iw*sar,ih)),$((3 * side))/max(iw*sar,ih))"
    local filter="scale=w='max(2,trunc(iw*sar*$fit/2+0.001)*2)':h='max(2,trunc(ih*$fit/2+0.001)*2)'"
    case "$transfer" in
        smpte2084 | arib-std-b67)
            filter+=",zscale=tin=$transfer:pin=bt2020:min=bt2020nc:t=linear:npl=100,format=gbrpf32le,tonemap=hable:desat=0"
            filter+=",zscale=p=bt709:t=bt709:m=bt709:r=tv" ;;
        *) filter+=':out_range=tv' ;;
    esac
    # What the film says about its light, and anything else beside its pictures, ends here: ffmpeg writes some of it into boxes of the
    # result, and FilmBoxes takes no box it does not know. Not earlier: tonemap reads the brightest point from it.
    filter+=',sidedata=mode=delete'

    # -crf gives the picture what it needs and -maxrate ends that: calm films, most of ours, become much smaller than they may be.
    # -threads 2 on both sides: ffmpeg sees all processors of the server and would start more processes than it may.
    work $((bytes / 1024 + 1)) ffmpeg -v error -y -nostdin "${READ[@]}" -threads 2 -filter_threads 2 -i /in/film \
        -map 0:V:0 -map '0:a:0?' -t "$length" -vf "$filter,setsar=1,format=yuv420p" -fps_mode cfr -fpsmax 30 \
        -c:v libx264 -preset veryfast -profile:v high -crf 23 -maxrate "${picture}k" -bufsize "$((2 * picture))k" -a53cc 0 \
        -force_key_frames 'expr:gte(t,n_forced*2)' -sc_threshold 0 -threads 2 \
        -af aresample=async=1:first_pts=0 -c:a aac -profile:a aac_low -ar 48000 -ac "$channels" -b:a "${voice}k" \
        "${WRITE[@]}" "/out/$name" || { [ -n "$GONE" ] || END=$(reason damaged); return 1; }
    [ "$(stat -c %s "/out/$name")" -le "$bytes" ] || { END=result_too_big; return 1; }

    # A film that breaks off in the middle ends without an error, only too early.
    look "/out/$name" V:0 || { [ -n "$GONE" ] || END=$(reason damaged); return 1; }
    made=$(milliseconds "$(value streams_stream_0_duration)") || made=0
    [ $((made > ms ? made - ms : ms - made)) -le 1000 ] || { END=damaged; return 1; }
}

# ---- the life of the container

trap 'exit 0' TERM INT

while :; do
    if [ ! -e /in/go ]; then
        rm -f /signs/{started,length,done,failed,lost}
        echo 1 > /signs/idle
    elif read_order && ! is_signed done && ! is_signed failed && ! is_signed lost; then
        if is_signed started; then
            # This try was begun by a cutter that is no more.
            sign lost
        else
            rm -f /signs/{started,length,done,failed,lost}
            sign started && rm -f /signs/idle
            cut_film
            end_worker
            case "$END" in
                done) sign done ;;
                '') echo "run $RUN, try $TRY: not wanted any more" ;;
                *) sign failed "$END"; echo "run $RUN, try $TRY: $END" ;;
            esac
            # Docker counts a start as good only after 10 seconds; before that it would wait longer and longer.
            [ "$SECONDS" -ge "$LIVES_SECONDS" ] || sleep $((LIVES_SECONDS - SECONDS))
            exit 0
        fi
    fi
    sleep 5
done
