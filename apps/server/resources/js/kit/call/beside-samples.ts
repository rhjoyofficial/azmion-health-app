// A full chat, papers and invitations as the server gives them, for the pictures of both call pages in the real browser: long names, a
// word without a break, and a paper of each kind.
import { talkingState } from './samples';
import type {
    CallInvitations,
    CallMessage,
    CallMessages,
    CallPapers,
    CallState,
} from '@/types/calls-pages';

const doctorName = 'অধ্যাপক ডা. মোহাম্মদ আব্দুল্লাহ আল মামুন';

const line = (
    number: number,
    body: string,
    isMe: boolean,
    name: string | null,
): CallMessage => ({
    id: `m${number}`,
    body,
    name,
    isMe,
    isDoctor: name === doctorName,
    sentAt: `2027-01-15T07:0${number}:00Z`,
});

/** The doctor before wrote the first line: both kinds of page say from where on somebody else has the call. */
const messages: CallMessage[] = [
    line(1, 'আপনার জ্বর কত দিন ধরে?', false, doctorName),
    line(2, 'তিন দিন। রাতে বেশি থাকে, সকালে কমে যায়।', true, null),
    line(
        3,
        'Paracetamol/Caffeine_500mg+65mg_twelve-tablets-a-strip',
        false,
        doctorName,
    ),
    line(4, 'এক বেলায় একটি।\nখাওয়ার পরে খাবেন।', false, null),
];

export const besideMessages: CallMessages = {
    messages,
    isOpen: true,
    hasMore: false,
    takenOver: { name: doctorName, at: '2027-01-15T07:01:30Z' },
};

const papers: CallPapers = {
    papers: [
        {
            id: 'v1',
            title: 'ভিডিও পরামর্শের কাগজ, ১৫ জানুয়ারি ২০২৭',
            name: 'মোছাম্মৎ রহিমা খাতুন চৌধুরী',
            sentAt: '2027-01-15T07:03:00Z',
            kind: 'image',
            url: '/app/calls/papers/f1?signature=s',
        },
        {
            id: 'v2',
            title: 'Blood_report_of_the_diagnostic_centre_Dhanmondi_2027.pdf',
            name: null,
            sentAt: '2027-01-15T07:04:00Z',
            kind: 'image',
            url: '/app/calls/papers/f2?signature=s',
        },
    ],
    isOpen: true,
};

const invitations: CallInvitations = {
    invitations: [
        {
            id: 'i1',
            phone: '*******678',
            state: 'waiting',
            expiresAt: '2027-01-15T07:30:00Z',
        },
        {
            id: 'i2',
            phone: '*******111',
            state: 'accepted',
            expiresAt: '2027-01-15T07:30:00Z',
        },
    ],
    codeMinutes: 30,
};

/** The answer of the server for each address of a call page; a written line comes back as the own one. */
export function besideServer(
    state: CallState = talkingState,
): (url: string, options?: { method?: string; body?: unknown }) => unknown {
    const held = [...messages];
    const ok = (data: unknown, status = 200) => ({ ok: true, status, data });

    return (url, options) => {
        const path = url.split('?')[0];

        if (path.endsWith('/messages')) {
            if (options?.method === 'GET') {
                const after = new URLSearchParams(url.split('?')[1]).get(
                    'after',
                );
                const from = held.findIndex(({ id }) => id === after) + 1;

                return ok({ ...besideMessages, messages: held.slice(from) });
            }
            const { body } = (options?.body ?? { body: '' }) as {
                body: string;
            };
            const mine = line(held.length + 1, body, true, null);
            held.push(mine);

            return ok(mine, 201);
        }

        if (path.endsWith('/papers')) {
            return ok(papers);
        }

        if (path.endsWith('/invitations')) {
            return ok(invitations);
        }

        return path.endsWith('/state')
            ? ok(state)
            : { ok: true, status: 204, data: null };
    };
}
