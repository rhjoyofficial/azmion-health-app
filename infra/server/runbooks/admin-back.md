# Bring an admin back

**When:** an admin lost the phone or forgot the PIN, or the account is locked.
**Time:** 5 minutes. Patients notice nothing.

## First: can another admin do it?

- **Locked only:** one other admin is enough. `/admin/staff`, open the person, "Unlock", give a reason.
- **Lost PIN, phone or authenticator:** it takes **two** other admins. One opens `/admin/staff`, the person, and resets the second step. The other one says yes at `/admin/staff-approvals`.
- **The admin still has a recovery code:** they use it at the sign-in, and nobody has to do anything.

So the house needs **three admins**. With two, a lost phone ends here:

## Too few admins are left: by hand on the server

1. **Who is asking?** Call the person back on a number you already had. Somebody who writes at night "I am the admin, let me in" is the usual trick. Better still, a second person from the house is on the line.
2. Look first. This changes nothing:

   ```sh
   docker exec -i dorodi-app-1 php -- admin@example.invalid "lost the phone, called back at 03:10" < infra/server/admin-back.php
   ```

   You should see the mail address, `account locked` or `account active`, the last three digits of the number, and how many other admins work. Put the real mail address and the real reason in: the reason stays in the audit trail for ever.
3. **Ask the person for the last three digits.** They do not match, or that phone is not in their hand now: stop. Somebody may have moved the account to their own number. Call the developer.
4. The same line with `--do` behind the reason:

   ```sh
   docker exec -i dorodi-app-1 php -- admin@example.invalid "lost the phone, called back at 03:10" --do < infra/server/admin-back.php
   ```

   You should see `Done.` All their devices are signed out. The old PIN, the authenticator and the recovery codes are gone.
5. The person goes to `/admin/sign-in` **within one hour**, types the code from the SMS and sets a new PIN. Later than that: step 4 again.
6. They make new recovery codes at once (`/admin/settings/security`) and put them on paper.
7. Next morning: look at `/admin/audit` for `account.admin_brought_back`. There must be one line for what you did and none that nobody knows.

`NOT DONE` and a reason: nothing was changed. `two other admins work` means that the page is the way, not this.

## No SMS arrives

The code comes by SMS, so without the SMS company nobody gets in, this way neither. Look at `art messages:run` and the page of the SMS company first.

## Tried

On a PC with sample data, 1 January 2027: steps 2, 4 and 5, from the locked only admin to the first page of the office, and the refusals (no reason, unknown address). Not tried: on a server, step 7, and an account whose number was changed.

**Known gap:** the code has no way to make the **first** admin of an empty system. See [release.md](release.md), "Before the first start".
