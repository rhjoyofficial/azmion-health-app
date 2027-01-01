# Ports and firewall

For the person who sets up the server. Nothing here runs by itself. Keep a second connection to the server open while you change a firewall.

| Port | Who listens | From where |
|---|---|---|
| 443 TCP | web server in front: website, app, live line, signs of calls, calls hidden in https | everybody |
| 80 TCP | the same; sends people on to https and proves our name to the company of the certificates | everybody |
| 22 TCP | SSH, with keys only | the addresses of the people who may |
| 7882 UDP | call server, sound and pictures. **Shut** as long as `CALLS_UDP_BIND` is `127.0.0.1` | everybody, once it is opened |

Nothing else. Database, Valkey, file store, AI, PDF, recorder and the app itself have no port outside Docker.

- **Use the firewall of the hosting company first.** Docker opens its own ports past `ufw`: a port that Docker publishes is open even when `ufw` says no.
- **7882 UDP is a choice.** Shut, all calls go through 443 over TCP: it works nearly everywhere, but on a weak line pictures freeze sooner. Open, calls are better, and 443 stays the way out for phones that let nothing else through.
- **No IPv6 address (AAAA) for our names** until it was tried: through Docker all IPv6 visitors can look like one, and the limits on sign-ins would hit them all.
- **Containers and the machine itself.** A container without a way out may still reach programs that listen on the machine. Rule: what comes from the networks of Docker may not open a connection to the machine, except answers. Then try it from `dc exec ai` (runbooks/release.md, B6).
- **Names** that must point here: the website, `CALLS_NAME`, `TURN_NAME`, and every old address of the website.

Look from another machine afterwards, with a port scan: 80, 443, perhaps 22, and nothing more.
