// Made-up states of the pages inside a session, for their tests alone (plan-WP-24, part 24c).
import { consentStep, intakeStep } from '@/kit/booking/test-fixtures';
import { patientPage } from '@/kit/call/samples';
import { consult } from '@/pages/patient/booking/mine-fixtures';
import type {
    HelpBookingPageProps,
    HelpHomePageProps,
} from '@/types/assist-pages';
import type {
    BookingDoctorsPage,
    BookingEmergencyPage,
    BookingStartPage,
    BookingTimesPage,
} from '@/types/booking-pages';
import type { CallPage } from '@/types/calls-pages';
import type { WaitPage } from '@/types/payment-pages';

export const AT = '/hw/sessions/s1';
const long = 'Mosammat Rahima Khatun Chowdhury Bhuiyan';

export const home: HelpHomePageProps = {
    patient: { name: long, age: 41, sex: 'female' },
    endsAt: '2027-01-15T12:00:00Z',
    bookings: [
        {
            id: 'b1',
            url: `${AT}/bookings/b1`,
            facts: { ...consult, status: 'pending_payment' },
        },
        { id: 'b2', url: `${AT}/bookings/b2`, facts: consult },
    ],
    bookUrl: `${AT}/book`,
    endUrl: `${AT}/end`,
};

export const booking: HelpBookingPageProps = {
    barName: long,
    booking: { ...consult, status: 'pending_payment' },
    payBy: '2027-01-15T07:10:00Z',
    serverNow: '2027-01-15T07:00:00.000Z',
    form: {
        questions: intakeStep.questions,
        saveUrl: `${AT}/bookings/b1/intake`,
    },
    isFormWritten: false,
    consent: {
        isGiven: false,
        texts: [
            { ...consentStep.text!, locale: 'bn', version: 3 },
            {
                ...consentStep.text!,
                locale: 'en',
                version: 4,
                title: 'Consent to the consult',
                body: 'I agree to this consult by video.',
            },
        ],
        codeUrl: `${AT}/bookings/b1/consent/code`,
        giveUrl: `${AT}/bookings/b1/consent`,
    },
    pay: {
        lines: [{ kind: 'doctor_service', taka: 1200 }],
        toPayTaka: 1200,
        url: `${AT}/bookings/b1/pay`,
        checkedUntil: null,
        isPractice: true,
    },
    callUrl: null,
    homeUrl: AT,
    problem: null,
    codeMinutes: 5,
};

export const paid: HelpBookingPageProps = {
    ...booking,
    booking: consult,
    payBy: null,
    form: null,
    isFormWritten: true,
    consent: { ...booking.consent, isGiven: true, texts: [] },
    pay: null,
    callUrl: `${AT}/consults/c1/call`,
};

const help: BookingStartPage['help'] = {
    number: '999',
    helplines: [
        {
            id: 'h1',
            nameBn: 'স্বাস্থ্য বাতায়ন',
            nameEn: 'Shastho Batayon health line',
            number: '16263',
            available: null,
        },
    ],
    hospitals: [],
};

export const start: BookingStartPage = {
    barName: long,
    bookingOpen: true,
    coverage: 'covered',
    outsideText: null,
    profileUrl: null,
    consentUrl: null,
    consentWaits: null,
    dangerList: {
        version: 'v1',
        signs: [
            {
                id: 'one',
                labelBn: 'বুকে ব্যথা বা চাপ লাগছে',
                labelEn: 'Chest pain or pressure',
            },
        ],
    },
    clearUntil: null,
    checkUrl: `${AT}/danger-checks`,
    nextUrl: `${AT}/book/doctors`,
    doctorId: null,
    to: null,
    emergencyUrl: `${AT}/emergency`,
    help,
};

const doctor: BookingTimesPage['doctor'] = {
    id: 'd1',
    name: 'সাদিয়া ইসলাম চৌধুরী (নমুনা)',
    title: 'অধ্যাপক ডা.',
    photoUrl: null,
    photoSmallUrl: null,
    specialities: ['মেডিসিন'],
    qualificationLine: 'MBBS, FCPS (Medicine), MD (Internal Medicine)',
    bmdcNumber: 'A-00001',
    languages: ['bn', 'en'],
    feeFromTaka: 1500,
    nextFreeAt: '2027-01-16T10:30:00Z',
    isSample: true,
};

export const doctors: BookingDoctorsPage = {
    barName: long,
    doctors: {
        data: [{ doctor, timesUrl: `${AT}/book/doctors/d1` }],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    specialities: [{ slug: 'a', name: 'মেডিসিন' }],
    bookingOpen: true,
    referral: null,
    checkUrl: null,
    emergencyUrl: `${AT}/emergency`,
};

export const times: BookingTimesPage = {
    barName: long,
    doctor,
    day: '2027-01-16',
    days: [
        { day: '2027-01-15', free: 0 },
        { day: '2027-01-16', free: 1 },
    ],
    times: [
        {
            id: 't1',
            startsAt: '2027-01-16T10:30:00Z',
            endsAt: '2027-01-16T10:45:00Z',
            modes: ['video', 'audio'],
            prices: { video: 1500, audio: 1200 },
        },
    ],
    holdMinutes: 10,
    ownDoctor: null,
    referral: null,
    bookUrl: `${AT}/bookings`,
    dangerCheckId: 'c1',
    bookingsUrl: AT,
    startUrl: `${AT}/book`,
    doctorsUrl: `${AT}/book/doctors`,
    emergencyUrl: `${AT}/emergency`,
};

export const emergency: BookingEmergencyPage = {
    barName: long,
    help,
    place: null,
    areasUrl: '/api/v1/emergency-help/areas',
    leftUrl: `${AT}/danger-checks/c1/left`,
    doctorNowUrl: null,
    homeUrl: AT,
};

export const wait: WaitPage = {
    state: { status: 'failed', ends: 'failed' },
    stateUrl: `${AT}/payments/p1/state`,
    bookingUrl: `${AT}/bookings/b1`,
    isOrder: false,
    isChat: false,
    payAgainUrl: `${AT}/bookings/b1`,
    paymentUrl: null,
};

const room = `${AT}/consults/c1/call`;

export const call: CallPage = {
    ...patientPage,
    role: 'health_worker',
    urls: {
        ...patientPage.urls,
        token: `${room}/token`,
        state: `${room}/state`,
        tried: `${room}/tried`,
        published: `${room}/published`,
        leave: `${room}/leave`,
        numbers: `${room}/numbers`,
        messages: null,
        papers: null,
        ringAnswer: null,
        ringDecline: null,
        takeConsentBack: null,
        back: `${AT}/bookings/b1`,
    },
};
