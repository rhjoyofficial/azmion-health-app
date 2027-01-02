// The props of the pages of 18b: measured values and dangerous ones (plan-WP-18). The person is Rahima; every name and number is made
// up. Test files only: no page imports this.
import type {
    DutyAlertPageProps,
    DutyAlertsPageProps,
    PatientAlert,
    ValueRow,
    ValuesForm,
    VaultAlertPageProps,
    VaultValueHistoryPageProps,
    VaultValuesPageProps,
} from '@/types/vault-pages';

const personName = 'Rahima Begum';
const vault = '/app/people/p1/vault';
const desk = '/console/critical-alerts';

export const potassium: ValueRow = {
    name: 'Potassium',
    number: '6.80',
    unit: 'mmol/L',
    range: { low: '3.5', high: '5.1' },
    isOutsideRange: true,
    isDangerous: true,
    warning: null,
    observedAt: '2026-12-29T04:30:00+00:00',
    source: 'report',
    isReportWithdrawn: false,
    historyUrl: `${vault}/values/t3`,
    paperUrl: null,
    deleteUrl: null,
};

export const glucose: ValueRow = {
    ...potassium,
    name: 'Glucose',
    number: '5.4',
    range: null,
    isOutsideRange: false,
    isDangerous: false,
    source: 'wellness',
    historyUrl: `${vault}/values/t1`,
};

export const homeForm: ValuesForm = {
    isOpen: true,
    source: 'wellness',
    paper: null,
    kinds: [
        { id: 't1', name: 'Glucose', unit: 'mmol/L', otherUnit: 'mg/dL' },
        { id: 't2', name: 'Pulse', unit: '/min', otherUnit: null },
    ],
    maxValues: 10,
    now: '2026-12-30T18:05',
    saveUrl: `${vault}/values`,
};

export const reportForm: ValuesForm = {
    ...homeForm,
    source: 'report',
    paper: { id: 'i1', title: 'Blood test', occurredOn: '2026-12-28' },
};

export const patientAlert: PatientAlert = {
    message: 'This value can be dangerous. Go to a hospital now.',
    isAnswered: false,
    answeredAt: null,
    value: { ...potassium, historyUrl: null },
    help: {
        number: '999',
        helplines: [
            {
                id: 'h1',
                nameBn: 'স্বাস্থ্য বাতায়ন',
                nameEn: 'Health line',
                number: '16263',
                available: null,
            },
        ],
        hospitals: [
            {
                id: 'o1',
                nameBn: 'নমুনা হাসপাতাল',
                nameEn: 'Sample Hospital',
                kind: 'government',
                phone: null,
                address: null,
                hasEmergency: true,
                lat: null,
                lng: null,
            },
        ],
    },
};

export const values: VaultValuesPageProps = {
    personName,
    barName: null,
    values: [potassium, glucose],
    form: homeForm,
    saved: null,
    alertUrl: null,
    backUrl: vault,
};

export const history: VaultValueHistoryPageProps = {
    personName,
    barName: null,
    name: 'Potassium',
    values: {
        data: [
            {
                ...potassium,
                historyUrl: null,
                paperUrl: `${vault}/items/i1`,
            },
            {
                ...potassium,
                number: '4.1',
                isDangerous: false,
                isOutsideRange: false,
                observedAt: '2026-11-02T04:30:00+00:00',
                historyUrl: null,
                deleteUrl: `${vault}/values/v2`,
            },
        ],
        meta: { limit: 20, has_more: false, next_cursor: null },
        links: { next: null },
    },
    alertUrl: null,
    backUrl: `${vault}/values`,
};

export const alertPage: VaultAlertPageProps = {
    personName,
    barName: null,
    alert: patientAlert,
    valuesUrl: `${vault}/values`,
};

export const dutyAlerts: DutyAlertsPageProps = {
    tab: 'open',
    alerts: [
        {
            name: 'Potassium',
            raisedAt: '2026-12-30T11:50:00+00:00',
            state: 'waiting',
            secondsLeft: 601,
            isNobodyTold: false,
            url: `${desk}/a1`,
        },
        {
            name: 'Glucose',
            raisedAt: '2026-12-30T10:10:00+00:00',
            state: 'escalated',
            secondsLeft: null,
            isNobodyTold: true,
            url: `${desk}/a2`,
        },
    ],
    nextUrl: null,
    isOnDuty: true,
};

/** Before anybody has it. */
export const waitingAlert: DutyAlertPageProps = {
    state: 'waiting',
    secondsLeft: 601,
    raisedAt: '2026-12-30T11:50:00+00:00',
    escalatedAt: null,
    escalation: null,
    isNobodyTold: false,
    person: { name: personName, age: 61, sex: 'female' },
    value: {
        name: 'Potassium',
        number: '6.80',
        unit: 'mmol/L',
        range: { low: '3.5', high: '5.1' },
        observedAt: '2026-12-29T04:30:00+00:00',
        isFromReport: true,
        isReportWithdrawn: false,
    },
    latest: null,
    limits: { low: '2.5', high: '6.5' },
    taken: null,
    holder: null,
    outcomes: [],
    acknowledgeUrl: `${desk}/a1/acknowledge`,
    takeOverUrl: null,
    outcomeUrl: null,
    numberUrl: null,
    callUrl: null,
    emergencyUrl: null,
    backUrl: desk,
};

/** This doctor has it. */
export const ownAlert: DutyAlertPageProps = {
    ...waitingAlert,
    state: 'taken',
    secondsLeft: 900,
    taken: { at: '2026-12-30T11:55:00+00:00', by: 'Dr. Anwar Hossain' },
    holder: { id: 'u1', name: 'Dr. Anwar Hossain', isYou: true },
    acknowledgeUrl: null,
    outcomeUrl: `${desk}/a1/outcome`,
    numberUrl: `${desk}/a1/phone`,
    callUrl: `${desk}/a1/call`,
};

/** A second value joined it before anybody took it. */
export const joinedAlert: DutyAlertPageProps = {
    ...waitingAlert,
    latest: {
        ...waitingAlert.value,
        number: '7.4',
        observedAt: '2026-12-30T11:55:00+00:00',
    },
};

/** Another doctor had it and did not reach the patient. */
export const leftAlert: DutyAlertPageProps = {
    ...ownAlert,
    state: 'not_reached',
    secondsLeft: null,
    escalatedAt: '2026-12-30T12:10:00+00:00',
    escalation: 'not_reached',
    isNobodyTold: true,
    holder: { id: 'u1', name: 'Dr. Anwar Hossain', isYou: false },
    outcomes: [
        {
            outcome: 'not_reached',
            note: 'Rang three times.',
            at: '2026-12-30T12:10:00+00:00',
            by: 'Dr. Anwar Hossain',
        },
    ],
    takeOverUrl: `${desk}/a1/take-over`,
    outcomeUrl: null,
    numberUrl: null,
    callUrl: null,
};
