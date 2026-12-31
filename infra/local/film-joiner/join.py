"""Puts the pieces of one person's recording together to one film for watching (plan-WP-16 decisions 23 and 30 to 32).

  /in      read-only: `v1`, `v2`, ... the pictures, `a1`, `a2`, ... the sound, `order` (JSON, written by PHP) and at last `go`
  /out     film.mp4; only ffmpeg's user writes here
  /signs   only this script writes here. idle: nothing to do. done: "<mark> <start in ms> <length in ms>". failed: "<mark> <word>"

A stranger's browser made the pictures, so ffmpeg runs as user 1000 without any right, and this script reads only the text ffmpeg says.
All its processes are ended before a sign is written. Nothing of a film is printed. The other side is Calls/Support/JoinRoom.php.

The seam between two pieces needs no clock: both hold the same packets for some seconds, so the beginning of the new piece is looked
for in the old one, and what is there twice is left out. A picture stands where the recorder says it began; the sound is the clock.
"""
import json
import os
import re
import signal
import subprocess
import time

WORKER = 1000
READ = ['-protocol_whitelist', 'file', '-format_whitelist', 'concat,mov,matroska,webm,ogg',
        '-codec_whitelist', 'h264,vp8,vp9,opus', '-max_streams', '4', '-max_pixels', '2200000']
WRITE = ['-map_metadata', '-1', '-map_chapters', '-1', '-sn', '-dn', '-fflags', '+bitexact', '-flags:v', '+bitexact',
         '-flags:a', '+bitexact', '-movflags', '+faststart', '-f', 'mp4']
