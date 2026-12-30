# Verify: WP-20a, our own AI service, the brief for the doctor, the page of the office

Reads `plan-WP-20.md`. Branch `wp/20a-ai-service`, 28 to 30 Dec 2026. PHP ran in one-off containers on test databases of this package alone. Nothing called a company outside; there is no key, and every word in the tests is made up.

| What | Result |
|---|---|
| Python tests of the service (150), ruff, mypy strict | green |
| Nine guards of the service broken on purpose, one by one (signature, age of a call, what is remembered after a start) | each is caught by a test |
| Walls of the container from inside (no way out, no right, nothing can be written, two secrets only, limits, no door) | 9 of 9 |
| Our server against the real container (`AiServiceContainerTest`) | 3 of 3 |
| Migration 020000: up, down, up again, the guards, the indexes with 500 rows | 146 of 146 |
| What the patient takes back, the brief, the page of the office, the health check | red first: 30 of 57; then 57 of 57 |
| Five main rules of the PHP side broken on purpose in six ways, one by one: an unsigned answer is believed (4 tests red), the DELETE goes out before the answer is stored (6), a 401 ends the task (2), the money of the day is not asked (1), the answer stands in the log (1), the message of the connection stands in the log (1) | 6 of 6 are caught |
| Races with two real connections, READ COMMITTED and REPEATABLE READ | 14 of 14 |
| The pages in a real browser (Chromium): the doctor's bookings with the brief, the office page of the AI also when it is away; 360 and 1440, bn and en, day and night, text of 130 %, axe with contrast | 40 of 40 |
| The job `ai` on GitHub (Linux), first run 52709818853: the Python tests, the image, the walls | green, 9 of 9 walls |
| Larastan over AI, Booking, Calls, Health, Crypto; Pint | no error |

## Not proven

- The first tests of the PHP client, the brief and the office page (commits d9e53434c to 2286d3139) were not seen red as a whole: `SignatureTest` cannot be loaded without the code, so that run stopped there.
- A real AI, real sound, a real doctor: none was tried. The practice AI hears nothing and answers from prepared scripts.
- The page in a real browser was not walked by a person.
