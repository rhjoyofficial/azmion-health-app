# Runbooks: what to do when something breaks

One page for each case. Read the first two lines, then do the steps in order. Do not skip a step because it looks harmless.

| What you see | Page |
|---|---|
| A new version has to go out, or the last one was bad | [release.md](release.md) |
| Data is lost or wrong, the database has to come back from a copy | [restore.md](restore.md) |
| The server does not answer at all, or is gone | [server-dead.md](server-dead.md) |
| A password or key is lost, or somebody saw one | [lost-keys.md](lost-keys.md) |
| Somebody saw or took data of patients who should not | [data-breach.md](data-breach.md) |
| A message says that a service has stopped, or nobody hears of one that has | [watch.md](watch.md) |
| No admin can sign in (`art admin:back`) | [admin-back.md](admin-back.md) |
| A new system has no admin yet (`art admin:first`) | [release.md](release.md), step B9 |
| Files stay on "is being checked", the line `scanner` of the health page is red | [scanner.md](scanner.md) |
| The secret of the call server has to change | [call-server-secret.md](call-server-secret.md) |
| The website gets a new address, old prescriptions are still on paper | [old-addresses.md](old-addresses.md) |

## Before every page

Sign in on the server, become root, and type this once. Every page uses these two words, `dc` and `art`.

```sh
cd /srv/dorodi
dc()  { docker compose -p dorodi --env-file /etc/dorodi/server.env -f infra/server/compose.yaml "$@"; }
art() { docker exec dorodi-app-1 php artisan "$@"; }
dc ps
```

You should see a list of containers, most of them `Up` and `healthy`. The list is empty? You are on the wrong machine or in the wrong folder.

- The code lies in `/srv/dorodi`, the secrets in `/etc/dorodi` (only root can read it), the key of the copies in `/root/dorodi-backup`.
- Never type a secret into a chat, a mail or a ticket. Not even half of one.
- Write down what you do, with the time. Somebody asks for it later.
- Stuck for more than 30 minutes while patients wait: call the developer and the owner. Their numbers stand on the paper in the safe, not here.

## How sure is this

Each page ends with "Tried". It says which steps were really run on a PC and which were not. **Nothing here has run on the real server yet**, and `infra/server/compose.yaml` was tried on a PC only. Whoever walks a page for the first time there corrects it the same day.
