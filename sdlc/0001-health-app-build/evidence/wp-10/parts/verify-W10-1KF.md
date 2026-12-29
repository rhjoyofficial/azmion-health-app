# W10-1KF checks (fix round of the website kit), branch wp/10-kit

Outputs: `out/W10-1KF-{red-unit,red-browser,green-unit,green-browser,types,lint,fmt,mutations}.txt`; pictures and measures `w10kf/shots/`.

- Red (tests alone, code of e2898b6c): 28 of 425 unit and 46 of 91 browser cases fail; `surfaces.test.ts` cannot load yet (no surfaces.ts).
  The red run stops the Back test at the missing Low data switch in the footer, before Back itself; the mutation run proves that part.
- After the red run, before the red commit: `website-menu.test.tsx` got one line (the click is prevented, or the real Inertia Link starts a visit without an app: 3 unhandled errors). It ran again in the mutation batch.
- Green: unit 494 of 494 (38 files), browser 162 of 162 (7 files, new production build), types 0, lint 0, fmt 0.

## Bar with eight links (window with no scroll bar taken away)
| width | 100 % | 130 % |
| 360, 768 | none | none |
| 1280 | 4 | none |
| 1440 | 5 | none |
| 1664 | not measured | 4 |
| 1920 | not measured | 5 |
Same in bn and en, each link on one line, nothing past the edge.

## Menu, 8 links
| screen | text | content | sheet | Book at start | last control |
| 360x640 | 100 % | 562 | 563 | top 433 | seen, no scroll |
| 360x560 | 100 % | 562 | 560 | top 433 | 3 px of scroll (padding) |
| 360x640 | 130 % | bn 797, en 865 | 640 | top 562 (seen whole) | by scrolling |
| 360x560 | 130 % | bn 797, en 865 | 560 | top 562 (by scrolling) | by scrolling |
Every control 44 px (57 with large text), close button 44x44, axe with contrast clean in 10 states (Light and Night).

## First view, website/home, bn, 360 px (transfer, without the HTML)
| | before | after |
| normal | 725,030 | 581,153 |
| scripts and words | 355,231 (62 files) | 299,724 (41) |
| styles | 18,723 | 18,937 |
| fonts | 351,076 (8) | 262,492 (6) |
| low data | 373,954 | 318,661 |

## Guards broken on purpose (out/W10-1KF-mutations.txt, W10-1KF-guard.txt)
Fail as they should: no reload on Back; reload taken out alone; all words on a site page; freeze counted as a site page; logo to `/`; no title.
Survived at first: site words preloaded for every page (KitRoot fetched the rest a moment later). `app-words.test.tsx` (91ffc6ca) now fails on it.

## Neighbours
Whole unit suite 1,392 of 1,392 (146 files), out/W10-1KF-unit-all.txt; other browser files 212 of 212 (9 files): out/W10-1KF-neighbours.txt.
Page names of wp/10-public-website a7ccb287 = the stub files; the two branches merge without a conflict (merge-tree, not tested together).
