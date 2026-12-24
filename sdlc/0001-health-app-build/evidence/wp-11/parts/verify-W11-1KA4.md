W11-1KA4, pictures in a PDF may not hold more than they say. STATE: 23 Dec, branch wp/11-1ka4-picture-size, origin/wp/11-doctors 6efa0c68 merged in, last code commit 991f8227.

What was run (outputs in out/)
- Red before the code: 65 failed of 520 (round 1); 5 failed for the three findings of the security review (W11-1KA4-redgreen.txt); 18 failed for data that ends inside a size and the empty picture (W11-1KA4-m-tests.txt).
- Green on 991f8227: tests/Unit/Core/Files, tests/Feature/Core/Files, tests/Feature/Doctors/Apply, tests/Feature/Ui: 1,472 passed, 5,204 assertions (W11-1KA4-m-tests.txt). Pint 1,658 files, Larastan whole: no errors (W11-1KA4-m-static.txt).
- Planted faults: first run 35 of 39 caught. The four others and the new ones on 991f8227: 12 of 13 caught (W11-1KA4-mutants4.txt); the last one, the length of a later height, got a test of its own afterwards.
- Real files of this PC, on the code before the review's findings (W11-1KA4-real.txt): 213 PDFs, old answer against new: 7 are now refused as too large (MuPDF as producer, over 160 MB decoded), 1 for an empty picture of 0 x 0 (now allowed), 6 are samples made for these reviews. 2,873 JPEGs: 2,861 pass, 7 over 160 MB, 5 test pictures of at most 64 x 64 pixels with broken parts.
- Not run again after the review's findings: the hostile files of the earlier reviews and the callers' tests outside the folders above (492 passed on the first code).

Known limits
1. LOW, decided by the lead on 23 Dec, not closed on the server: an inline picture (BI ... /F /Fl ID ... EI) inside compressed page content. Core does not read decoded page content. Measured on 23 Dec in pdf.js 6.5.438 (out/W11-1KA4-viewer.txt): a file of 1,466 bytes, 1,157 MB (579 MB of that was there before, from making the sample) and 3.2 s. It costs one tab of one member of staff and gives nothing away. The viewer has maxImageSize and a limit of 30 s that ends the worker (kit/content/pdf-engine.ts).
   Sample: H:/WORK/AZMION/wp08-scratch/w11-1ka4/samples/inline_picture_512mb.pdf, written by the first run (w11-1ka4/scans.py; its size may differ by some bytes).
   Whether the page survives: pdf-viewer.browser.test.tsx:307 ("a file that takes too long is given up, and its worker ended") holds for the time limit, with a limit of 0 ms and a sound file. Nothing there tests a worker that runs out of memory; that needs a new test in the viewer's worktree, so no such check stands in the runs file.
2. The sizes of JPEG, JPEG 2000, fax and JBIG2 pictures are checked one by one, not added up over the file: 30 honest phone photos would be over 1 GB decoded.
3. ASCII85 with form feed or NUL is refused: white space by the standard, but digits for pdf.js 6.5.438 (Ascii85Stream).

4. A JPEG that ends inside a second frame header or inside a later height (FF DC) is refused, also when nothing at all follows that height: an honest photo has FF D9 behind it. A scan cut off anywhere else keeps passing.
The other formats, looked at for the same gap (a wait for more bytes whose end nobody decides): JPEG 2000 without a size at its end is refused; fax has its size in the dictionary only; of JBIG2 nothing inside is read, the declared size counts; LZW leaves less than one code over, which no reader decodes; run lengths count what a length announces, before its bytes come.
