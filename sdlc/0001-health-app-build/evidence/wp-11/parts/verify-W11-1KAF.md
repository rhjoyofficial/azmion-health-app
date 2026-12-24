# Verify text W11-1KAF: fix round of the WP-11 core pieces (R7 points 1, 2, 3, 4, 6)

Worktree `H:/WORK/AZMION/healthcare-app-wp11-1ka`, branch `wp/11-1ka-fix`, database `dorodi_test_wp11_1ka`. Outputs: `H:/WORK/AZMION/wp08-scratch/out/W11-1KAF-*.txt`.

## Times, head before / after (page count alone, one file per process, 1 GB, busy PC)

| File | Size | Before | After |
|---|---|---|---|
| p01 one text of "()" | 7.9 MB | 40.2 s | 1.9 s |
| p01 and the word Encrypt | 7.9 MB | over 50 s | 3.0 s |
| p01 one text of escapes | 7.9 MB | 21.7 s | 1.3 s |
| p02 1,000 / 2,000 / 4,000 streams on one length object | 0.09 to 0.36 MB | 0.8 / 3.2 / 12.7 s | 0.15 / 0.16 / 0.32 s |
| p02 60,000 | 5.4 MB | over 50 s (about 45 min, calculated) | 4.1 s |
| p03 1,000 trailer references, 20,000 rows | 0.47 MB | 4.7 s | 0.3 s |
| p04 objects in one object stream (four files) | 0.7 to 1.3 MB | 4.3 to 4.9 s, 103 to 164 MB | refused, under 0.1 s, 0.1 MB |
| p06 filter parameters (dictionary / null) | 3.7 / 9.2 MB | 14.0 / 20.6 s | refused, 0.4 / 0.6 s |
| p08 predicted xref rows of 24 bytes | 2.0 MB | 28 s | refused, 0.3 s |
| one name / comment / word of 4 and 7.9 MB | | grows with the square (0.12 to 0.36 s) | 0.02 to 0.06 s |

Not changed, grows with the size only: p05 5.5 s and 88 MB for 6 MB, p07 7.6 s and 44 MB for 9.6 MB, p09 6.4 s, p12 6.1 s.
PHP's usual 128 MB is near that: production needs at least 384 MB and a request time limit (not written anywhere yet).

## Honest files (review-W11-1KA/honest, 22 files)

20 give the same answer and the same number of pages as before. `office_cidset_1.pdf` goes from refused to 1 page (R7 point 3).
`imagemagick_fax_2.pdf` stays refused (its preview uses RunLength, L-8). None is newly refused.
The 30 real documents the review read from work folders were not run again: not in the brief.

## New findings, not in the review (proved with the review's reader set)

- m03: an earlier copy of the page tree with another generation number: PDFium shows 40, we counted 1.
- m05b: an xref dictionary after the end that names another catalog: MuPDF shows 40, we counted 1.
- m06: the older section of the xref chain stands last and names another catalog: PDFium and MuPDF show 40, we counted 1.
All three are refused now by the count.

## Refused on purpose though every reader tried shows one page

u01, u18, m04, m05, u10 and an "obj" glued to other bytes (m07): count only, `check()` answers as before.

## For the lead: words of the Core README (not in my row, not changed)

`apps/server/app/Core/README.md`, FileStore line: after "anything the check cannot read is refused as `pdf_unreadable`, fail closed" add:
"one exception: a stream with no filter and no type that is no page content (a font's glyph list) passes when no active name stands from the broken point on, hex escapes decoded".

## Runs

- Red e6a43271 (tests alone): red.txt (8 files, 75 failed, 164 passed), red2.txt (the two PDF files, 65 failed, 38 passed), red3.txt (growth test in its last form, 13 failed, 9 passed; growth 8.9 to 16.2 against a limit of 8).
- Code 587b06c2, test files unchanged: green1.txt (my 8 files, PdfActiveContentTest, Feature/Core/Files: 619 passed, 1 failed). The one failure was the growth test in its first form (double size, 2.512 against 2.5). It was rewritten before the red commit: four times the size, linear is 4, a square 16, limit 8. Measured alone (growth.txt): one text of "()" of 1 / 2 / 4 / 8 MB takes 60 / 121 / 252 / 497 ms.
- green3.txt: PdfBoundedWorkTest three times in a row, 22 passed each time.
- green2.txt: callers (CMS image, brand logo, public file), settings, permissions, landing, architecture: 492 passed; Pint clean; Larastan no errors.
- mutants.txt: guards 2, 3, 4, 6, 7, 8, 9 taken out one at a time.
- Between green1 and the commit no code file changed.
- final.txt: honest, hostile and slow files again on the committed code 587b06c2: every answer as in the draft run the tables above come from.

