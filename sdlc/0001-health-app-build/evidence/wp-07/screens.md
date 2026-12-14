# WP-07 screens beside Figma (plan-WP-07 step 5)

Made by `apps/server/resources/js/pages/auth.browser.test.tsx` (`KIT_RECORD_EVIDENCE=1 pnpm test:browser`): each page rendered in headless Chromium with props that satisfy `types/auth-pages.d.ts`, Light theme, at 1440 and 360 wide, full-page PNG. Main state in bn and en at both widths; extra states in the Figma frame's own language (Website frames bn, Console and Admin frames en) at both widths. Every shot also asserts the page fits its width (no sideways scroll; a wide table may scroll inside its own region). Figma PNGs: `figma/` (index `figma/frames.md`). Name: `<FRAME>-<width>-<locale>[-state].png`; `FREEZE-*` has no frame.

Round 1 = first shots (14 Dec), read beside the Figma PNGs. Round 2 = after the fixes below, shots re-made and read again.

## Fixed in round 2 (code)
- F1 Code steps say **Verify / যাচাই করুন** (WB-14, DC-01, AD-01 all do); the PIN second step keeps **Continue** (WB-16). New word `auth.verify`.
- F2 A wrong code or wrong PIN / authenticator code shows **at the field** (red boxes or dots, words under them, `aria-invalid`), as the Figma validation states do; the alert stays as a screen-reader-only live region so the words are still read out. A wrong recovery code keeps the visible alert (the page comes back on the authenticator field).
- F3 Second step shows where the person is: **"Phone code checked"** and **"Step 2 of 2"** chips (DC-01 done-row, AD-01 chips), and a round icon above the title (lock for the patient PIN, WB-16; shield for authenticator and staff, DC-01 / AD-01). New words `auth.second_step.code_checked`, `auth.second_step.step_of`.
- F4 Admin second step shows **"Required by your role"** with its explanation (AD-01; every admin-surface role is off the CR-05 may-disable list).
- F5 Console and admin sign-in cards end with **"Every sign-in is logged."** (DC-01, AD-01 small print). New word `auth.every_sign_in_logged`.
- F6 Session warning: **Sign out** is an outlined button above the main **Stay signed in** (AD-02 shows outline + primary; was a ghost link).
- F7 Staff and doctor avatar showed **"*"** (initials of the masked phone `*******114`): it now shows the role's first letter (D, S; Bangla ড, স) until WP-09 adds staff names.
- F8 360 px: the authenticator set-up panel pushed **"Copy the key"** 6 px past the edge (key column squeezed beside the QR); the column now wraps under the QR on a phone.

