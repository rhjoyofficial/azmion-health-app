# Old addresses on papers

**When:** the website gets a new address, for example `new.example` instead of `old.example`.
**Why it matters:** every prescription on paper has a square code. It holds the address of the day it was signed, and a pharmacy may open it years later. The signed paper can never be changed. **If the old address dies, every paper of that time looks like a fake.**

## The rule

**Never give an old address back.** Pay for the name as long as prescriptions are kept, and put its renewal date into two calendars. A name that runs out can be bought by anybody, who then shows pharmacies a page that says "this paper is real".

## Steps

1. The old name keeps pointing at our server. Nothing is changed there.
2. The certificate (https) covers the old **and** the new name, and both renew by themselves.
3. In `/etc/dorodi/server.env`: the new address in `APP_URL`, and the old name in `TRUSTED_HOSTS`. There it is only the name, without `https://`, several with a comma between:

   ```
   APP_URL=https://new.example
   SITE_ADDRESSES=https://new.example, https://old.example
   TRUSTED_HOSTS=app,old.example
   ```

   `app` stays there always: the call server calls us by that name. `VITE_REVERB_HOST` gets the new name too.

4. `dc up -d web app horizon scheduler reverb`
5. The old name shows the same pages. Do not send people on by a redirect for `/bn/rx/...` and `/en/rx/...`: the number on the paper is typed in there, and a redirect loses what was sent.
6. Take three real papers: one of this week, one of last year, the oldest you have. Scan each with a phone. You should see the page that checks the paper, with a yes after the six digits of the number are typed in.
7. The same with the company that sends our SMS and with the bank: tell them the new address, **before** step 3. The bank calls us back at an address of ours.
8. Every half year: step 6 once more.

## It says 400 "Bad Request"

The old name is missing in `TRUSTED_HOSTS`, or `https://` stands before it. Our app refuses every name it does not know.

## Never in the logs

The address on the paper opens a page about one patient's medicines. The web server must not write addresses with `/rx/` into its log. After a change of the web server: open one paper, then `grep -c '/rx/' /var/log/dorodi/*.log`. You should see `0`.

## Tried

That only the names in `APP_URL` and `TRUSTED_HOSTS` are served, and that the others are refused, is proven by tests (`TrustedHostsTest`). Not tried: everything with real names, certificates, phones and the log of a web server.
