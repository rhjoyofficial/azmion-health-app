# Change the secret of the call server

**When:** somebody saw the secret, somebody who knew it left, or once a year.
**Time:** 15 minutes. Do it when no call runs: each restart of the call server ends the calls that run.

Whoever has this secret can enter any call and listen. **Seen by a stranger? Do not wait for a quiet hour,** and read [data-breach.md](data-breach.md) too.

The name and the secret stand at three places, all in `/etc/dorodi/server.env` or a file made from it: the call server (`LIVEKIT_KEYS`), our app (`LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET`) and the recorder. The call server also needs the **name** of the key for its notices (`webhook: api_key:`); `compose.yaml` takes it from `LIVEKIT_API_KEY`.

## Steps

1. Is a call running? `art tinker --execute='echo DB::table("call_sessions")->whereNotNull("gate_opened_at")->whereNull("ended_at")->count();'` You should see `0`.
2. Copy the file first: `cp -p /etc/dorodi/server.env /etc/dorodi/server.env.before`
3. Make a new secret. It goes straight into the file and never onto the screen:

   ```sh
   printf 'NEW_SECRET=%s\n' "$(openssl rand -hex 32)" >> /etc/dorodi/server.env
   ```

4. Give the call server **both** keys, with a new name for the new one. In the value of `LIVEKIT_KEYS` each key has its own line, `name: secret`:

   ```
   devkey: <the old secret>
   key2: <the new secret>
   ```

   Then `dc up -d livekit`. You should see it `Up`. Now both keys open it.
5. Put the new name and secret into `LIVEKIT_API_KEY` and `LIVEKIT_API_SECRET`, take the line `NEW_SECRET` out, and start everything that uses them: `dc up -d app horizon scheduler recorder`
6. Nothing to do by hand: the name under `webhook: api_key:` follows `LIVEKIT_API_KEY` with the next step.
7. Take the old line out of `LIVEKIT_KEYS`, then `dc up -d livekit`.
8. Look: `dc ps livekit` says `Up` and not `Restarting`. The health page shows the call server green. Two people of the house make one test call and hear each other.
9. `shred -u /etc/dorodi/server.env.before`. Write the new secret on the paper in the safe and cross the old one out.

## It does not start

`dc logs --tail 20 livekit` says `api_key is required to use webhooks`: the name under `webhook:` is not one of `LIVEKIT_KEYS`. `LIVEKIT_API_KEY` and `LIVEKIT_KEYS` do not have the same name. Put the right one in and start it again.

Calls connect but never begin: the app still has the old secret. Step 5 again.

## Tried

On a PC, 1 January 2027, with LiveKit 1.14.1: old key only, both keys, new key only. The old one is refused afterwards (401), and a forgotten step 6 really stops the server with the words above. Not tried: the recorder with a new secret, `openssl` and `shred` on the server, and all of it under `dc`.
