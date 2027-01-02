// What a finger can press on a page, for `pnpm test:browser`: names each target that is lower than 44 px. A radio button and a
// check box of the kit are measured by their row, where the mark and the words stand; a link by the highest of itself and what lies in it, because a press on that is a
// press on the link. The hidden field that a radio button puts into a form is nothing to press.
export function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button, main a[href], main select, main textarea, main input:not([aria-hidden=true]), [role=dialog] button, [role=alertdialog] button',
    );
    const heightOf = (one: HTMLElement) =>
        Math.max(
            ...[one, ...one.children].map(
                (part) => part.getBoundingClientRect().height,
            ),
        );

    return [...targets]
        .map((one) =>
            ['radio', 'checkbox'].includes(one.getAttribute('role') ?? '')
                ? (one.parentElement ?? one)
                : one,
        )
        .filter((one) => {
            const height = heightOf(one);

            return (
                one.getBoundingClientRect().width > 0 &&
                height > 0 &&
                height < 43.5
            );
        })
        .map(
            (one) =>
                `${one.tagName} "${one.textContent?.slice(0, 30)}" ${Math.round(heightOf(one))}`,
        );
}