## Done after round 2: the photo panel (owner decision 14 Dec 2026)
- F9 The sign-in pages show the **Figma photo panel from 1024 px** and hide it below (WB-14 sign-in, DC-01 sign-in and second step, AD-01 sign-in and second step, also the AD-02 signed-out notice, which is the admin sign-in page). One kit piece, `kit/auth/sign-in-photo-panel.tsx`, used through `AuthFrame photo`: the form comes first in the page (read first), the panel is drawn on the left. Patient and console: the Figma words on a white card over the photo; admin: dark, white words over the new token `surface-scrim-photo` (night-900 at 72 %, as Figma; white text about 7.5:1 even over a white spot of the photo). Words in bn and en (`auth.photo_panel.*`); the photo has `alt=""`; the credit is a readable line.
- Photos: the image fills of Figma nodes 74:58876 (WB-14), 74:37386 (DC-01), 67:3972 (AD-01), read-only export. Centre-cropped to 4:5 and saved in `apps/server/public/images/sign-in/` as AVIF and WebP, 720 px wide and the largest the source allows (patient 852, console and admin 1064; the sources are 1600x1067 and 1067x1600, so a full 2x of 1440 is not possible). One-off line per file (ImageMagick 7.1.2): `magick <source> -gravity center -crop <w>x<h>+0+0 +repage -resize <W>x<H>! -strip -quality 50 <name>.avif` (WebP: `-quality 72`). Bytes: patient-720 avif 14,525 / webp 18,084, patient-852 18,828 / 22,608; console-720 12,264 / 13,666, console-1064 22,583 / 25,092; admin-720 13,348 / 16,360, admin-1064 25,344 / 30,442.
- `<picture>` with AVIF then WebP sources (`sizes="50vw"`), `width=720 height=900`, `loading="lazy"`, `decoding="async"`. The panel is `display: none` below 1024, so a phone never fetches the photo (browser test: no `/images/sign-in/` request at 360, one AVIF after switching to 1440). First-load page weight (the R16 test, patient layout, bn, 360) stays 612,640 bytes of the 680,000 budget; the photo is not part of it.
- Shots: only the 1440 sign-in shots changed; every 360 shot is byte-identical to round 2. Tests: `sign-in-photo-panel.test.tsx` (jsdom) and the panel checks in `auth.browser.test.tsx` (1440 panel shown with its photo decoded, 360 hidden, other pages have none).
- Still open: Figma names no photographer, only "Unsplash / Pexels", and only AD-01 shows a credit line, so all three panels use AD-01's line; the photographer and the exact source of each photo are unknown (licence check is Joy's). WB-16 (patient second step) also has a photo in Figma but is not in the owner's list, so the patient PIN step stays a centred card. Panel widths are equal halves (Figma: 796, 880 and 620 of 1440). The admin header logo also shows above the panel's logo at 1440 (Figma AD-01 has no header).

## One line per page

