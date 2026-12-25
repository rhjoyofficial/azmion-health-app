# WP-12: where the built pages differ from the Figma frames

- **One Bangla word for a consult: পরামর্শ.** Decided by the lead on 25 Dec 2026.
    - The frames: the top bar of a signed-in patient says "আমার কনসাল্ট" (WB-27, see `../wp-07/figma/frames.md`).
    - The build: the menu says "আমার পরামর্শ", like the page it opens. The menu of the console and of the admin panel, and the search field of the console, say "পরামর্শ" too.
    - Why: the pages, the consent texts, the scopes of a caregiver and the fees said "পরামর্শ" already. A menu with another word than its page looks like another thing.
    - Kept true by `resources/js/kit/i18n/one-word.test.ts`. The English word stays "consult". The frames are not changed; whoever works on them next takes the word over.
