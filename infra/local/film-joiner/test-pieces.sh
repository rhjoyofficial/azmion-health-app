#!/bin/bash
# Makes the pieces the joiner is tried with (JoinFilmTest) into the folder $1: one minute of each person, sent once, and written in three
# pieces that overlap by 5 seconds, as the recorder does it. The doctor sends H.264, the patient VP8. Everything is drawn: no person, no
# real sound. scripts/check-film-joiner.ps1 runs it once in the image of the joiner.
set -eu
cd "$1"
[ -e ready ] && exit 0
make() { ffmpeg -v error -y -nostdin -filter_threads 2 "$@"; }
SOUND=(-f lavfi -t 60 -i 'aevalsrc=0.4*sin(2*PI*(300+8*t)*t):s=48000')
make -f lavfi -t 60 -i 'testsrc2=s=960x540:r=25,format=yuv420p' -c:v libx264 -preset ultrafast -profile:v baseline -g 50 -keyint_min 50 -sc_threshold 0 -b:v 900k doctor.mp4
make -f lavfi -t 60 -i 'testsrc=s=640x360:r=25,format=yuv420p' -c:v libvpx -deadline realtime -cpu-used 8 -g 50 -keyint_min 50 -b:v 600k patient.webm
make "${SOUND[@]}" -c:a libopus -b:a 24k -frame_duration 20 voice.ogg
# The same packets, nothing is made anew.
number=0
for part in '0 25' '20 25' '40 20'; do
    number=$((number + 1)); set -- $part
    make -ss "$1" -i doctor.mp4 -t "$2" -c copy -f mp4 "doctor-v$number"
    make -ss "$1" -i patient.webm -t "$2" -c copy -f webm "patient-v$number"
    make -ss "$1" -i voice.ogg -t "$2" -c copy -f ogg "a$number"
done
unlink doctor.mp4; unlink patient.webm; unlink voice.ogg
touch ready
