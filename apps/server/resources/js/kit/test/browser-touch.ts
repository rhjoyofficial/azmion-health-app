// What a finger can press on a page, for `pnpm test:browser`: names each target that is lower than 44 px. A radio button of the kit is
// measured by its row, where dot and words stand; a link by the highest of itself and what lies in it, because a press on that is a
// press on the link.
export function tooSmall(): string[] {
    const targets = document.querySelectorAll<HTMLElement>(
        'main button, main a[href], main select, main textarea, main input, [role=dialog] button, [role=alertdialog] button',
    );
    const heightOf = (one: HTMLElement) =>
        Math.max(
            ...[one, ...one.children].map(
                (part) => part.getBoundingClientRect().height,
            ),
        );

    return [...targets]
        .map((one) =>
            one.getAttribute('role') === 'radio'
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
