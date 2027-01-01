// The journeys of a call with two browsers that talk to each other (plan-WP-16, step 3): a patient and a doctor with a made-up
// camera and microphone, a real call server between them, everything pressed as a person presses it.
//   SITE_ORIGIN=http://127.0.0.1:58030 CALL_SCENE='{...}' node tests/site/call-journeys.mjs
// CALL_SCENE is the line tests/site/call-scene.php prints. scripts/call-journeys.sh does all of it.
import assert from 'node:assert/strict';
import { createSocket } from 'node:dgram';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const origin = process.env.SITE_ORIGIN;
const scene = JSON.parse(process.env.CALL_SCENE);
const shots = process.env.CALL_SHOTS ?? 'storage/call-journeys';
const JOIN_LIMIT_MS = 5_000;
/** Where the call server takes the packets of a call (`rtc.udp_port`). */
const CALL_PORT = Number(process.env.CALL_UDP_PORT ?? 57892);
/**
 * What the kit of the call server says without harm: of a made-up camera (it goes on with what we asked for), and of a picture that
 * arrives when its sender has just left again. Of a sender who has just come it would mean silence, so step 7 and 8 listen on both sides.
 */
const HARMLESS = [
    'could not determine track dimensions',
    "Tried to add a track for a participant, that's not present",
];

const words = {};
for (const lang of ['bn', 'en']) {
    words[lang] = {
        ...JSON.parse(await readFile(`lang/json/call/${lang}.json`, 'utf8')),
        ...JSON.parse(
            await readFile(`lang/json/booking_mine/${lang}.json`, 'utf8'),
        ),
        ...JSON.parse(
            await readFile(`lang/json/booking_office/${lang}.json`, 'utf8'),
        ),
        ...JSON.parse(await readFile(`lang/json/queue/${lang}.json`, 'utf8')),
        ...JSON.parse(
            await readFile(`lang/json/duty_desk/${lang}.json`, 'utf8'),
        ),
        ...JSON.parse(await readFile(`lang/json/roster/${lang}.json`, 'utf8')),
    };
}

await mkdir(shots, { recursive: true });
const browser = await chromium.launch({
    args: [
        '--use-fake-device-for-media-stream',
        '--use-fake-ui-for-media-stream',
        '--autoplay-policy=no-user-gesture-required',
        // Else a browser sends from the network card alone, and the narrow line of step 6 on 127.0.0.1 never gets a packet.
        '--allow-loopback-in-peer-connection',
    ],
});
const said = [];
const say = (line) => {
    said.push(line);
    console.log(line);
};

