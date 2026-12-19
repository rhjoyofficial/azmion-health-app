# WP-07 Figma reference frames

Source: Figma file `ZwupI8SFRsgTUa8nXdtSSp` (Dorodi), read-only. Pulled 14 Dec 2026 with get_metadata + get_screenshot (maxDimension 1600, so every frame is at 1x).

Variant note: none of these 11 screens has a 360 (or 390) wide frame, a Night frame, or a separate bn/en pair on its page. Each screen has one 1440 Light frame plus small state cards (640 wide on Website and Doctor Console, 420 wide on Admin). The Website frames are drawn in Bangla; the Doctor Console and Admin frames are drawn in English. AD-03 has 8 role variants (Admin, Approver, Operations staff, Finance staff, Content editor, Medical lead held by Admin, Partner user, Health worker); only the Admin one was saved.

## Frames saved (24)

| Code | Node id | Frame name | Size | File |
|---|---|---|---|---|
| WB-14 | 74:58845 | WB-14 · Sign in / sign up (phone and code) | 1440x900 | WB-14-1440-light.png |
| WB-14 | 74:58912 | WB-14 · state: validation | 640x480 | WB-14-640-state-validation.png |
| WB-14 | 74:58941 | WB-14 · state: error | 640x480 | WB-14-640-state-error.png |
| WB-15 | 74:58968 | WB-15 · Sign-up consent, two ticks | 1440x900 | WB-15-1440-light.png |
| WB-15 | 74:59045 | WB-15 · state: validation | 640x480 | WB-15-640-state-validation.png |
| WB-16 | 74:59057 | WB-16 · Second step: account PIN on a new browser | 1440x900 | WB-16-1440-light.png |
| WB-16 | 74:59122 | WB-16 · state: validation | 640x480 | WB-16-640-state-validation.png |
| WB-27 | 76:19730 | WB-27 · Account, family and settings | 1440x900 | WB-27-1440-light.png |
| WB-27 | 76:19939 | WB-27 · state: validation | 640x480 | WB-27-640-state-validation.png |
| DC-01 | 74:37371 | DC-01 · Sign in and second step | 1440x900 | DC-01-1440-light.png |
| DC-01 | 74:37447 | DC-01 · state: validation | 640x480 | DC-01-640-state-validation.png |
| DC-01 | 74:37481 | DC-01 · state: error | 640x480 | DC-01-640-state-error.png |
| DC-30 | 74:29488 | DC-30 · Settings | 1440x900 | DC-30-1440-light.png |
| DC-30 | 134:7474 | DC-30 · state: required by your role (CR-05) | 640x480 | DC-30-640-state-role-required.png |
| DC-32 | 74:29730 | DC-32 · Session expired dialog, draft kept | 1440x900 | DC-32-1440-light.png |
| AD-01 | 67:3971 | AD-01 · Staff sign in and second step | 1440x900 | AD-01-1440-light.png |
| AD-01 | 67:4050 | AD-01 · state: step 1, phone and code | 420x356 | AD-01-420-state-step1.png |
| AD-01 | 67:4080 | AD-01 · state: validation | 420x226 | AD-01-420-state-validation.png |
| AD-01 | 67:4103 | AD-01 · state: error, locked | 420x273 | AD-01-420-state-error-locked.png |
| AD-02 | 67:4113 | AD-02 · Session timeout (warning) | 1440x900 | AD-02-1440-light-warning.png |
| AD-02 | 67:4326 | AD-02 · Session timeout (signed out) | 1440x314 | AD-02-1440-light-signed-out.png |
| AD-03 | 67:4342 | AD-03 · Role home (Admin) | 1440x900 | AD-03-1440-light-admin.png |
| AD-61 | 74:44952 | AD-61 · Message log | 1440x900 | AD-61-1440-light.png |
| AD-61 | 74:45329 | AD-61 · state: empty | 420x294 | AD-61-420-state-empty.png |

## What each screen shows

### WB-14 Sign in / sign up (phone and code)
- Website top bar: Dorodi logo, nav (ডাক্তার খুঁজুন, কীভাবে কাজ করে, সুবিধা, ডাক্তারদের জন্য, সাহায্য), "English" language link, "সাইন ইন" link, "ডাক্তার বুক করুন" button.
- Split layout: left half photo with a white caption card ("ঘরে বসেই রেজিস্টার্ড ডাক্তার" / no password, only your mobile number); right half the form.
- Form in order: heading "সাইন ইন বা নতুন অ্যাকাউন্ট", line "একই ধাপে দুটোই হয়। নম্বরে 6 সংখ্যার কোড পাঠাব।", label "মোবাইল নম্বর", +880 prefix field, hint "কোড পাঠানো হয়েছে", six single-digit code boxes, resend timer "কোড আবার পাঠান 0:45".
- Primary button "যাচাই করুন" (Verify), full width; small print below about terms and privacy, consent asked on the next step for new users.
- States: validation = all six boxes red, "কোডটি ভুল। আর 2 বার চেষ্টা করা যাবে।"; error = "কোড পাঠানো যায়নি" card with network hint, button "আবার চেষ্টা করুন", reference line "Code E-SMS-502 · date time".

