"""Is this a sound at all? Only the first bytes are read here: nothing is decoded before an adapter needs it (plan-WP-20 decision 2)."""

MAX_BYTES = 8 * 1_048_576
_SHORTEST = 12


def is_sound(data: bytes) -> bool:
    if len(data) < _SHORTEST:
        return False
    return (
        data.startswith((b"OggS", b"ID3", b"\x1a\x45\xdf\xa3", b"fLaC"))  # Ogg, MP3 with a label, WebM, FLAC
        or (data.startswith(b"RIFF") and data[8:12] == b"WAVE")
        or data[4:8] == b"ftyp"  # M4A, as an iPhone records
        or (data[0] == 0xFF and data[1] & 0xE0 == 0xE0)  # MP3 and AAC without a label  # noqa: PLR2004
    )