/** One person at one browser. `heard()` counts what the browser really received, from the connection itself. */
async function person(who, viewport, name = who) {
    const context = await browser.newContext({
        viewport,
        permissions: ['camera', 'microphone'],
        baseURL: origin,
    });
    context.setDefaultTimeout(30_000);
    await context.addCookies([
        { ...(scene[name] ?? scene[who]).cookie, url: origin },
    ]);
    await context.addInitScript((port) => {
        const narrowed = (text) =>
            text.includes('candidate')
                ? text.replace(` ${port} `, ` ${window.narrowPort} `)
                : text;
        const Real = window.RTCPeerConnection;
        window.lines = [];
        window.moments = [];
        window.devices = [];
        const media = navigator.mediaDevices;
        const give = media?.getUserMedia.bind(media);

        if (give) {
            media.getUserMedia = async (...asked) => {
                const stream = await give(...asked);
                window.devices.push(...stream.getTracks());

                return stream;
            };
        }
        window.RTCPeerConnection = class extends Real {
            constructor(...given) {
                super(...given);
                window.lines.push(this);
                const note = (what) => window.moments.push([Date.now(), what]);
                this.addEventListener('negotiationneeded', () =>
                    note('sends something new'),
                );
                this.addEventListener('track', ({ track }) => {
                    note(`${track.kind} announced`);
                    track.addEventListener(
                        'unmute',
                        () => note(`${track.kind} arrives`),
                        { once: true },
                    );
                });
                this.addEventListener('connectionstatechange', () =>
                    note(`line ${this.connectionState}`),
                );
            }
            // Through the narrow line: its port in the place of the call server's, and no other way. The call server also tries the
            // addresses of the browser by itself, so it is told none of them.
            set onicecandidate(tell) {
                super.onicecandidate =
                    tell &&
                    ((event) => {
                        if (!window.narrowPort || !event.candidate) {
                            tell.call(this, event);
                        }
                    });
            }
            async createOffer(...given) {
                return this.withoutAddresses(await super.createOffer(...given));
            }
            async createAnswer(...given) {
                return this.withoutAddresses(
                    await super.createAnswer(...given),
                );
            }
            withoutAddresses(one) {
                return window.narrowPort
                    ? {
                          type: one.type,
                          sdp: one.sdp.replace(/a=candidate:[^\r\n]*\r\n/g, ''),
                      }
                    : one;
            }
            setRemoteDescription(one) {
                return super.setRemoteDescription(
                    window.narrowPort
                        ? {
                              type: one.type,
                              sdp: one.sdp
                                  .split('\r\n')
                                  .filter(
                                      (text) =>
                                          !/^a=candidate.* tcp /i.test(text),
                                  )
                                  .map(narrowed)
                                  .join('\r\n'),
                          }
                        : one,
                );
            }
            addIceCandidate(one) {
                if (!window.narrowPort || !one?.candidate) {
                    return super.addIceCandidate(one);
                }

                return / tcp /i.test(one.candidate)
                    ? Promise.resolve()
                    : super.addIceCandidate({
                          candidate: narrowed(one.candidate),
                          sdpMid: one.sdpMid,
                          sdpMLineIndex: one.sdpMLineIndex,
                      });
            }
        };
    }, CALL_PORT);
    const page = await context.newPage();
    const faults = [];
    const hosts = new Set();
    // "Leave this page?": yes.
    page.on('dialog', (dialog) => dialog.accept());
    page.on('pageerror', (error) => faults.push(`${who}: ${error.message}`));
    page.on('console', (line) => {
        if (
            line.type() === 'error' &&
            !HARMLESS.some((words) => line.text().includes(words))
        ) {
            faults.push(`${who}: ${line.text()} ${line.location().url}`);
        }
    });
    page.on('request', (request) => hosts.add(new URL(request.url()).host));
    const answers = [];
    page.on('requestfinished', (request) => {
        const { pathname } = new URL(request.url());

        if (pathname.includes('/call')) {
            const { startTime, responseEnd } = request.timing();
            answers.push([
                startTime,
                `asks ${request.method()} ${pathname.split('/call').pop() || '/'} (${Math.round(responseEnd)} ms)`,
            ]);
        }
    });
    page.on('websocket', (socket) => hosts.add(new URL(socket.url()).host));
    let lang = 'en';

    return {
        who,
        name,
        page,
        context,
        faults,
        hosts,
        /** What this browser did since a moment, and how many ms after it: names what somebody waits for. */
        async since(moment) {
            const own = await page.evaluate(() => window.moments);

            return [...answers, ...own]
                .filter(([at]) => at >= moment - 50)
                .sort(([a], [b]) => a - b)
                .map(([at, what]) => `${Math.round(at - moment)} ${what}`)
                .join('; ');
        },
        async readLang() {
            lang = (await page.getAttribute('html', 'lang'))?.startsWith('bn')
                ? 'bn'
                : 'en';
        },
        word: (key) => words[lang][key],
        button: (key) =>
            page.getByRole('button', { name: words[lang][key], exact: true }),
        async shot(step) {
            await page.screenshot({
                path: `${shots}/${step}-${name}.png`,
                fullPage: true,
            });
        },
        heard: () =>
            page.evaluate(async () => {
                const sum = {
                    sound: 0,
                    picture: 0,
                    bytes: 0,
                    sent: 0,
                    soundSent: 0,
                    /** Streams of a picture that arrive at this moment. */
                    pictureStreams: 0,
                };
                for (const line of window.lines) {
                    if (line.connectionState === 'closed') {
                        continue;
                    }
                    // A stream that the page lets go vanishes from the numbers of the browser with all it had brought: what it was at the
                    // last look is kept, or a picture that is switched off would count backwards.
                    line.arrived ??= new Map();
                    for (const one of (await line.getStats()).values()) {
                        if (one.type === 'inbound-rtp') {
                            line.arrived.set(one.id, {
                                kind: one.kind,
                                bytes: one.bytesReceived,
                                pieces:
                                    one.kind === 'audio'
                                        ? one.packetsReceived
                                        : one.framesDecoded,
                            });
                            sum.pictureStreams += one.kind === 'video' ? 1 : 0;
                        } else if (one.type === 'outbound-rtp') {
                            sum.sent += one.packetsSent;
                            sum.soundSent +=
                                one.kind === 'audio' ? one.packetsSent : 0;
                        }
                    }
                    for (const one of line.arrived.values()) {
                        sum.bytes += one.bytes;
                        sum[one.kind === 'audio' ? 'sound' : 'picture'] +=
                            one.pieces;
                    }
                }

                return sum;
            }),
    };
}