### WB-15 Sign-up consent, two ticks
- Same top bar and split layout; photo caption "পরিবারের সবার জন্য এক অ্যাকাউন্ট".
- Form in order: heading "শুরু করার আগে", line asking consent on two things, label "আপনার নাম" with a filled name field.
- Two checkboxes, both ticked: (1) read and accept terms and privacy policy; (2) call is recorded and the AI helper writes notes for the doctor.
- Two text links "শর্তাবলি পড়ুন" and "গোপনীয়তা নীতি", then primary button "অ্যাকাউন্ট খুলুন" (Open account).
- State: validation = unticked red checkbox with "কল রেকর্ড ও AI সহকারীর সম্মতি দিন। এ ছাড়া ডাক্তারের কল করা যায় না।"
- Design defect: the second consent label runs past the right edge of the 1440 frame and is clipped; the build should wrap it.

### WB-16 Second step: account PIN on a new browser
- Same top bar and split layout; photo caption "আপনার অ্যাকাউন্ট নিরাপদ রাখি".
- Form in order: lock icon, heading "নতুন ব্রাউজার", line "first sign-in on this browser, enter your 4-digit account PIN", four PIN dots (2 filled), hint "আগে যে PIN দিয়েছিলেন".
- Checkbox "এই ব্রাউজার 30 দিন মনে রাখুন" (unticked by default).
- Primary button "চালিয়ে যান" (Continue); link "PIN ভুলে গেছেন?" below.
- State: validation = four red dots, "PIN ভুল। আর 2 বার চেষ্টা করা যাবে, তারপর 15 মিনিট অপেক্ষা।"

### WB-27 Account, family and settings
- Signed-in patient top bar: logo, nav (হোম, ডাক্তার বুক, আমার কনসাল্ট, রেকর্ড, প্রেসক্রিপশন), bell, account pill "RK রহিমা (আপনি)".
- Heading "অ্যাকাউন্ট ও সেটিং" with name and phone; three cards side by side.
- Card 1 "পরিবার": three member rows with avatar initials, relation, age and a badge (প্রাপ্তবয়স্ক / নির্ভরশীল / দেখাশোনাকারী), outline button "সদস্য যোগ করুন".
- Card 2 "নিরাপত্তা ও ভাষা": language toggle বাংলা / English, row "অ্যাকাউন্ট PIN বদলান", switch "কলের আগে SMS মনে করিয়ে দিন" (on), signed-in devices list (Chrome · Windows marked "এখন"; Dorodi app · Android with "সরিয়ে দিন").
- Card 3 "ক্রেতা সুবিধা": Bionic and Bor de Guna buyer discount text, outline button "সুবিধা দেখুন", link "সাইন আউট".
- State: validation = "নতুন PIN আবার দিন", four red dots, "দুটি PIN মেলেনি। আবার একই 4 সংখ্যা দিন।"

### DC-01 Doctor sign in and second step
- Header: Dorodi logo + "Doctor console", language pill বাংলা / EN (EN selected). Split layout: left photo with caption card "FOR BMDC REGISTERED DOCTORS / See patients from Barguna to Dhaka...".
- Right side in order: heading "Sign in", line "No password. A code to your phone, then your authenticator app or PIN.", green done-row "Step 1 · Phone code, 01711-000000 · verified" with "Change".
- Step 2 card: shield icon, "Enter your authenticator code", six code boxes, link "Lost your phone? Ask an admin to reset.", primary button "Verify".
- Below the card: link "Use PIN instead", small print "Signing in from a new browser? We also ask for your PIN. Every sign-in is logged."
- States: validation = six red boxes, "This code is wrong. 2 tries left." + Verify; error = "Sign-in paused for 15 minutes", too many wrong codes, call the doctor helpdesk, button "Try again", ref "Code E-AUTH-429".

### DC-30 Doctor settings
- Console shell: left sidebar (Today, Queue 4, Schedule, Consults, Prescriptions, Inbox 4, My videos, Earnings, Settings active), doctor card at the bottom; top bar with search, "Online for calls" pill, bell, avatar.
- Tabs: Profile (active), Language, Two-step sign-in, Devices 2.
- Profile card: photo + "Change photo", "Name on prescriptions" and "Bangla name" fields ("Must match BMDC. Admin checks changes."), "About you" textarea with 79/500 counter, locked note on fees set by admin, "Console language" toggle English / বাংলা.
- Two-step card: "Two-step sign-in is on" switch, Authenticator app switch, Console PIN as backup switch (6 digits, change every 90 days), Fingerprint to sign prescriptions switch (off).
- Devices card: this device (Chrome on Windows, "This device") and Dorodi Doctor app (Android, "Sign out"), outline button "Sign out of all other devices".
- State (CR-05, labelled Partial): the two-step switch is replaced by a grey pill "Required by your role" because the account also holds duty supervisor; method switches stay editable.

