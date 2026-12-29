# Verify W10-1K (WP-10 round 1, kit pieces and page stubs), branch wp/10-kit, head fb7c2827
| Pair | Red | Code | Red output |
|---|---|---|---|
| Language links, large text switch | 8ab428eb | a9a44385 | out/W10-1K-red-unit.txt |
| Low-data font rule | 946b0f24 | 68542c5f | red-unit, red-browser |
| Bars and layout, fallback links | 96f2dab4 | da9bf475 | red-unit |
| Disclosure | 3380090c | 5271581f | red-unit, red-browser |
| Words, SiteShell, strip, 12 stubs | 0e1b3410 | fb7c2827 | red-unit, red-browser |
| Menu width | de9683fe | da9bf475 | out/W10-1K-red-width.txt |

Red runs: 99 unit tests and 1 browser test failed, 5 files could not load the missing module; menu width 17 of 28 failed.
Final run at fb7c2827 (out/W10-1K-final.txt): types exit 0, lint exit 0, fmt exit 0, unit 46 files 485 passed (WITH --testTimeout=30000), browser 6 files 132 passed.
With the default 5 s limit, on the loaded PC, unit runs timed out: out/W10-1K-green-unit.txt (15 failed of 335), out/W10-1K-rerun-unit.txt (16 of 140). `stubs.test.tsx > bn > home` timed out in both; correction: out/W10-1K-stubs-test.patch.
Not run: whole vitest suite, whole browser suite, build, PHP.
