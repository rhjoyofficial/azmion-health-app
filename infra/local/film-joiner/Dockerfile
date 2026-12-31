# The film joiner (plan-WP-16 decisions 30 to 32): Debian's ffmpeg 7.1.6, Python and one script, for the service `film-joiner` of
# compose.yaml. The same system and the same pin as ../film-cutter: change both together, and only through a CR.
FROM debian:trixie-20261218-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg python3-minimal libpython3-stdlib \
    && rm -rf /var/lib/apt/lists/* \
    && ffmpeg -version | grep -q '^ffmpeg version 7\.1\.6-' \
    # Nobody in here becomes more than he is.
    && find / -xdev -type f -perm /6000 -exec chmod a-s {} +

COPY --chmod=0755 join.py /usr/local/bin/join.py

ENTRYPOINT ["/usr/bin/python3", "-I", "-u", "/usr/local/bin/join.py"]
