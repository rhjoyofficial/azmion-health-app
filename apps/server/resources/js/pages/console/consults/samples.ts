// The writing page with nothing written yet, and with one medicine. The medicines are the practice names of the sample data.
import type {
    RxCheck,
    RxDraft,
    RxLine,
    RxWritingPage,
} from '@/types/prescriptions-pages';

const here = '/console/consults/c1/prescription';

export const clean: RxCheck = {
    findings: [],
    pairs: 3,
    contents: 12,
    pregnancyRules: 2,
    sampleRules: false,
};

export const paracetamol: RxLine = {
    key: 'line-1',
    medicineId: 'm1',
    name: 'PARATEST',
    strength: '500 mg',
    contents: [{ id: 'i1', name: 'paracetamol' }],
    route: 'oral',
    kind: 'marks',
    unit: 'tablet',
    morning: '1',
    noon: '0',
    night: '1',
    amount: null,
    maxPerDay: null,
    everyHours: null,
    stepDays: null,
    weekDays: null,
    monthDay: null,
    food: 'after_food',
    foodMinutes: null,
    days: 5,
    untilNextVisit: false,
    ownWords: null,
    ownWordsAgree: false,
    continuesKey: null,
    priorPaperId: null,
    priorPaperSeen: false,
    sentence: {
        bn: '1+0+1. সকালে 1টি ট্যাবলেট, রাতে 1টি ট্যাবলেট',
        en: '1+0+1. 1 tablet in the morning, 1 tablet at night',
    },
};

export const written: RxDraft = {
    prescriptionId: 'p1',
    number: 'RX-2027-000001',
    versionNo: 1,
    version: 'v1',
    savedAt: '2027-01-15T06:05:00Z',
    changeReason: null,
    diagnosis: 'Fever',
    adviceBn: null,
    adviceEn: null,
    followUpAfterDays: null,
    facts: {
        allergies: { answer: 'none', said: [] },
        pregnancy: null,
        weight: { kg: null, not_known: false, said_by: null },
        age_years: null,
    },
    lines: [paracetamol],
    tests: [],
    check: clean,
    actions: {
        sign: '/console/prescriptions/p1/sign',
        change: '/console/prescriptions/p1/change',
        cancel: '/console/prescriptions/p1/cancel',
        privateWarnings: null,
    },
};

export const emptyPage: RxWritingPage = {
    consult: {
        id: 'c1',
        status: 'ended',
        mode: 'video',
        label: 'first',
        outcome: 'enough',
        videoSeconds: 600,
        endedAt: '2027-01-15T06:00:00Z',
        closedAt: null,
        closeKind: null,
        openPoints: [],
    },
    patient: {
        name: 'Rahima Begum',
        age: 34,
        sex: 'female',
        asked: { age: false, pregnancy: false, weight: false },
        allergies: [],
        running: [],
        papers: [],
    },
    draft: null,
    refusal: null,
    signed: null,
    missingForSigning: [],
    officePhone: '09612345678',
    reasonMinChars: 10,
    choices: {
        units: ['tablet', 'capsule', 'ml'],
        kinds: [
            'marks',
            'every_days',
            'weekly',
            'monthly',
            'every_hours',
            'as_needed',
            'once',
        ],
    },
    actions: {
        page: here,
        save: here,
        preview: `${here}/preview`,
        allergy: `${here}/allergies`,
        close: '/console/consults/c1/close',
        search: '/console/medicines',
        back: '/console/bookings/b1',
    },
    ownStepUp: { url: '/step-up', method: 'pin', minutes: 10 },
};

export const writtenPage: RxWritingPage = { ...emptyPage, draft: written };
