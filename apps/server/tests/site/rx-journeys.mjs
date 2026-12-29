// The journeys of a prescription in a real browser (plan-WP-17, step 3): written, checked, signed, read by a supervisor, stopped by the
// medical lead. Everything is pressed as a person presses it.
//   SITE_ORIGIN=http://127.0.0.1:58040 RX_SCENE='{...}' node tests/site/rx-journeys.mjs
// RX_SCENE is the line tests/site/rx-scene.php prints. scripts/rx-journeys.sh does all of it.
import assert from 'node:assert/strict';
import { mkdir, readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const origin = process.env.SITE_ORIGIN;
const scene = JSON.parse(process.env.RX_SCENE);
const shots = process.env.RX_SHOTS ?? 'storage/logs/rx-journeys';
const files = ['rx_page', 'rx_office', 'rx_check', 'common', 'admin_common'];
const words = {};
for (const lang of ['bn', 'en']) {
    words[lang] = {};
    for (const file of files) {
        Object.assign(
            words[lang],
            JSON.parse(
                await readFile(`lang/json/${file}/${lang}.json`, 'utf8'),
            ),
        );
    }
}

await mkdir(shots, { recursive: true });
const browser = await chromium.launch();
const wrong = [];

/** One person at one browser. */
async function person(who, lang, viewport) {
    const context = await browser.newContext({ viewport, baseURL: origin });
    context.setDefaultTimeout(20_000);
    await context.addCookies([
        { ...scene[who], url: origin },
        { name: 'locale', value: lang, url: origin },
    ]);
    const page = await context.newPage();
    page.on('pageerror', (error) => wrong.push(`${who}: ${error.message}`));
    page.on('console', (line) => {
        if (line.type() === 'error' && !page.isOffline) {
            wrong.push(`${who}: ${line.text()}`);
        }
    });
    page.on('response', (answer) => {
        if (answer.status() >= 500) {
            wrong.push(`${who}: ${answer.status()} ${answer.url()}`);
        }
    });
    const t = (key, values = {}) =>
        Object.entries(values).reduce(
            (text, [name, value]) => text.replaceAll(`{${name}}`, value),
            words[lang][key] ?? assert.fail(`no word ${key}`),
        );

    return { context, page, t };
}

const start = (text) =>
    new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`);

/** Nothing sticks out sideways, and no key of a word stands on the page. */
async function whole(page, name) {
    const wide = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    assert.ok(wide <= 0, `${name}: ${wide} px stick out sideways`);
    const text = await page.locator('body').innerText();
    assert.doesNotMatch(text, /\brx_[a-z]+\.[a-z]/, `${name}: a bare key`);
    assert.doesNotMatch(
        text,
        /\[object|undefined|NaN/,
        `${name}: no words but a thing of the program`,
    );
    await page.screenshot({ path: `${shots}/${name}.png`, fullPage: true });
}

async function write(lang, viewport, consult) {
    const name = `${lang}-${viewport.width}`;
    const { context, page, t } = await person('doctor', lang, viewport);
    await page.goto(`/console/consults/${consult}/prescription`);
    await page
        .getByRole('radio', { name: t('rx_page.facts.allergies_none') })
        .click();
    for (const [label, value] of [
        ['rx_page.facts.age', '40'],
        ['rx_page.facts.weight', '60'],
    ]) {
        const field = page.getByRole('textbox', { name: start(t(label)) });
        if (await field.count()) {
            await field.first().fill(value);
        }
    }
    const pregnant = page
        .getByRole('radiogroup', { name: start(t('rx_page.facts.pregnancy')) })
        .getByRole('radio', { name: t('rx_page.facts.no'), exact: true });
    if (await pregnant.count()) {
        await pregnant.click();
    }
    await page
        .getByRole('textbox', { name: start(t('rx_page.diagnosis')) })
        .fill('Fever');

    // A forbidden one is found, named, and cannot be taken.
    const search = page.getByRole('searchbox', {
        name: start(t('rx_page.search.label')),
    });
    const hits = page.getByRole('list', { name: t('rx_page.search.hits') });
    await search.fill('codeine');
    await hits.getByText(t('rx_page.search.never')).first().waitFor();
    assert.ok(await hits.getByRole('button').first().isDisabled());

    const add = async (words) => {
        await search.fill(words);
        await hits
            .getByRole('button', { name: start(words) })
            .first()
            .click();
        await page
            .getByRole('combobox', { name: start(t('rx_page.line.unit')) })
            .selectOption('tablet');
        await page
            .getByRole('combobox', { name: start(t('rx_page.line.route')) })
            .selectOption('oral');
        await page
            .getByRole('textbox', { name: start(t('rx_page.line.morning')) })
            .fill('1');
        await page
            .getByRole('textbox', { name: start(t('rx_page.line.night')) })
            .fill('1');
        await page
            .getByRole('textbox', { name: start(t('rx_page.line.how_long')) })
            .first()
            .fill('5');
        await page
            .getByRole('button', { name: t('rx_page.line.done') })
            .click();
    };
    // The time stands first in one language and last in the other.
    const savedMark = page.getByText(
        new RegExp(`^${t('rx_page.save.saved', { time: '.+' })}$`),
    );

    // A rule says no: it stands under "checked" and the page does not let it be signed.
    // In the sample rules it may only be continued, and nobody wrote it before.
    await add('sertraline');
    await page.getByText(t('rx_page.check.level.stop')).first().waitFor();
    await page
        .getByRole('button', { name: t('rx_page.sign.look'), exact: true })
        .click();
    const sign = page.getByRole('button', { name: t('rx_page.sign.sign') });
    await sign.waitFor();
    assert.ok(await sign.isDisabled(), 'a stop can be signed');
    await whole(page, `stop-${name}`);
    await page
        .getByRole('button', {
            name: new RegExp(t('rx_page.lines.remove', { name: '.+' })),
        })
        .click();
    await add('paracetamol');
    await savedMark.first().waitFor();
    // The second time the patient takes it already, from the first prescription: the app asks why.
    if (consult === scene.consults[1]) {
        await page
            .getByRole('textbox', { name: start(t('rx_page.check.reason')) })
            .fill('The first paper is lost');
    }

    // The line is cut while the doctor types: nothing is lost, and it saves by itself when the line is back.
    page.isOffline = true;
    await context.setOffline(true);
    await page
        .getByRole('textbox', { name: start(t('rx_page.advice.adviceEn')) })
        .fill('Drink enough water');
    await page.getByText(t('rx_page.save.unsaved_hint')).waitFor();
    await whole(page, `cut-${name}`);
    // At the end of a long sheet the warning still stands in sight, under the bar of the console and not over it.
    await page.getByText(t('rx_page.end.title')).scrollIntoViewIfNeeded();
    const places = await page
        .getByText(t('rx_page.save.unsaved_hint'))
        .evaluate((hint) => ({
            warning: hint.closest('[role]').getBoundingClientRect().top,
            bar: document.querySelector('header').getBoundingClientRect()
                .bottom,
        }));
    if (places.warning < places.bar || places.warning > viewport.height / 2) {
        wrong.push(`${name}: the warning is at ${JSON.stringify(places)}`);
    }
    await page.screenshot({ path: `${shots}/under-bar-${name}.png` });
    await context.setOffline(false);
    await savedMark.first().waitFor({ timeout: 30_000 });
    page.isOffline = false;

    await page
        .getByRole('button', { name: t('rx_page.sign.look'), exact: true })
        .or(page.getByRole('button', { name: t('rx_page.sign.look_again') }))
        .click();
    await sign.waitFor();
    await page.getByText(t('rx_page.words.count', { n: '1' })).waitFor();
    await whole(page, `preview-${name}`);
    const answered = page.waitForResponse((answer) =>
        answer.url().endsWith('/sign'),
    );
    // Twice at once, as a finger does it.
    await sign.evaluate((button) => {
        button.click();
        button.click();
    });
    const answer = await answered;
    assert.equal(answer.status(), 200, await answer.text());
    const id = answer.url().split('/').at(-2);
    await page
        .getByRole('button', { name: t('rx_page.signed.stop') })
        .waitFor();
    await whole(page, `signed-${name}`);
    await context.close();

    return id;
}

/** The supervisor on the console, or the medical lead in the admin area: nothing before the reason, both parts after it. */
async function read(who, address, lang, viewport) {
    const name = `${who}-${lang}-${viewport.width}`;
    const seen = await person(who, lang, viewport);
    const { page, t } = seen;
    await page.goto(address);
    const send = page.getByRole('button', { name: t('rx_office.read.send') });
    await send.waitFor();
    assert.equal(await page.getByText('Drink enough water').count(), 0);
    await whole(page, `before-${name}`);
    await page.getByRole('textbox').fill('The patient asks about the dose');
    await send.click();
    await page.getByText('Drink enough water').first().waitFor();
    await page.getByText(t('rx_office.record.title')).waitFor();
    await whole(page, `read-${name}`);

    return seen;
}

const wide = { width: 1440, height: 900 };
const phone = { width: 390, height: 844 };
try {
    const first = await write('en', wide, scene.consults[0]);
    console.log('ok: written, a stop held, the line cut, signed once, 1440 en');
    const second = await write('bn', phone, scene.consults[1]);
    console.log('ok: the same on a phone in Bangla, 390 bn');

    const boss = await read(
        'supervisor',
        `/console/office/prescriptions/${first}`,
        'en',
        wide,
    );
    assert.equal(
        await boss.page
            .getByRole('button', { name: boss.t('rx_office.cancel.button') })
            .count(),
        0,
    );
    const door = await boss.page.goto(`/admin/prescriptions/${first}`);
    assert.equal(door.status(), 403, 'a supervisor came into the admin area');
    wrong.splice(
        0,
        wrong.length,
        ...wrong.filter((one) => !one.includes('403')),
    );
    await boss.context.close();
    const small = await read(
        'supervisor',
        `/console/office/prescriptions/${second}`,
        'bn',
        phone,
    );
    await small.context.close();
    console.log(
        'ok: the supervisor reads on the console, and has no cancel and no admin area',
    );

    const lead = await read(
        'lead',
        `/admin/prescriptions/${first}`,
        'en',
        wide,
    );
    await lead.page
        .getByRole('button', { name: lead.t('rx_office.cancel.button') })
        .click();
    const dialog = lead.page.getByRole('alertdialog');
    await dialog.getByRole('textbox').fill('She must not take it');
    await dialog
        .getByRole('button', { name: lead.t('rx_office.cancel.confirm') })
        .click();
    await lead.page.getByText(lead.t('rx_office.cancel.done')).waitFor();
    await whole(lead.page, 'cancelled-lead-en-1440');
    await lead.context.close();
    console.log('ok: the medical lead reads and cancels');

    const after = await person('doctor', 'en', wide);
    await after.page.goto(
        `/console/consults/${scene.consults[0]}/prescription`,
    );
    await after.page
        .getByText(after.t('rx_page.signed.cancelled_hint'))
        .waitFor();
    await whole(after.page, 'doctor-after-cancel-en-1440');
    console.log('ok: the doctor sees that it is cancelled');
    assert.deepEqual(wrong, [], 'errors in the browsers');
    console.log('ALL JOURNEYS OF THE PRESCRIPTION: ok');
} catch (error) {
    let n = 0;
    for (const context of browser.contexts()) {
        for (const page of context.pages()) {
            n += 1;
            await page
                .screenshot({
                    path: `${shots}/failed-${n}.png`,
                    fullPage: true,
                })
                .catch(() => {});
        }
    }
    console.error(error);
    console.error('in the browsers:', wrong);
    process.exitCode = 1;
} finally {
    await browser.close();
}
