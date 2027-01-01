# The web server in front: Caddy with one module more, which sorts what comes in on port 443 by its name (plan-WP-25 decision 26): one name
# belongs to the call server, for patients whose phone company lets nothing but https through.
# No digest on purpose: the monthly `dc build --pull` brings the repairs of Alpine. Another version only through a CR.
FROM caddy:2.11.9-builder-alpine AS made
RUN xcaddy build v2.11.9 --with github.com/mholt/caddy-l4@v0.1.3 --output /caddy

FROM caddy:2.11.9-alpine
COPY --from=made /caddy /usr/bin/caddy
COPY Caddyfile /etc/caddy/Caddyfile
COPY down.html /srv/down.html
CMD ["caddy", "run", "--config", "/etc/caddy/Caddyfile", "--adapter", "caddyfile"]