/**
 * A line that lets only so many bits a second come down to the patient: a relay before the call server, with a short queue like a
 * phone's. The switch of the browser for a slow network does not touch the packets of a call (tried: 373 kbps through "200").
 */
async function narrowLine(bits) {
    const [far, near] = [createSocket('udp4'), createSocket('udp4')];
    let back = null;
    let waits = 0;
    let free = 0;
    // The browser still talks into it when the test is done with it.
    let isShut = false;
    near.on('message', (packet, from) => {
        back = from;

        if (!isShut) {
            far.send(packet, CALL_PORT, '127.0.0.1');
        }
    });
    far.on('message', (packet) => {
        const now = performance.now();
        const at = Math.max(now, free);
        if (back === null || at - now > 300 || waits > 200) {
            return;
        }
        waits += 1;
        free = at + (packet.length * 8 * 1000) / bits;
        setTimeout(() => {
            waits -= 1;

            if (!isShut) {
                near.send(packet, back.port, back.address);
            }
        }, free - now);
    });
    await new Promise((done) => near.bind(0, '127.0.0.1', done));

    return {
        port: near.address().port,
        async close() {
            isShut = true;
            await new Promise((done) => setTimeout(done, 400));
            near.close();
            far.close();
        },
    };
}

/** Of 50 pieces of sound a second at least half arrive now. The line of the doctor stays open, so its sum says nothing. */
async function hearsNow(one) {
    const before = (await one.heard()).sound;
    await one.page.waitForTimeout(1000);

    return (await one.heard()).sound - before >= 25;
}

async function until(what, test, limit = 30_000) {
    const began = Date.now();
    while (Date.now() - began < limit) {
        if (await test()) {
            return Date.now() - began;
        }
        await new Promise((done) => setTimeout(done, 100));
    }
    throw new Error(`not within ${limit} ms: ${what}`);
}

