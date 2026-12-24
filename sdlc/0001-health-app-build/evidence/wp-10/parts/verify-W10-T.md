# W10-T, blog topics (plan-WP-10 decision 22a)

Red: 69054b26 (server tests), ffe5d5d0 (page tests). Code: 6ba7cc18 (server), 4bb24610 (pages).

## Runs
- Red, server: 104 failed, 86 passed. The stub's 404, the missing Actions, the missing words, menu item and contract type. out/W10-T-red-php.txt
- Red, pages: 14 failed and topics.tsx missing, 54 passed. out/W10-T-red-js.txt
- Green, server: 189 passed, 1 failed (my wrong test, below); all 10 race cases green. out/W10-T-green-php.txt
- Green, pages: 82 passed, 1 failed (my wrong test, below); types:check 0 and 0. out/W10-T-green-js.txt; with the correction 212 passed. out/W10-T-green-js2.txt
- Neighbours with my correction in the tree: 372 passed, 2 failed, both expected and in the lead's patch. out/W10-T-final-php.txt
- Pictures: node_modules/.cache/dorodi-evidence/wp-09/W10T-*, 56 of them (list, edit, new with errors, delete, empty, editor, topic gone; 360 and 1440, bn and en, Light and Night); axe clean, nothing past the edge.

## Two wrong red cases of mine: out/W10-T-test-fix.patch
1. CmsTopicTest "are at most what the setting says": it changed the setting as the system actor after a request; the request is put away first (the idiom of AppConfigTest 128).
2. edit-topics.test "say that a topic is gone": the description starts with the kit's hidden "Error:"; it now has to contain the words.

## Last runs
- With the lead's patch in the tree: SampleDataTest + SettingsReadInCodeTest 33 passed. out/W10-T-patched-php.txt
- Races without their guards: 9 of 10 red, each with the raw database error (23505, 23503, 23001). Topic deleted first at REPEATABLE READ stays green: the save is refused with 40001, tries again and its own look finds the topic gone. With only the new row version taken out: the four saves of one post are red ("ok" for both). out/W10-T-mutants.txt
- Larastan app/Modules/Admin: no finding. Pint clean. The race database is empty afterwards.
