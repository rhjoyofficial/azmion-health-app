// One message text as the server gives it, for the tests and the pictures of AD-37.
import type {
    MessageTextPage,
    MessageTextRow,
    MessageTextSide,
    MessageTextWords,
    MessageTextsPage,
} from './types';

export const words = (
    change: Partial<MessageTextWords> = {},
): MessageTextWords => ({
    id: 'v-1',
    number: 1,
    title: null,
    body: '{{brand}}: your consult is booked for {{date}} at {{time}}.',
    preview: {
        title: null,
        body: 'Dorodi: your consult is booked for 15/01/2027 at 5:30 pm.',
    },
    parts: 1,
    costs: null,
    at: '2027-01-10T10:00:00+06:00',
    by: null,
    ...change,
});

export const draft = words({
    id: 'v-2',
    number: 2,
    body: '{{brand}}: see you on {{date}} at {{time}}.',
    preview: {
        title: null,
        body: 'Dorodi: see you on 15/01/2027 at 5:30 pm.',
    },
    by: 'Rima Writer',
});

export const side = (
    change: Partial<MessageTextSide> = {},
): MessageTextSide => ({
    version: 'W/"en-1"',
    live: words(),
    draft: null,
    old: [],
    values: ['brand', 'date', 'time'],
    titleValues: [],
    mustKeep: [],
    saveUrl: '/admin/message-texts/v-1',
    publishUrl: null,
    ...change,
});

const bangla = side({
    version: 'W/"bn-1"',
    live: words({
        id: 'b-1',
        body: '{{brand}}: পরামর্শ ঠিক হয়েছে: {{date}}, {{time}}। অ্যাপে দেখুন।',
        preview: {
            title: null,
            body: 'দরদী: পরামর্শ ঠিক হয়েছে: 15/01/2027, 5:30 pm। অ্যাপে দেখুন।',
        },
    }),
    saveUrl: '/admin/message-texts/b-1',
});

export const textPage = (
    en: Partial<MessageTextSide> = {},
    change: Partial<MessageTextPage> = {},
): MessageTextPage => ({
    textKey: 'booking.confirmed',
    name: 'Booking confirmed',
    area: 'booking',
    channel: 'sms',
    pot: 'normal',
    mostParts: 6,
    mayPublish: false,
    texts: { bn: bangla, en: side(en) },
    backUrl: '/admin/message-texts',
    ...change,
});

/** What an admin sees: a draft that waits, costs two SMS, and one earlier version. */
export const adminPage = (): MessageTextPage =>
    textPage(
        {
            version: 'W/"en-2"',
            draft: { ...draft, parts: 2, costs: 2 },
            publishUrl: '/admin/message-texts/v-1/publish',
            old: [
                {
                    ...words({ id: 'v-0', number: 0, by: 'Anis Admin' }),
                    restoreUrl: '/admin/message-texts/v-0/restore',
                },
            ],
        },
        { mayPublish: true },
    );

/** The words of a mail, with a title and values that may not be taken out. */
export const mailPage = (): MessageTextPage => {
    const mail = words({
        title: '{{brand}}: new booking',
        body: 'A patient booked your time on {{date}} at {{time}}.',
        preview: {
            title: 'Dorodi: new booking',
            body: 'A patient booked your time on 15/01/2027 at 5:30 pm.',
        },
        parts: null,
    });

    return textPage(
        {
            live: mail,
            mustKeep: ['link'],
            values: ['brand', 'date', 'link'],
            titleValues: ['brand'],
        },
        { channel: 'email', pot: null, name: 'New booking' },
    );
};

export const textRow = (
    change: Partial<MessageTextRow> = {},
): MessageTextRow => ({
    id: 'b-1',
    key: 'booking.confirmed',
    name: 'Booking confirmed',
    area: 'booking',
    channel: 'sms',
    words: {
        bn: '{{brand}}: পরামর্শ ঠিক হয়েছে: {{date}}, {{time}}। অ্যাপে দেখুন।',
        en: '{{brand}}: your consult is booked for {{date}} at {{time}}.',
    },
    parts: { bn: 1, en: 2 },
    waiting: [],
    ...change,
});

export const textList = (): MessageTextsPage => ({
    rows: {
        data: [
            textRow({ waiting: ['bn', 'en'] }),
            textRow({
                id: 'b-2',
                key: 'accounts.dependant_deletion_last_notice',
                name: 'Last notice before the record of a family member is deleted',
                area: 'accounts',
                channel: 'in_app',
                parts: { bn: null, en: null },
            }),
        ],
        meta: { limit: 20, has_more: true, next_cursor: 'c2' },
        links: { next: '/admin/message-texts?cursor=c2' },
    },
    areaKeys: ['accounts', 'booking'],
});
