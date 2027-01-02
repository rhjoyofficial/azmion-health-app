# A key is lost, or somebody saw one

**Two different cases.** Lost: we cannot open our own data any more. Seen: somebody else can. Find out first which one it is.
**Never** make a new key "to try it". With a wrong key the app writes new data that the old key cannot open, and then both are needed for ever.

All keys stand in `/etc/dorodi/server.env`, the one of the copies in `/root/dorodi-backup/pgbackrest.conf`, and all of them on paper in two safes.

## Lost

1. Shut the app, so that nothing new is written: `art down --retry=60; dc stop horizon scheduler`
2. Look in this order: the paper in the safe, the paper at the second place, the password safe of the owner, the old server if its disk still turns.
3. Found: put it back exactly, `dc up -d`, `art up`. Then one sign-in, one prescription opened, one picture opened.
4. Not found: the table says what is gone. Call the developer before anything else.

| Key | Without it |
|---|---|
| `APP_KEY` | **Every sealed column and every file is gone for good**: names, phone numbers, vault, papers, recordings. Nobody can help, no company and no developer. |
| The key of the copies (`pgbackrest.conf`) | The copies of the database are worthless. The living system works. Make a new store with a new key **the same day** (`setup.sh`, then a whole copy), and keep the old store for the day the key turns up. |
| `BLIND_INDEX_KEY` | Nobody is found by phone number, so nobody can sign in. The numbers are still there under `APP_KEY`. The developer has to work the index out again; **there is no command for that yet**. Recovery codes of the staff are gone. |
| `PIN_PEPPER_KEY` | No PIN fits. Put a new key in (32 characters or more). Patients set a new PIN with "Forgot PIN" and an SMS. Staff come in with a recovery code, or by [admin-back.md](admin-back.md) and then through the admin. |
| `AUDIT_HMAC_KEY` | The audit trail stays readable and its seals still hold. Old sealed values in it can no longer be compared with a name or number. Put a new key in, note the day. |
| `RX_SEAL_SECRET` | Old papers can still be checked, because their public part stays in the code. New prescriptions cannot be signed until a new pair is made ([release.md](release.md), step B4). |
| Everything else | SMS, mail, bank, file store, Valkey, Reverb, LiveKit, AI, health token: ask for a new one or draw one, put it in, `dc up -d`. Nothing is lost. For LiveKit: [call-server-secret.md](call-server-secret.md). |

## Somebody saw a key

Act as if it was used. Also do [data-breach.md](data-breach.md), from the same minute.

1. **How did they get it?** From the server: shut the way in first. Otherwise they read the new one too.
2. Change first what opens something from outside: the secrets of the SMS company, the bank, the mail, the call server, the file store, the login of the server.
3. **`APP_KEY`:** draw a new one, and put the old one behind it, so that old data still opens:

   ```
   APP_KEY=base64:<new>
   APP_PREVIOUS_KEYS=base64:<old>
   ```

   `dc up -d app horizon scheduler reverb`. New data is sealed with the new key. **A new `APP_KEY` never removes the old one: the old one has to stay there**, because nothing seals the old data again today (a known limit, `plan-WP-26.md`). Take it out, and every older name, number, paper and file is shut. When somebody has seen the key, call the developer at once: the command that seals the old data again (`keys:reseal`) is then built first, before anything else. Only when that command finds nothing left may the old key leave the server; the paper in the safe stays, because older copies need it. Whoever has an old copy **and** the old key can read it still: that cannot be undone, and the lawyer has to know it.
4. **`RX_SEAL_SECRET`:** somebody can make papers that look like ours. A new pair at once. The line of the old public part stays in the code, else no old paper can be checked. Talk to the medical lead about papers signed since that day.
5. **`BLIND_INDEX_KEY` and `PIN_PEPPER_KEY`:** dangerous only together with a copy of the database. Was that taken too: change the pepper (all PINs are set anew) and call the developer about the index.
6. Write the new keys on paper at both places, and cross the old ones out. Do not throw the old `APP_KEY` away.

## Twice a year

Two people open both safes, and read every key aloud against the server. They write the day on the paper. A key that nobody can read is a lost key.

## Tried

On a PC, 1 January 2027: text that was sealed with an old `APP_KEY` opens again with a new one when the old one stands behind it. What the table says about the other keys was read in the code. Not tried: a change of any of them on a system with data.
