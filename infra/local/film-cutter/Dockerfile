# The film cutter (plan-WP-23 decision 5): Debian's ffmpeg 7.1.6 and one script, for the service `film-cutter` of compose.yaml.
# Versions are pinned; change them only through a CR. ffmpeg comes from Debian's security channel, so building this image again
# (every month) brings the repairs of the same version; a build that would bring another version stops here.
# ffmpeg with libx264 is under the GPL: a program of its own on our server, given to nobody, never packed into an app.
FROM debian:trixie-20261218-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg \
    && rm -rf /var/lib/apt/lists/* \
    && ffmpeg -version | grep -q '^ffmpeg version 7\.1\.6-' \
    # Nobody in here becomes more than he is.
    && find / -xdev -type f -perm /6000 -exec chmod a-s {} +

COPY --chmod=0755 cut.sh /usr/local/bin/cut.sh

ENTRYPOINT ["/usr/local/bin/cut.sh"]
