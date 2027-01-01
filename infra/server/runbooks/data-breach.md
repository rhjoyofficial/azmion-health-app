# Data was seen or taken

**When:** somebody saw, copied or changed data of patients who should not have. Also when you only suspect it, and also when it was one of us.
**The first hour counts. The 72 hours begin now,** not when you are sure. Write the time down.

Do not write names of patients into chats or mails while you work on this. Use the number of the incident.

## The first hour: stop it, and keep the traces

1. Write down: what was seen, by whom, when, and who told you.
2. Shut the way in, as small as possible:
   - One login: `/admin/staff` or the page of the account, "Lock". It ends all its sessions at once.
   - A link or a share: take it back on its page.
   - A secret: [lost-keys.md](lost-keys.md), "Somebody saw a key".
   - You do not know how they came in, or it goes on: `art down --retry=60; dc stop horizon scheduler reverb`. Before that, see who is in a call. The duty doctor phones them.
3. **Delete nothing and restart nothing** that was broken into. What is in the memory is gone after a restart. Have the hosting company make a picture of the disk.
4. Keep the logs, they are thrown away by themselves:

   ```sh
   mkdir -p /root/breach && chmod 700 /root/breach
   for c in $(docker ps --format '{{.Names}}' | grep '^dorodi-'); do docker logs -t "$c" > "/root/breach/$c.log" 2>&1; done
   cp -a /var/log/dorodi /root/breach/
   ```

5. Was our own trail changed? `art audit:verify-seals` and `art prescriptions:verify`. You should see `verified`. Anything else is a part of the breach.
6. Write the incident in the app: `/admin/incidents/new`, kind "privacy". The app is shut: on paper, and into the app later.
7. Call the owner, then the lawyer. Their numbers stand on the paper in the safe.

## The first day: whom does it concern

8. `/admin/audit`: search for the account and the time. It shows what they opened and changed. Each look at a health record has its own line.
9. Make the list: how many people, which kind of data (number only, health, pictures, recordings, payments), since when, is it still out there.
10. Nobody tells anything to the press or on Facebook but the owner.

## Within 72 hours: who is told

The 72 hours are **our own goal** (`spec/03`, P9). The law asks for a notice to the Authority; its form and its time were not fixed when this was written. **The lawyer confirms both, and this page is changed then.**

| Who | By whom | What |
|---|---|---|
| The Authority for personal data | the lawyer | what, when, how many, what we did, whom to ask |
| The patients it concerns | the medical lead and the owner | what of theirs was seen, what they should do now, whom they can call. In Bangla, short, without excuses. By phone when it is about health |
| The doctors it concerns | the medical lead | the same |
| The bank, the SMS company, the hosting company | the owner | only when their part is in it |
| The police | the owner, with the lawyer | when it was a crime |

Not known yet is no reason to wait: tell what you know, and say when you tell the rest.

A text to patients says: what happened, which of **your** data, what we did, what you can do, a number to call. It never says "your data is safe" when nobody knows that.

## Afterwards

- Open the app only when the way in is shut and somebody else has looked at it: `dc up -d`, then `art up`.
- Close the incident in the app with what was learned, and one thing that will be different, with a name and a date.
- `/root/breach` holds data of patients. It goes to the lawyer, sealed, and is deleted when the lawyer says so.

## Tried

On a PC, 1 January 2027: `art down`, `audit:verify-seals` and `prescriptions:verify`, all on sample data without seals of past days. Not tried: everything else. The texts to patients and the notice to the Authority are not written yet; that is work for the lawyer **before** the first patient.
