# The server is dead

**When:** nothing answers any more, and a restart at the hosting company does not help. Or the server was stolen or taken over.
**Time:** half a day. Tell the people first, then build.
**You need:** the keys on paper from the safe, the second machine with the copies, the login of the hosting company and of the address (DNS).

## In the first ten minutes

1. Is it really dead? `curl -sS -m 10 https://<our address>/up` from a phone line, not from the office. Look at the page of the hosting company.
2. One restart there. It comes back? Read `dc ps` and the health page, and stop here.
3. **Doctors with a patient on the line:** the duty doctor calls patients by phone. Who has a booking today stands in the SMS list of the SMS company. Without our server nobody else knows.
4. Taken over by a stranger, not dead? Do not restart it. Have the hosting company cut its network and keep the disk. Then [data-breach.md](data-breach.md) at the same time as this page.

## A new server

5. Rent one, as large as the old one or larger, with an encrypted disk, in the same country. Put Docker on it.
6. Fetch the code of **the same version** that ran last. It stands in the release book, not "the newest".
7. From the paper: write `/etc/dorodi/server.env` and `/root/dorodi-backup/pgbackrest.conf`. Every key has to be the old one. A new one opens nothing: [lost-keys.md](lost-keys.md).
8. Bring the store of the copies and the folder of the files over **from the second machine**. They are sealed.
9. `dc up -d garage valkey`, then the files back into their buckets as they are: [restore.md](restore.md), and the long text there, point 5.
10. Build the image of the database (`docker build -t dorodi-postgres-backup:18.7 infra/local/backup`), then [restore.md](restore.md) steps 4 to 7. `stopped at` is the time when the old server took its last request. Not known exactly: take the later time.
11. Before the address points here, ask for our page by the number of the new server:

    ```sh
    curl -sS -m 10 --resolve <our name>:443:<number of the new server> https://<our name>/bn -o /dev/null -w '%{http_code}\n'
    ```

    You should see `200`.
12. Now the address (DNS) gets the number of the new server. The owner does this.
13. The certificate, the numbers in `TRUSTED_PROXIES`, and the lists of allowed numbers at the SMS company, the bank and the mail company change with the server. Forget one, and codes or payments do not arrive.
14. [restore.md](restore.md) steps 8 to 11. Then one test: sign in with a code, one call, one payment of the smallest sum.

## Afterwards

- A new copy on the new server, and the second machine fetches from it.
- Was the old server stolen? All secrets that can be changed are changed: [lost-keys.md](lost-keys.md), "Somebody saw a key".

## What we do not have

- **A second machine that fetches the copies.** Until the owner has rented it, a dead server takes the copies with it, and this page does not help.
- **Anybody who wakes you.** The app cannot say that it is dead. That takes a watcher on another machine, and it has to ask for a real page such as `/bn` **besides** `/up`: `/up` answers also while the app is shut.

## Tried

Nothing of this page as a whole. On a PC only the restore (see there), and that `/up` says 200 while the website says 503.