### DC-32 Session expired dialog, draft kept
- Background: the prescription screen (consultation note SOAP column, prescription draft, care plan and "Sign and send" panel) dimmed behind a modal.
- Modal in order: clock icon, heading "Your session ended", "You were away for 30 minutes, so we signed you out to protect patient data."
- Green notice: "Your draft for Rahima Begum is saved: SOAP notes, medicines and advice. Nothing was sent."
- Phone field (+880, prefilled 01711-000000), hint "We send a code, then ask for your authenticator code", primary button "Sign in again" (right aligned).
- No close button and no second action in the modal.

### AD-01 Staff sign in and second step
- Split layout: left dark-tinted photo with logo, "Staff sign in", "For operations, finance, content, medical lead, partners and health workers. Every action is logged.", photo credit line.
- Right card in order: heading "Second step", chips "Phone code checked" and "Step 2 of 2", "Signed in as 01711-000000 (Nadia Rahman, operations)", chip "Two-step: required by your role" with the note that staff can not turn it off (two_step.roles_may_disable).
- Inner card: "Enter your authenticator code", six code boxes, link "Lost your phone? Ask an admin to reset.", primary button "Verify"; below it link "Use my staff PIN instead" and a mono note "Sample mode: phone codes appear in the message log (AD-61)."
- State step 1: "Phone number" with +880 field, "We send a 6 digit code to this number.", six code boxes, "Resend code in 0:45", button "Continue".
- State validation: six red boxes, "Wrong code. 3 tries left."; note that the field shakes once, the code clears, focus stays.
- State error, locked: red alert "Sign-in locked for 30 minutes ... try again at 11:12, or ask an admin to reset your second step"; settings pin.max_attempts = 5, pin.lock_minutes = 30.

### AD-02 Session timeout
- Warning frame: full dark scrim (no page visible behind it) with a centred white dialog.
- Dialog: calendar icon, "You will be signed out in 1:58", text about 28 idle minutes and the 30 minute limit (sessions.staff_idle_minutes).
- Two buttons: outline "Sign out" (left) and primary "Stay signed in" (right).
- Signed-out frame (1440x314): centred card with logo, "You were signed out", session ended after 30 minutes, sign in again with phone code and second step, primary button "Sign in again".

### AD-03 Role home (Admin)
- Admin shell: sidebar "ADMIN PANEL" (Dashboard active, Operations, Doctors, Finance, Medical lead, Services and perks, Content, Settings, Reports, Audit and system), user card "Rafiq Hasan / Admin" with sign-out icon; top bar with search, "Sandbox" chip, bell, avatar.
- Amber banner "SAMPLE DATA · Sample mode is on. Test logins and test data only. No real patient."
- "Welcome, Rafiq Hasan" / "Signed in as Admin. Your menu shows only what this role may do." with outline button "Switch role".
- Four stat tiles: Open tasks 14 (3 due today), Consults today 128 (+12%), Staff online 9 of 15, System health OK (4 of 4 services).
- "Your menu" card (10 items for this role, list rows with chevrons) and "Roles you hold" card with radio choices Admin (super) / Medical lead (held by Admin, CR-02) and the note that menu and server checks follow the picked role.

### AD-61 Message log
- Same admin shell, "Audit and system" active. Heading "Message log", "Every SMS, push and email sent, with delivery status. Text bodies are hidden by default."
- Toolbar: "Search by phone", filter chips SMS (selected), Push, Failed, outline "More filters", text "Clear".
- Table columns (sortable): checkbox, To (number + template purpose), Template, Status chip (Delivered green / "Failed: no device" red), Sent, Channel. The third row is a "Sign-in code" SMS.
- Footer: "Showing 1 to 3 of 5,880", "20 per page" select, pager 1 2 3 ... 294.
- State empty: folder icon, "No messages", "Sent messages show here."

## Differences worth checking against the build
- Lock rules differ by surface: WB-14 and WB-16 say 2 tries left then 15 minutes; DC-01 pauses for 15 minutes; AD-01 says 3 tries left and locks for 30 minutes (pin.max_attempts 5, pin.lock_minutes 30).
- PIN length differs: patient account PIN is 4 digits (WB-16, WB-27); doctor console PIN is 6 digits (DC-30).
- AD-01 step 1 shows the number as "1711-000000" after +880, while every other frame shows "01711-000000".