FFMPEG = ['ffmpeg', '-v', 'error', '-y', '-nostdin', '-filter_threads', '2']
# What a phone cannot play in an MP4 (VP8) becomes H.264; everything else stays as it was sent.
ANEW = ['-vf', 'scale=960:960:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1,format=yuv420p', '-fps_mode', 'cfr',
        '-r', '25', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-threads', '2']
SOUND = ['-af', 'aresample=async=1:first_pts=0', '-c:a', 'aac', '-b:a', '48k', '-ac', '1', '-ar', '48000']
# How many packets in a row must be the same: one key picture is enough, sound packets are small and silence repeats.
SAME = {'v': 1, 'a': 50}
OWN = '/tmp/'


class Failed(Exception):
    """With one word for PHP."""


class Gone(Exception):
    """Nobody wants the film any more."""


def end_worker():
    try:
        os.kill(-1, signal.SIGKILL)
    except ProcessLookupError:
        pass
    try:
        while os.waitpid(-1, os.WNOHANG)[0] != 0:
            pass
    except ChildProcessError:
        pass


def sign(name, text):
    """Whole or not at all."""
    with open('/signs/.' + name, 'w', encoding='ascii', newline='') as file:
        file.write(text + '\n')
    os.replace('/signs/.' + name, '/signs/' + name)


def read_order():
    """Our own server wrote it; still it is taken only in the one shape it has."""
    try:
        with open('/in/order', encoding='ascii') as file:
            order = json.loads(file.read(200000))
        assert re.fullmatch(r'[0-9a-f-]{36}-[0-9a-f-]{36}-[0-9]{1,3}', order['mark']) and 1 <= order['seconds'] <= 3000
        for kind in 'va':
            assert len(order[kind]) <= 2000 and all(isinstance(at, int) and 0 <= at < 10**9 for at in order[kind])
        assert order['v'] or order['a']
        return order
    except (OSError, ValueError, KeyError, TypeError, AssertionError):
        return None


class Join:
    def __init__(self, order):
        self.order = order
        self.deadline = time.monotonic() + order['seconds']

    def work(self, *args):
        """One step as ffmpeg's user, with no surroundings. Gives back what it said."""
        command = ['setpriv', f'--reuid={WORKER}', f'--regid={WORKER}', '--clear-groups', '--no-new-privs', *args]
        with open(OWN + 'said', 'w+b') as said:
            process = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=said, stderr=subprocess.DEVNULL, env={'PATH': '/usr/bin'})
            while process.poll() is None:
                time.sleep(0.05)
                if not os.path.exists('/in/go'):
                    process.kill()
                    raise Gone
                if time.monotonic() > self.deadline or os.fstat(said.fileno()).st_size > 60_000_000:
                    process.kill()
                    raise Failed('time_up')
            if process.returncode != 0:
                raise Failed('no_room' if is_full('/out') else 'unreadable')
            said.seek(0)
            return said.read().decode('ascii', 'replace')

    def packets(self, path):
        """[(when in seconds, what)] of every packet, and the length of all. No packet is opened."""
        base, rows = 0.0, []
        said = self.work(*FFMPEG, *READ, '-i', path, '-map', '0', '-c', 'copy', '-f', 'framehash', '-hash', 'md5', '-')
        for line in said.splitlines():
            if line.startswith('#tb 0:'):
                top, bottom = line.split(':')[1].split('/')
                base = int(top) / int(bottom)
            elif line and line[0] != '#':
                part = [one.strip() for one in line.split(',')]
                rows.append((int(part[2]) * base, int(part[3]) * base, part[-1]))
        if not rows:
            raise Failed('empty')
        return [(when, what) for when, _, what in rows], max(when + lasts for when, lasts, _ in rows)

    def codec(self, path):
        said = self.work('ffprobe', '-v', 'error', *READ, '-select_streams', 'v:0', '-show_entries', 'stream=codec_name', '-of', 'csv=p=0', path)
        return said.split()[0] if said.split() else ''

    def pictures(self):
        """The files with the pictures, all of one kind, because one list holds one kind."""
        files = [f'/in/v{number}' for number in range(1, len(self.order['v']) + 1)]
        kinds = [self.codec(path) for path in files]
        if all(kind == 'h264' for kind in kinds):
            return files, ['-c:v', 'copy']
        if len(set(kinds)) == 1:
            return files, ANEW
        for number, kind in enumerate(kinds):
            if kind != 'h264':
                self.work(*FFMPEG, *READ, '-i', files[number], '-map', '0:v:0', *ANEW, *WRITE, f'/out/v{number + 1}')
                files[number] = f'/out/v{number + 1}'
        return files, ANEW

    def line_up(self, kind, files, starts):
        """The list for ffmpeg's `concat`; gives back where on the clock of the recording it begins and ends."""
        read = [self.packets(f'/in/{kind}{number}') for number in range(1, len(files) + 1)]
        seams = [seam(read[i][0], read[i + 1][0], SAME[kind]) for i in range(len(files) - 1)]
        starts = [at / 1000 for at in starts]
        if kind == 'a' and seams and seams[0] is not None:
            # A recorder that has just started says a wrong time for its first sound; the second piece knows better.
            starts[0] = max(0.0, starts[1] - seams[0])
        lines, at = [], starts[0]
        for i, path in enumerate(files):
            lines.append(f"file '{path}'")
            if i + 1 == len(files):
                break
            length, met = read[i][1], seams[i]
            if met is None:
                follows = max(starts[i + 1], at + 0.001)
                if length > follows - at:
                    lines.append(f'outpoint {follows - at:.4f}')
            else:
                follows = at + met if kind == 'a' else max(starts[i + 1], at + met - 0.03)
                lines.append(f'outpoint {met - 0.005:.4f}')
            lines.append(f'duration {follows - at:.4f}')
            at = follows
        with open(f'{OWN}{kind}.txt', 'w', encoding='ascii', newline='') as file:
            file.write('\n'.join(lines) + '\n')
        return starts[0], at + read[-1][1]

    def run(self):
        """The film; gives back where it begins on the clock of the recording, and its length, both in ms."""
        parts = []
        if self.order['v']:
            files, how = self.pictures()
            parts.append(('v', how, *self.line_up('v', files, self.order['v'])))
        if self.order['a']:
            files = [f'/in/a{number}' for number in range(1, len(self.order['a']) + 1)]
            parts.append(('a', SOUND, *self.line_up('a', files, self.order['a'])))
        zero, end = min(begins for _, _, begins, _ in parts), max(ends for *_, ends in parts)
        inputs, outputs = [], []
        for number, (kind, how, begins, _) in enumerate(parts):
            inputs += ['-itsoffset', f'{begins - zero:.3f}', '-f', 'concat', '-safe', '0', *READ, '-i', f'{OWN}{kind}.txt']
            outputs += ['-map', f'{number}:{kind}:0', *how]
        self.work(*FFMPEG, *inputs, *outputs, *WRITE, '/out/film.mp4')
        end_worker()
        said = self.work('ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-format_whitelist', 'mov',
                         '-show_entries', 'format=duration', '-of', 'csv=p=0', '/out/film.mp4').strip()
        if not re.fullmatch(r'[0-9]{1,6}(\.[0-9]{1,9})?', said) or float(said) <= 0:
            raise Failed('unreadable')
        # A piece that breaks off ends without an error, only too early.
        if abs(float(said) - (end - zero)) > 2:
            raise Failed('cut_short')
        return round(zero * 1000), round(float(said) * 1000)


def seam(old, new, count):
    """When in the old piece the new one begins, or None when they do not overlap."""
    want, whats = [what for _, what in new[:count]], [what for _, what in old]
    found = [i for i in range(len(whats) - len(want) + 1) if whats[i] == want[0] and whats[i:i + len(want)] == want]
    return old[found[-1]][0] if len(want) == count and found else None


def is_full(folder):
    left = os.statvfs(folder)
    return left.f_bavail * left.f_frsize < 1024 * 1024


def forget(*names):
    for name in names:
        if os.path.exists('/signs/' + name):
            os.remove('/signs/' + name)


def main():
    signal.signal(signal.SIGTERM, lambda *_: os._exit(0))
    finished = None
    while True:
        if not os.path.exists('/in/go'):
            forget('done', 'failed')
            finished = None
            sign('idle', '1')
        else:
            order = read_order()
            if order is not None and order['mark'] != finished:
                forget('idle')
                began, finished = time.monotonic(), order['mark']
                try:
                    start, length = Join(order).run()
                    end_worker()
                    sign('done', f'{finished} {start} {length}')
                    word = 'done'
                except Failed as failed:
                    end_worker()
                    sign('failed', f'{finished} {failed}')
                    word = str(failed)
                except Gone:
                    end_worker()
                    word = 'not wanted any more'
                print(f'{finished}: {word} after {time.monotonic() - began:.1f} s', flush=True)
        time.sleep(0.5)


if __name__ == '__main__':
    main()
