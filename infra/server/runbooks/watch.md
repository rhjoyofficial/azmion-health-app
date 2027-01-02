# A service has stopped: who says so, and what to do

**When:** an SMS, a mail or a notice says that a service does not work. Or something is dead and nobody was told.
**Time:** ten minutes to know what it is.

## You got a message

1. Can you sign in? Open `System` in the office panel. It says what is red, since when, and who was told. Press "I have seen it", and the messages stop.
2. On the server: `dc ps`. What is not `Up`, or not `healthy`? `dc logs --since 15m <name>` says why.

   | The message names | Container |
   |---|---|
   | the website | `web` (in front) and `app` |
   | the database | `postgres` |
   | the quick memory | `valkey`. Without it nobody can sign in either |
   | the call server | `livekit`, `livekit-valkey` |
   | the workers of the queue, the line for an instant doctor, the look after open calls | `horizon` |
   | the clock of the jobs | `scheduler` |
   | the live connection | `reverb` |
   | the file store | `garage` |
   | the AI service | `ai`, and `horizon`, which asks it |
   | the watch | `watch` |
   | the months ahead in the large tables | none. No restart helps: `dc run --rm owner php artisan core:partitions --months=24` makes them, and it harms nobody. Without its month nothing can be written into the audit log |

3. One restart of that container: `dc restart <name>`. It comes back and stays? Write it down, done. It does not: call the developer. The database is not restarted twice: first read its log, then [restore.md](restore.md).
4. The disk is full (`df -h`)? Then many are red at once. Make room first, restart after that.
5. Two looks in a row have to be good, then one message says that it is over.

## How the watch works

The container `watch` asks every service once a minute. One bad answer is nothing. Two in a row are an alarm, about two minutes after the service died. All admins are told at once, in the app and by mail. For **the call server, the database and the website** the alarm phones get an SMS as well (office panel, "Alarm phones"; an empty list makes the health page red). It is told again after the minutes of the setting `monitoring.repeat_minutes`, until an admin has seen it. What is no dead service but work left lying (a late complaint, no room for films) is told once a day.

**Who can still speak?**

| What died | What that takes away | Who speaks, and how |
|---|---|---|
| call server, live connection, file store, AI, film cutter | nothing that the watch needs | the watch: app, mail, and SMS for the call server |
| the workers (`horizon`) | every message that waits in the queue | the watch sends its own messages itself and needs no worker |
| Valkey | cache, queue, clock, and every sign-in | the watch uses none of them after it has asked. The website is then red too, so the phones ring. Red workers are not told as well: they fall with it |
| the clock (`scheduler`) | all jobs | the watch is not started by the clock |
| the mail company | mail | the notice in the app. No SMS: nobody is in danger |
| the SMS company | SMS | app and mail. The page shows for each SMS that it did not go |
| the website | nobody can read the notice in the app | SMS and mail |
| **the database** | admins, phones, words, settings, the log of messages | the watch keeps a sealed note on the disk (`storage/framework/watch/pocket`), new every minute. It sends SMS and mail from that, 12 rounds at most. Afterwards it writes down what it told |
| a database that takes the question and never answers | the look hangs | after 50 seconds the look is ended and counts as "the database is dead" |
| the watch | everything above | the clock looks after the watch and tells the admins |
| watch and clock, Docker, the whole server, its line to the internet | everything | **only the watcher outside** |

While the app is shut (`art down`) the watch is silent, and it starts counting anew after `art up`.

## The watcher outside

A service on another machine, at another company, that opens two addresses every minute and sends an SMS to two people after two misses. The owner chooses it. It gets no password and no token, and it must be able to say what it expects: the status `200`.

| `/up` | `/bn` | What it means |
|---|---|---|
| 200 | 200 | the server, its address, the certificate, the web server, the app, the database and the cache work |
| 200 | 503 | the app is shut: a release. Longer than an hour? Somebody forgot `art up` |
| 200 | 500 | the app runs, the database or Valkey does not |
| no answer, or 502 | the same | the server, its line, the address, the certificate or the web server: [server-dead.md](server-dead.md) |

**What it cannot see:** calls, recordings, payments, SMS, the workers, the clock, backups, and whether anybody can sign in. Green outside only means that the front door is open. Those are seen by the watch inside. It also cannot see a certificate that runs out in a week, unless it is asked to look at that: switch that on.

Do not let it ask `/api/v1/health`: that needs the secret `HEALTH_TOKEN`, and a secret does not belong at another company.

## Tried

On GitHub in tests, 2 January 2027: two reds, the repeat, the end, each way of telling without worker, cache and database, and `/up` and `/bn` while the app is shut. On a PC the same day, the command itself against our containers: 10 seconds for a look; with no database and with no Valkey it ended well both times. **Not tried:** the container `watch` on a server, a real SMS or mail (no company is chosen yet, so **today nothing but the notice in the app arrives**), and a watcher outside.
