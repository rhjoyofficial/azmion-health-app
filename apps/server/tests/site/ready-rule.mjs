// Judges the time until a phone can use a page (NFR-03). page-journeys.mjs measures it, this file only decides.
// Over the ceiling is red. ci.yml sets SITE_READY_RULE=warn: the machines of GitHub are shared and have no known speed,
// and the slow processor of the measure is "four times slower than this machine", so there it is a warning.
// A page without a number is red under both rules. Tests: resources/js/site/ready-rule.test.ts.

/** NFR-03: the heading is there and the menu answers a click, on a phone with a slow processor and "Fast 4G". */
export const READY_WITHIN_MS = 3_000;

/** @param {Record<string, string | undefined>} env */
export function readyRule(env) {
    const rule = env.SITE_READY_RULE || 'fail';

    if (rule !== 'fail' && rule !== 'warn') {
        throw new Error(`SITE_READY_RULE is "${rule}": only fail and warn.`);
    }

    return rule;
}

/**
 * `said` is for people: the rule and every number, in Markdown that also reads well in a log.
 *
 * @param {Record<string, { loads: unknown[], median: unknown }>} measured
 * @param {string} rule
 */
export function judgeReady(measured, rule) {
    const failures = [];
    const warnings = [];
    const pages = Object.entries(measured);

    if (pages.length === 0) {
        failures.push('no page was measured');
    }
    for (const [path, { median }] of pages) {
        if (typeof median !== 'number' || !(median > 0)) {
            failures.push(`${path} has no number (${String(median)})`);
        } else if (median > READY_WITHIN_MS) {
            (rule === 'warn' ? warnings : failures).push(
                `${path} needs ${median} ms, more than ${READY_WITHIN_MS}`,
            );
        }
    }

    const over = rule === 'warn' ? 'a warning' : 'a failure';
    const said = [
        `NFR-03, time until the menu of a page answers, ceiling ${READY_WITHIN_MS} ms. Rule: SITE_READY_RULE=${rule}, over it is ${over}.`,
        '',
        ...pages.map(
            ([path, { loads, median }]) =>
                `- ${path}: ${String(median)} ms (the middle of ${loads.join(', ')})`,
        ),
    ].join('\n');

    return { failures, warnings, said };
}