# Round 2 (W11-1KAF2): red 0a2dc5d0, code 68c7705a, base 587b06c2
Outputs in wp08-scratch/out: W11-1KAF2-bytes (reader table), -red (old code: 38 + 1 failed of 67), -green2 (559 passed, Larastan clean), -callers (492 passed, Pint and Larastan clean), -files and -files2 (all review files on 68c7705a), -honest-old (587b06c2 on the new honest files), -mutants.
In -files.txt only the "honest" half counts: a mistake in my batch script emptied the code folder during that run; hostile, perf and process memory were run again in -files2.txt.
Reader table, 256 bytes after /JavaScript: raw 00 09 0A 0C 0D 20 (all three) and 80, FF (PDFium only); escaped only #00 (poppler). PDFium 156.0.8076.0, poppler 25.07.0, MuPDF 1.28.2.
Mutants: 13 of 14 guards red when taken out (-mutants.txt). The 14th (offsets that hold from both bases) was not seen by the committed n01 test, which an earlier rule refuses; out/W11-1KAF2-n01-test.patch makes it decisive (-n01.txt: 66 passed; guard out: 1 failed).
Honest: 49 files, the same answer as 587b06c2 on each. Six of the 27 new ones are refused, before and after: 3 Ghostscript, reportlab, fpdf and pdflatex_hyperref (OpenAction).

# Round 3 (W11-1KAF3): red 3cedffe0, code f3cc5278, base 75320493
Outputs in wp08-scratch/out, W11-1KAF3-*: red2 (the committed tests on the old code: 29 failed, 429 passed; every failure is an assertion on the answer), green2 and callers (on the committed code), mutants (25 guards, each red when taken out), files2 (all review files on the committed code, compared with round 2 by w11-1kaf3/cmp.py), viewer-cost, text, cpu2 and ab (time).

What opened
- An open action to a place, or /S /GoTo with a direct /D and no /Next, direct or as an object. The object is found through the checked xref, must stand in the file exactly once, at most 100 different ones. /AA stays refused: not shown safe the same way.
- The /Length of an ordinary stream may stand in an object stream; never the length of an object stream or an xref stream.
- Page content behind ASCII85 or hex over Flate (decoded and counted, 32 MB a stream, 64 MB a file) and behind run lengths (counted as 64 times its size).
What closed
- n03: /XRefStm in an xref stream. n02: a file that says /Linearized with an xref section the last startxref does not lead to.
- Two filters that make data grow, one behind the other, on any stream. Before, a stream that called itself a picture passed with them.

Who decodes a page's filters
- Nothing on the server. The viewer (pdf.js 6.5.438, pdf-engine.ts in the wp10-e1 worktree) does, without a limit of size; it has 30 seconds and its own worker.
- Measured with that pdf.js in Node (viewer-cost): a 1,415 byte file with Flate in Flate grows to 512 MB, 1.15 GB of memory, 6.7 s, and it is drawn without an error. The page's picture limits do not stop it.
Still open
- One Flate layer on a stream that says /Subtype /Image and is used as page content: 0.5 MB file, 512 MB, 1.15 GB. Not new, `check()` has let it pass since the start. Not closed here: real scans pass 32 MB, so a cap needs the size the picture declares.

Time (ab, median of seven, old and new in turn): the four slowest made files take 9 to 16 percent more: p05 2.24 s to 2.44 s, p02 4.15 to 4.70, p07 7.60 to 8.81, w04 3.27 to 3.56. That is the price of the new guards on files of 60,000 to 200,000 tiny objects. Honest files: no difference seen (cpu2). Memory: the same.
Results on f3cc5278: 677 PDF and file tests passed (green2), 492 caller tests passed, Pint and Larastan clean (callers). 49 of 49 honest files pass; of all 157 review files only the seven honest ones and n02, n03 changed their answer (files2). ASCII85 text of 9.5 MB takes 0.78 s and 2.3 MB of memory, hex 1.82 s (text).
No run that counts here fell into the Docker pause: the earlier ones ended at 13:23, the later ones started after 14:23.