const patient = await person('patient', { width: 390, height: 844 });
const doctor = await person('doctor', { width: 1280, height: 900 });
const both = [patient, doctor];
let code = 1;
try {
    // 0. "A doctor now": the patient waits, the duty doctor switches on and says yes.
    if (scene.isLine) {
        for (const one of both) {
            await one.page.goto(scene[one.who].page);
            await one.readLang();
        }
        await patient.page
            .getByText(patient.word('queue.wait.waiting_title'))
            .first()
            .waitFor();
        await patient.shot('0-waiting');
        await doctor.page
            .getByRole('radio', { name: doctor.word('roster.duty.available') })
            .click();
        await doctor
            .button('duty_desk.offer.accept')
            .click({ timeout: 90_000 });
        await doctor.page
            .getByRole('link', { name: doctor.word('duty_desk.patient.call') })
            .waitFor();
        await patient.page
            .getByRole('link', { name: patient.word('queue.wait.call') })
            .waitFor();
        say(
            '0. The patient waited in the line, the duty doctor switched on and said yes, and both pages led to the call.',
        );
    }

    // 1. From the booking to the call, with a press on the button.
    for (const [one, key] of [
        [patient, scene.isLine ? 'queue.wait.call' : 'booking_mine.show.call'],
        [
            doctor,
            scene.isLine ? 'duty_desk.patient.call' : 'booking_office.own.call',
        ],
    ]) {
        if (!scene.isLine) {
            await one.page.goto(scene[one.who].page);
            await one.readLang();
        }
        const [answer] = await Promise.all([
            one.page.waitForResponse(
                (response) =>
                    // The doctor's call is on the page where the notes are written too.
                    [
                        scene[one.who].call,
                        scene[one.who].call.replace(/call$/, 'work'),
                    ].includes(new URL(response.url()).pathname),
            ),
            one.page
                .getByRole('link', { name: one.word(key), exact: true })
                .click(),
        ]);
        assert.equal(answer.status(), 200);
        assert.match(
            answer.headers()['permissions-policy'],
            /camera=\(self\), microphone=\(self\)/,
        );
        await one.button('call.devices.check').waitFor();
        await one.shot('1-before');
    }
    say(
        '1. Both came from the booking to the page of the call with one press.',
    );

    // 2. Both look at their camera and come in.
    const took = {};
    for (const one of both) {
        await one.button('call.devices.check').click();
        await one.page.getByText(one.word('call.devices.both_work')).waitFor();
        await one.shot('2-checked');
        const began = Date.now();
        await one.button('call.join').click();
        await one.button('call.control.leave').waitFor();
        took[one.who] = Date.now() - began;
    }
    say(
        `2. Inside after the press on "Join": patient ${took.patient} ms, doctor ${took.doctor} ms.`,
    );

    // 3. Before the doctor starts nobody hears or sees the other.
    await new Promise((done) => setTimeout(done, 3_000));
    for (const one of both) {
        const { sound, picture } = await one.heard();
        assert.deepEqual(
            { sound, picture },
            { sound: 0, picture: 0 },
            `${one.who} got something before the start`,
        );
    }
    await patient.page.getByText(patient.word('call.waits.start')).waitFor();
    say(
        '3. For three seconds before "Start" neither got a packet of the other.',
    );

    // 4. The doctor starts, and the two hear and see each other.
    const start = doctor.button('call.doctor.start');
    await until('the doctor may start', () => start.isEnabled());
    // What one empty question costs on this server: the seconds after "Start" are to be read beside it.
    const empty = [];
    for (let time = 0; time < 5; time += 1) {
        const asked = Date.now();
        await doctor.page.request.get('/up');
        empty.push(Date.now() - asked);
    }
    console.log(`   An empty question to the server: ${empty.join(', ')} ms.`);
    const began = Date.now();
    await start.click();
    await Promise.all(
        both.map((one) =>
            until(
                `${one.who} hears`,
                async () => (await one.heard()).sound > 0,
            ),
        ),
    );
    const sound = Date.now() - began;
    await Promise.all(
        both.map((one) =>
            until(
                `${one.who} sees`,
                async () => (await one.heard()).picture > 0,
            ),
        ),
    );
    say(
        `4. After "Start" both heard each other within ${sound} ms and saw each other within ${Date.now() - began} ms.`,
    );
    for (const one of both) {
        console.log(`   ${one.who}: ${await one.since(began)}`);
    }
    await new Promise((done) => setTimeout(done, 5_000));
    for (const one of both) {
        const first = await one.heard();
        await new Promise((done) => setTimeout(done, 2_000));
        const second = await one.heard();
        const got = {
            sound: second.sound - first.sound,
            picture: second.picture - first.picture,
        };
        say(
            `   ${one.who}: ${got.sound} pieces of sound and ${got.picture} pictures in two seconds.`,
        );
        // 100 pieces are the whole sound of two seconds. How many pictures come depends on the PC that draws both.
        assert.ok(
            got.sound > 90 && got.picture > 0,
            `${one.who}: the talk stands still`,
        );
        await one.shot('4-talking');
    }

    // 5 to 8 are the same for both ways into a call; one of them walks them.
    if (!scene.isLine) {
        // 5. The patient's page is loaded again in the middle: back in the same call.
        await patient.page.reload();
        await patient.button('call.devices.check').click();
        const joined = Date.now();
        await patient.button('call.join').click();
        await patient.button('call.control.leave').waitFor();
        const back = await until(
            'the patient hears again',
            async () => (await patient.heard()).sound > 0,
        );
        await until('the doctor hears the patient again', async () => {
            const first = (await doctor.heard()).sound;
            await new Promise((done) => setTimeout(done, 1_000));

            return (await doctor.heard()).sound - first > 30;
        });
        say(
            `5. After loading the page again the patient is back in the call and hears after ${back} ms.`,
        );
        console.log(`   patient, from "Join": ${await patient.since(joined)}`);

        // 5b. Beside the call: a line each way, and a photo of a paper that the doctor opens while the two go on talking.
        // The live line is off in this journey, so all of it comes by the question every ten seconds.
        const beside = (one, what) =>
            one.page.getByRole('region', {
                name: one.word(`call.${what}.title`),
            });
        for (const [from, to, text] of [
            [patient, doctor, 'The pain is on the left side.'],
            [doctor, patient, 'Please show me the paper of the last visit.'],
        ]) {
            await beside(from, 'chat').getByRole('textbox').fill(text);
            await beside(from, 'chat')
                .getByRole('button', { name: from.word('call.chat.send') })
                .click();
            const ms = await until(`${to.who} reads the line`, () =>
                beside(to, 'chat').getByText(text).isVisible(),
            );
            assert.ok(ms < 12_000, `${to.who} read the line after ${ms} ms`);
        }
        await beside(patient, 'papers')
            .locator('input[type=file]')
            .setInputFiles({
                name: 'paper.png',
                mimeType: 'image/png',
                buffer: await doctor.page.screenshot(),
            });
        await beside(doctor, 'papers')
            .getByRole('button', { name: doctor.word('call.papers.open') })
            .first()
            .click();
        await until('the doctor sees the paper', () =>
            doctor.page
                .getByRole('dialog')
                .locator('img')
                .evaluate((img) => img.complete && img.naturalWidth > 0),
        );
        await doctor.shot('5b-paper');
        await doctor.page
            .getByRole('dialog')
            .getByRole('button', { name: doctor.word('call.papers.close') })
            .first()
            .click();
        assert.ok(
            await hearsNow(doctor),
            'the doctor hears on beside the paper',
        );
        await patient.shot('5b-beside');
        say(
            '5b. Beside the call, without the live line, a message went each way, and the doctor opened the paper of the patient while the sound went on.',
        );

        // 6. The patient's line carries only 200 kbps down: the sound stays whole from the fifth second on, for a minute.
        const line = await narrowLine(200_000);
        await patient.page.evaluate((port) => {
            window.narrowPort = port;
        }, line.port);
        await patient.button('call.control.leave').click();
        await patient.button('call.devices.check').click();
        await patient.button('call.join').click();
        await until(
            'the patient hears through the narrow line',
            async () => (await patient.heard()).sound > 0,
        );
        await new Promise((done) => setTimeout(done, 5_000));
        const [heardBefore, sentBefore] = await Promise.all([
            patient.heard(),
            doctor.heard(),
        ]);
        await new Promise((done) => setTimeout(done, 60_000));
        const [heardAfter, sentAfter] = await Promise.all([
            patient.heard(),
            doctor.heard(),
        ]);
        await patient.shot('6-weak');
        const arrived =
            (heardAfter.sound - heardBefore.sound) /
            (sentAfter.soundSent - sentBefore.soundSent);
        const kbps = Math.round(
            ((heardAfter.bytes - heardBefore.bytes) * 8) / 60_000,
        );
        say(
            `6. With 200 kbps down for a minute ${(arrived * 100).toFixed(1)} of 100 pieces of sound arrived, ${heardAfter.picture - heardBefore.picture} pictures, ${kbps} kbps in all. Streams of a picture: ${heardBefore.pictureStreams} before the minute, ${heardAfter.pictureStreams} after it.`,
        );
        assert.ok(kbps < 230, `the line was never narrow: ${kbps} kbps`);
        assert.ok(arrived >= 0.95, 'the sound did not win');
        assert.ok(
            heardAfter.picture >= heardBefore.picture,
            'a count went backwards',
        );
        await patient.page.evaluate(() => {
            window.narrowPort = null;
        });
        await line.close();

        // 7. From the press on "Join" to the first sound, ten times; the slowest counts.
        const times = [];
        for (let time = 0; time < 10; time += 1) {
            await patient.button('call.control.leave').click();
            await patient.button('call.devices.check').click();
            await patient.page
                .getByText(patient.word('call.devices.both_work'))
                .waitFor();
            assert.equal(
                (await patient.heard()).sound,
                0,
                'the old line is still open',
            );
            const pressed = Date.now();
            await patient.button('call.join').click();
            await until(
                'the first sound',
                async () => (await patient.heard()).sound > 0,
            );
            times.push(Date.now() - pressed);

            if (times.at(-1) > JOIN_LIMIT_MS) {
                say(
                    `   slow, ${times.at(-1)} ms: ${await patient.since(pressed)}`,
                );
            }
        }
        await until('the doctor hears the one who came back', () =>
            hearsNow(doctor),
        );
        say(
            `7. From "Join" to the first sound, ten times: ${times.join(', ')} ms. The doctor hears the patient too.`,
        );
        assert.ok(
            Math.max(...times) < JOIN_LIMIT_MS,
            `the slowest heard after ${Math.max(...times)} ms`,
        );

        // Ten times in a minute is nearly all that the limiter call_token gives one person (12), and it is right so: a new minute.
        await patient.page.waitForTimeout(61_000);

        // 8. The same person on a second device: it says so and stays out, and may take the call over.
        const second = await person(
            'patient',
            { width: 768, height: 1024 },
            'second',
        );
        await second.page.goto(scene.patient.call);
        await second.readLang();
        await second.button('call.devices.check').click();
        // The server counts the first device as "in" from its own look on, a moment after the first sound: only then has it something to say.
        await until('the server has seen the first device', async () => {
            const answer = await patient.page.request.get(
                `${scene.patient.call}/state`,
                { headers: { Accept: 'application/json' } },
            );

            return answer.ok() && (await answer.json()).me?.isIn === true;
        });
        await second.button('call.join').click();
        await second.page
            .getByText(second.word('call.problem.other_device'))
            .waitFor();
        assert.equal((await second.heard()).sound, 0);
        await second.shot('8-stays-out');
        await second.button('call.problem.here').click();
        await until(
            'the second device hears',
            async () => (await second.heard()).sound > 0,
        );
        await until(
            'the first device is out',
            async () =>
                !(await patient.button('call.control.leave').isVisible()),
        );
        await patient.shot('8-taken-over');
        await second.context.close();
        // It still stands on "you are in this call on another device", with one button to bring the call back.
        await patient.button('call.problem.here').click();
        await until(
            'the first device is back',
            async () => (await patient.heard()).sound > 0,
        );
        await until('the doctor hears the first device again', () =>
            hearsNow(doctor),
        );
        say(
            '8. A second device said that the call runs elsewhere and stayed out, took it over when asked, and gave it back.',
        );
    }

    // Up to here not one fault. When a room is closed under it, the library itself writes that its two channels were cut.
    assert.deepEqual(
        both.flatMap((one) => one.faults),
        [],
    );
    const cut =
        /DataChannel error on \w+: User-Initiated Abort|publisher data channel '\w+' closed unexpectedly/;

    // 9. The doctor ends, and it is over for both.
    await doctor.button('call.doctor.end').first().click();
    const dialog = doctor.page
        .getByRole('dialog')
        .or(doctor.page.getByRole('alertdialog'));
    await doctor.shot('9-ending');
    await dialog
        .getByRole('button', {
            name: doctor.word('call.doctor.end'),
            exact: true,
        })
        .click();
    await until(
        'the patient is out',
        async () => !(await patient.button('call.control.leave').isVisible()),
    );
    for (const one of both) {
        await until(`line, camera and microphone are off: ${one.who}`, () =>
            one.page.evaluate(
                () =>
                    window.devices.length > 0 &&
                    window.devices.every(
                        (track) => track.readyState === 'ended',
                    ) &&
                    window.lines.every(
                        (line) => line.signalingState === 'closed',
                    ),
            ),
        );
    }
    await Promise.all(both.map((one) => one.shot('9-paused')));
    // Less than five minutes together: the doctor is asked, and only the answer ends it.
    await doctor.page
        .getByRole('radio', { name: doctor.word('call.enough.yes') })
        .click();
    await doctor.button('call.enough.send').click();
    for (const one of both) {
        await one.page
            .getByText(one.word('call.end.over.title'))
            .first()
            .waitFor();
    }
    await Promise.all(both.map((one) => one.shot('9-ended')));
    say(
        '9. The doctor ended the call: camera and microphone went off on both sides, the doctor answered, and it was over on both pages.',
    );

    // 9b. From the line: the seat of the doctor is free for the next patient, and the waiting page says that it is over.
    if (scene.isLine) {
        await doctor.page
            .getByRole('link', { name: doctor.word('call.back') })
            .click();
        await until('the doctor is there for the next patient', () =>
            doctor.page
                .getByRole('radio', {
                    name: doctor.word('roster.duty.available'),
                })
                .isChecked(),
        );
        await patient.page.goto(scene.patient.page);
        await patient.page
            .getByText(patient.word('queue.wait.ended_title'))
            .first()
            .waitFor();
        await Promise.all(both.map((one) => one.shot('9b-after')));
        say(
            '9b. The doctor was back at the desk and free for the next patient, and the waiting page said that it is over.',
        );
    }

    const slowest = Math.max(took.patient, took.doctor);
    assert.ok(
        slowest < JOIN_LIMIT_MS,
        `the slowest came in after ${slowest} ms`,
    );
    const own = new Set([
        new URL(origin).host,
        process.env.CALL_HOST,
        new URL(scene.live).host,
    ]);
    for (const one of both) {
        assert.deepEqual(
            [...one.hosts].filter((host) => host !== '' && !own.has(host)),
            [],
            `${one.who} asked somebody else`,
        );
    }
    assert.deepEqual(
        both.flatMap((one) => one.faults).filter((fault) => !cut.test(fault)),
        [],
    );
    say('10. No fault on either page, and nobody else was asked for anything.');
    code = 0;
} catch (error) {
    console.error(error);
    for (const one of both) {
        await one.shot('failed').catch(() => {});
        console.error(
            `${one.who}: ${one.page.url()}`,
            await one.heard().catch(() => null),
            one.faults,
        );
    }
} finally {
    await writeFile(`${shots}/said.txt`, `${said.join('\n')}\n`);
    await browser.close();
}
process.exit(code);
