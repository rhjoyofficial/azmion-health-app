import type {
    DoctorAnswerPage,
    HelperLine,
    HelperPage,
    HelperTalk,
} from '@/types/helper-pages';

export const helperLine = (over: Partial<HelperLine> = {}): HelperLine => ({
    id: 'l1',
    isMe: false,
    kind: 'topic',
    text: 'Drink water often.',
    refusedFor: null,
    topic: null,
    content: null,
    doctorKind: null,
    sentAt: '2027-01-15T07:05:00Z',
    ...over,
});

export const helperTalk = (over: Partial<HelperTalk> = {}): HelperTalk => ({
    id: 't1',
    personId: 'p1',
    level: 'normal',
    isOpen: true,
    isWaiting: false,
    lines: [
        helperLine({
            id: 'q1',
            isMe: true,
            kind: 'question',
            text: 'My throat is dry.',
        }),
        helperLine({
            id: 'a1',
            topic: { titleBn: 'শুকনো গলা', titleEn: 'A dry throat' },
            doctorKind: {
                slug: 'ent',
                nameBn: 'নাক কান গলা',
                nameEn: 'Ear, nose and throat',
            },
        }),
    ],
    hasMore: false,
    doctor: {
        canSend: true,
        isOnDuty: true,
        feeTaka: 0,
        chatId: null,
        fee: null,
    },
    help: null,
    ...over,
});

export const helperPage = (over: Partial<HelperPage> = {}): HelperPage => ({
    barName: null,
    person: { id: 'p1', name: 'Rahima Begum' },
    isOpen: true,
    rule: {
        bn: 'এই সহায়ক শুধু সাধারণ তথ্য দেয়।',
        en: 'This helper gives general information only.',
    },
    topics: [
        { code: 'dry_throat', titleBn: 'শুকনো গলা', titleEn: 'A dry throat' },
    ],
    medicines: [{ id: 'm1', name: 'Napa 500 mg' }],
    values: [],
    longest: 1000,
    talk: null,
    talksUrl: '/app/helper/talks',
    emergencyUrl: '/app/people/p1/emergency',
    doctorsUrl: '/app/people/p1/book/doctors',
    ...over,
});

export const help = {
    number: '999',
    helplines: [
        {
            id: 'h1',
            number: '16263',
            nameBn: 'স্বাস্থ্য বাতায়ন',
            nameEn: 'Shasthyo Batayon',
        },
    ],
    hospitals: [],
} as unknown as NonNullable<HelperTalk['help']>;

export const doctorAnswer = (
    over: Partial<DoctorAnswerPage['chat']> = {},
): DoctorAnswerPage => ({
    barName: null,
    person: { name: 'Rahima Begum' },
    chat: {
        id: 'c1',
        state: 'waiting',
        fee: null,
        paid: null,
        lines: [
            {
                id: 'x1',
                isDoctor: false,
                text: 'My throat is dry.',
                doctor: null,
                at: '2027-01-15T07:05:00Z',
            },
        ],
        hasMore: false,
        isFromHelper: true,
        ...over,
    },
    bookUrl: '/app/people/p1/book',
    helperUrl: '/app/helper?person=p1',
});