| Page | Shots | Figma | Round 1 found | Round 2 fixed | For Joy's eye |
|---|---|---|---|---|---|
| patient/auth/sign-in | WB-14-{1440,360}-{bn,en}[-phone], WB-14-*-bn-{validation,error} | WB-14 | centred card, no photo panel; button "Continue"; wrong code as a top alert; no terms line | F1, F2, F9 | Figma's "by continuing you accept the terms" line not added (decision 36 takes consent by explicit tick); error card with "Code E-SMS-502" reference not built (no such reference codes) |
| patient/auth/forgot-pin | WB-14-*-forgot-pin | none (WB-14 family) | fits, words right | - | no Figma frame |
| patient/auth/sign-up-consent | WB-15-*, WB-15-*-bn-validation | WB-15 | full document text inline instead of two links; name field is on the details step; tick 2 is optional (offers) | - | decision 36 order and ticks stand (Figma ticks both terms and recording as required, and puts the name here); Figma's clipped consent line is a Figma fault, ours wraps |
| patient/auth/sign-up-details | WB-15-*-details | none | fits | - | no Figma frame |
| patient/auth/renew-consent | WB-15-*-renew | none (WB-15 re-consent variant) | fits | - | no Figma frame |
| patient/auth/second-step | WB-16-*, WB-16-*-bn-{validation,locked} | WB-16 | no lock icon, no progress, wrong PIN as top alert | F2, F3 | 6 PIN dots (decision 10; Figma 4); no "remember this browser 30 days" tick (C10 trusts the device at every completed sign-in); lock minutes are the server's (Figma 15 here, 30 on AD-01) |
| patient/settings/security | WB-27-*, WB-27-*-bn-validation | WB-27 (security card) | security only, no family / perks cards; mismatch shows at the field | - | family and perks cards are WP-08; the language switch and SMS reminder switch of WB-27 card 2 are not WP-07 |
| patient/home | WB-27-*-bn-home | none | placeholder state block | - | until WP-08 / WP-10 |
| console/auth/sign-in | DC-01-*-phone | DC-01 | centred card, no photo panel | F1, F5, F9 | - |
| console/auth/second-step | DC-01-*, DC-01-*-en-{validation,error} | DC-01 | no step-1 done row, button "Continue", wrong code as top alert | F1, F2, F3, F5, F9 | no "Use PIN instead" (R6: a TOTP user is never offered the PIN); "Change" number lives on the code step |
| console/auth/set-pin | DC-01-*-set-pin | none | fits | F5 | no Figma frame |
| console/settings/security | DC-30-*, DC-30-*-en-role-required | DC-30 | security tab only (no profile, fee, language, fingerprint); avatar "*" | F7 | profile tab and fingerprint switch are later WPs (WP-19 / WP-33); our role-required pill is the primary badge with a shield, Figma's is grey |
| console/home | DC-30-*-en-home | none | placeholder state block | F7 | until WP-19 |
| session ended (console) | DC-32-* | DC-32 | dialog "You were signed out" with one "Sign in again" button over the page | - | Figma's "draft saved" notice needs prescriptions (later WP); the inline phone field is not built: Sign in again goes to the sign-in page; title follows the glossary ("You were signed out"), Figma says "Your session ended" |
| admin/auth/sign-in | AD-01-*-step1, AD-01-*-en-choose-account | AD-01 (step 1 card) | centred card, no dark photo panel | F1, F5, F9 | the number shows masked |
| admin/auth/second-step | AD-01-*, AD-01-*-en-{validation,error-locked} | AD-01 | no chips, no "required by your role", button "Continue" | F1, F2, F3, F4, F5, F9 | no "Use my staff PIN instead" (R6); Figma's "3 tries left" is not shown on staff surfaces (R3) |
| admin/auth/set-pin | AD-01-*-en-set-pin | none | fits | F5 | no Figma frame |
| admin/auth/enrol | AD-01-*-enrol | none | 360: "Copy the key" past the edge | F8, F5 | no Figma frame; the sample QR in the shot is a stand-in picture |
| session timeout (admin) | AD-02-*-warning, AD-02-*-signed-out, AD-02-*-en-signed-out-notice | AD-02 | Sign out was a ghost link; buttons stacked, Figma side by side | F6 | the page stays visible behind the scrim (Figma: dark scrim only); title "Are you still there?" + "Your session ends in 2 minutes" (glossary) instead of a live "1:58" countdown |
| admin/home | AD-03-* | AD-03 | roles card only; avatar "*" | F7 | welcome line, stat tiles and "Your menu" list are WP-09; Figma's "Sandbox" chip and search are WP-09 shell |
| admin/settings/security | AD-03-*-security | none (AD-03 shell) | TOTP recommended banner shows (C-17) | F7 | no Figma frame |
| dev/messages | AD-61-*, AD-61-*-en-empty | AD-61 | own dev frame (not the admin shell); no status, channel filter chips or pager; Search button sits low beside the field hint | - | developer-PC page only (R22); status, filters and paging belong to the real message log of a later WP; the Search button alignment is cosmetic |
| website/freeze | FREEZE-*-confirm, FREEZE-*-bn-done | none | fits | - | no Figma frame |

## Known Figma faults, recorded and not copied
- No 360 (or 390) frame, no Night frame, no bn/en pair: our 360 shots have nothing to match; only fit and reading order were checked.
- WB-15: the second consent line is cut at the right edge of the 1440 frame.
- Lock minutes differ between frames (15 on WB-16 and DC-01, 30 on AD-01): the code shows the server's minutes (`problem.minutes`).
- WB-16 and WB-27 draw a 4-digit patient PIN: decision 10 is 6 digits.

## Seen in passing, outside WP-07 (WP-06 kit)
- Website top bar: the low-data switch renders as a tiny mark before "কম ডেটা" at 1440, and the bar has no "Sign in" link or "Book a doctor" button on these pages (Figma has both).
- Bangla digit mode (`prefs.digits = bangla`): digits written inside the words ("6 সংখ্যার") stay Latin while interpolated numbers turn Bangla, and times read "১০:০০ am".
- 360: the console and admin sign-in header wraps the language switch onto a second line.
