# WP-10 screens beside Figma, and the usability checklist (plan-WP-10 round 3 step 2, decision 34)

Made on 25 Dec 2026 from the **served app** of `wp/12-r4-join` (a708a9db, production build, PHP's own server in a container of its own, a fresh database with the sample), not from props of a test: real reads, the real doctor directory, the real pictures. Headless Chromium, full page, JPEG. 14 pages, each in 7 looks, and the open phone menu in 3: 101 pictures in `screens/`. Name: `<PAGE>-<width>-<language>[-look].jpg`.

- 1440: Bangla Light, English Light, Bangla Night.
- 390: Bangla, English, Bangla with low data. 360: Bangla with large text (130 %).
- Figma: `figma/`, index and the list of differences in `figma/frames.md`. Drawn are nine pages at 1440 and three at 390, all Bangla and Light. The other looks and the pages without a frame (legal list, consent texts, videos, not found) were read for fit, order and words only.
- Where Figma and the plan differ, the plan and the lead decisions G1 to G12 win (plan-WP-10, "Lead decisions").
- `screens/checklist.json`: what the browser measured on each of the 98 page views. In all 98: one main heading, no sideways scroll, nothing past the edge, no script error, the language link in the bar and in sight.

Rounds. Round 1 was made page by page while the pages were built (23 Dec, parts E1, E2, KF and V in `parts/`); its pictures were read then and lie outside the repo. Round 2 is this one, on the joined branch with the real directory; every picture was looked at. The owner has not looked at them yet.

## Findings of round 2 (R2-n)

| # | Where | Found | Outcome |
|---|---|---|---|
| R2-1 | one video, 360 px, large text | the titles of "More videos" stopped after two short lines ("নমুনা: রক্তচাপ...") and could not be told apart. Decision 34 allows no cut text at 130 % | Repaired, seen red first and green after (`verify-WP-10.md`, section 10): with large text a title takes all its lines. The picture `VIDEOS-one-360-bn-large.jpg` was taken again after the repair |
| R2-2 | footer, phone | the one-word link "সুবিধা" / "Perks" is 44 px high but only 35 / 43 px wide | Repaired on 26 Dec: every link of the footer is at least 44 px wide and high, at every width |
| R2-3 | every page, 360 px, large text | the bar shows the mark without the name | Kept, on purpose: language and menu need the room; the name is there for a screen reader and in the footer |
| R2-4 | video list, 390 and 360 px | the last one or two covers are grey in the picture | Not a fault of the page: a cover is asked for when it comes near, and the script scrolled too fast. With a slow scroll all eleven covers loaded (25 Dec). The two pictures were not taken again |
| R2-5 | doctor list and strip, Bangla | the names of the doctors are in English letters, some with the "নমুনা" tag on a second line | Kept. A doctor has one name for both languages (`doctors.full_name`), so real doctors too will stand on the Bangla pages as they wrote their name. A Bangla name beside it would be new work: a question for the owner |
| R2-6 | low data, Bangla | the taka sign and some letters look different | Kept: low data uses the font of the device (decision 32), here the one of this PC |

## One line per page

| Page | Figma | Beside the drawing | For the owner's eye |
|---|---|---|---|
| WB-01 home | 1440, 390 | hero, red strip, steps, doctors, perks, app band and questions as drawn. Services, videos and blog are more than drawn; prices, "why" and the story are not fixed parts (G2) | two app buttons with "Coming soon" where Figma has one "Get the app" (CR-20); three ticks under the hero and the chip "about 10 minutes" left out (G9) |
| WB-02 services | 1440 | one section for each service, as decision 20 says; Figma draws six cards with photos and prices | the page looks plain with the sample text; photos and more words come from the editor. No button stands on the page itself |
| WB-03 how it works | 1440 | a page of the CMS: list, heading, text, note. Figma draws five steps with photos on alternating sides, which no block can give | the same: the real page needs its photos and words |
| WB-04 doctors | 1440, 390 | search, chips, filters at the left, three cards in a row, as drawn. "Next" in place of page numbers, 12 on a page (G1), search by name only (G9) | the Figma card has a photo and the degrees; sample doctors have no photo |
| WB-05 doctor | 1440, 390 | doctor at the left, time and fee at the right; on a phone the time and the fee stand before the text, and the button stays at the lower edge | no times to pick, no rating, no reviews yet (G8); eight fee lines, two of them 0 taka |
| WB-06 questions | 1440 | search, chips and folds as drawn, with the headings of the topics | the promise "an answer within a day" left out |
| WB-07 blog | 1440 | chips as drawn; the newest post large. The sample has one post without a photo, so the grid of cards was not seen here; the page tests show it with ten | no topic on a card (G6) |
| WB-08 post | 1440 | topic above the title, share line, red note with 999 as drawn | "Published by" the brand, no doctor as author |
| WB-09 legal text | 1440 | draft bar across the page as drawn; the draft mark stands beside the title, not above it. The list "on this page" shows only on a text with headings | no version and no date of the last change |
| legal list, consent texts | none | in the look of WB-09 | every text is a draft until a lawyer has read it |
| video list, one video | none (WB-30 and WB-31 are the patient's own pages) | cover, length, title, topic and day; player with both sizes in MB before the first press; more videos beside it, on a phone below | does it feel like the video pages people know? |
| not found | none | red strip, one sentence, two ways out | |

## Usability checklist (FR-WEB-07, decision 34)

Yes / no from the pictures and from `checklist.json`. The six points are those of decision 34.

| Page | Language switch reachable | One main action | Readable at 130 % | Targets 44 px on a phone | No typing where a tap would do | Emergency line in view |
|---|---|---|---|---|---|---|
| home | yes | yes, "Find a doctor" | yes | yes, but R2-2 | yes, nothing to type | yes, on the first screen; at 130 % on the second |
| services | yes | **no** button on the page, only in the menu | yes | yes, but R2-2 | yes | in the footer |
| how it works | yes | **no** button on the page, only in the menu | yes | yes, but R2-2 | yes | in the footer |
| doctor list | yes | yes, a card opens the doctor | yes | yes, but R2-2 | yes: chips and filters are taps, the name search is a choice | in the footer |
| one doctor | yes | yes, "Sign in to book" at the lower edge | yes | yes, but R2-2 | yes | in the footer |
| questions | yes | yes, open a question | yes | yes, but R2-2 | yes: topics are taps, the search is a choice | in the footer |
| blog | yes | yes, a card opens the post | yes | yes, but R2-2 | yes | in the footer |
| post | yes | yes, reading; the share line is quiet | yes | yes, but R2-2 | yes | yes, under the text and in the footer |
| legal text | yes | yes, reading and print | yes | yes, but R2-2 | yes | in the footer |
| legal list | yes | yes, a line opens the text | yes | yes, but R2-2 | yes | in the footer |
| consent texts | yes | yes, reading and print | yes | yes, but R2-2 | yes | in the footer |
| video list | yes | yes, a card opens the video | yes | yes, but R2-2 | yes: topics are taps, the search is a choice | in the footer |
| one video | yes | yes, play | yes, since the repair of R2-1 | yes, but R2-2 | yes | in the footer |
| not found | yes | yes, "Find a doctor" | yes | yes, but R2-2 | yes | yes, on the first screen |

- "Targets": the title of a card is a line of 20 to 32 px in the measure, but the whole card is the target. The links of the footer were 32 px high at 1440, for a mouse; since 26 Dec they are 44 px at every width, and so is the calendar button of the date field (it was 40).
- "Emergency line in view": the plan means the line of the kit's footer, which stands on every page. On long pages (doctors, consent texts, videos) it is many screens down, and **the open phone menu does not have it**. A line "Emergency? Call 999" in the phone menu would put it two taps from everywhere: proposed to the lead, not built.
- "One main action": services and how it works are pages of the CMS; an editor can add a button block. Proposed: the real texts of both pages end with "Find a doctor".
- "Plain Bangla" is the seventh point of the requirement. It needs a native reader; the list of the new words is in `parts/verify-W10-E1.md`.
