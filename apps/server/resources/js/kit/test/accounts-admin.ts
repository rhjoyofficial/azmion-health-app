// Props of the WP-08 staff screens for the tests of the review round (RW8E2): one patient with a
// family and a removed dependant, one correction request, two holds on one person, a draft consent
// text and a consent log. Also the options of the last write the page sent through the mocked router.
import type { Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { act, screen, within } from '@testing-library/react';
import type { UserEvent } from '@testing-library/user-event';
import { expect, vi } from 'vite-plus/test';
import { pageOf } from '@/kit/test/admin';
import type {
    AccountLookupPageProps,
    ConsentLogPageProps,
    ConsentTextEditPageProps,
    DataRequestPageProps,
    LegalHoldRow,
    LegalHoldsPageProps,
    LookedUpAccount,
    PhoneMovePageProps,
} from '@/types/admin-pages';

/** The step-up data the server shares on admin pages, so that a page can open the dialog. */
export const STEP_UP = {
    url: '/admin/step-up',
    method: 'pin',
    minutes: 10,
} as const;

export type SentOptions = {
    method?: string;
    data?: Record<string, unknown>;
    preserveState?: unknown;
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

/** The options of the last `router.post` or `router.visit`, with the data it sent. */
export function lastWrite(kind: 'post' | 'visit'): SentOptions {
    if (kind === 'post') {
        // oxlint-disable-next-line typescript/unbound-method
        const call = vi.mocked(router.post).mock.calls.at(-1);

        return {
            ...(call?.[2] as SentOptions | undefined),
            data: call?.[1] as unknown as SentOptions['data'],
        };
    }

    // oxlint-disable-next-line typescript/unbound-method
    return (vi.mocked(router.visit).mock.calls.at(-1)?.[1] ??
        {}) as SentOptions;
}

/** The server refuses the last write with these errors. */
export function refuse(kind: 'post' | 'visit', errors: Record<string, string>) {
    const sent = lastWrite(kind);

    act(() => {
        sent.onError?.(errors);
        sent.onFinish?.();
    });
}

/** The server answers the last write with a page (the shared props of it). */
export function answer(
    kind: 'post' | 'visit',
    props: Record<string, unknown> = {},
) {
    const sent = lastWrite(kind);

    act(() => {
        sent.onSuccess?.({ props });
        sent.onFinish?.();
    });
}

/** The server asks for a fresh second step before it takes the last write. */
export function askStepUp(kind: 'post' | 'visit') {
    answer(kind, { problem: { code: 'step_up_required' } });
}

/** Whether the last write keeps the page when it comes back as a stale save. */
export function keepsPageWhenStale(kind: 'post' | 'visit'): boolean {
    const keep = lastWrite(kind).preserveState;

    return typeof keep === 'function'
        ? (keep as (page: Page) => boolean)({
              props: { errors: { stale_write: 'Changed' } },
          } as unknown as Page)
        : keep === true;
}

/** Types the reason in the open confirm dialog and presses its button. */
export async function confirmWithReason(
    user: UserEvent,
    button: string,
    reason = 'A written reason of enough length',
) {
    const dialog = within(screen.getByRole('alertdialog'));

    await user.type(dialog.getByRole('textbox', { name: /^Reason/ }), reason);
    await user.click(dialog.getByRole('button', { name: button }));
}

/** The dialog that asks for the PIN is on the page. */
export function expectStepUpDialog() {
    expect(
        screen.getByRole('alertdialog', { name: 'Confirm it is you' }),
    ).toBeInTheDocument();
}

export const AMINA = '019b3f6e-0000-7000-8000-00000000a001';
export const RAFI = '019b3f6e-0000-7000-8000-00000000a002';
export const TUNI = '019b3f6e-0000-7000-8000-00000000a003';

export const foundAccount: LookedUpAccount = {
    userId: 'user-1',
    personId: AMINA,
    name: 'Amina Begum',
    phoneMasked: '*******678',
    kind: 'patient',
    status: 'active',
    createdAt: '2026-11-02T09:00:00+06:00',
    lastSignInAt: '2026-12-20T18:30:00+06:00',
    deviceCount: 2,
    openDataRequests: 1,
    families: [
        {
            groupId: 'g1',
            name: "Amina's family",
            members: [
                {
                    personId: AMINA,
                    name: 'Amina Begum',
                    role: 'holder',
                    relationship: null,
                    joinedAt: '2026-11-02T09:00:00+06:00',
                },
                {
                    personId: RAFI,
                    name: 'Rafi',
                    role: 'dependant',
                    relationship: 'son',
                    joinedAt: '2026-11-05T09:00:00+06:00',
                },
            ],
        },
    ],
    removedDependants: [
        {
            personId: TUNI,
            name: 'Tuni',
            removedOn: '2026-11-20T23:30:00+06:00',
        },
    ],
    actions: {
        lock: '/admin/accounts/lookups/l1/lock',
        unlock: null,
        signOutAll: '/admin/accounts/lookups/l1/sign-out',
        history: '/admin/accounts/lookups/l1/history',
    },
};

export const lookupPage: AccountLookupPageProps = {
    searched: true,
    account: foundAccount,
    actions: { search: '/admin/accounts/search', phoneMoves: null },
};

export const REQUEST_URL = '/admin/data-requests/r1';

export const correctionRequest: DataRequestPageProps = {
    request: {
        requestId: 'r1',
        type: 'correction',
        status: 'in_progress',
        origin: 'request',
        requester: { name: 'Amina Begum', phoneMasked: '*******678' },
        person: { personId: RAFI, name: 'Rafi Ahmed' },
        details: 'My birth date is missing',
        outcome: null,
        assignedToName: null,
        createdAt: '2026-12-01T09:00:00+06:00',
        dueAt: '2026-12-31T09:00:00+06:00',
        overdue: false,
        closedAt: null,
        export: null,
    },
    correction: {
        version: 'v-7',
        name: 'Rafi Ahmed',
        birthDate: null,
        sex: 'male',
        preferredLanguage: 'bn',
        bloodGroup: 'A+',
    },
    nextStatuses: ['in_progress', 'waiting_patient', 'done', 'refused'],
    actions: {
        update: REQUEST_URL,
        assignToMe: REQUEST_URL,
        runDeletion: null,
        retryExport: null,
        history: `${REQUEST_URL}/history`,
        back: '/admin/data-requests',
    },
};

const holdOf = (holdId: string, reason: string): LegalHoldRow => ({
    holdId,
    subject: { type: 'person', id: AMINA, label: 'Amina Begum' },
    reason,
    placedByName: 'Rafiq Hasan',
    placedAt: '2026-12-10T10:00:00+06:00',
    releasedByName: null,
    releasedAt: null,
    releaseReason: null,
    otherHoldRemains: false,
    releaseUrl: `/admin/legal-holds/${holdId}`,
});

/** Two holds on one person: only the reason tells them apart. */
export const holdsPage: LegalHoldsPageProps = {
    holds: pageOf([
        holdOf('h1', 'Court letter 114 asks for the record'),
        holdOf('h2', 'Police letter 9 about another matter'),
    ]),
    actions: { place: '/admin/legal-holds' },
};

export const TEXT_URL = '/admin/consent-texts/signup_required/3';

export const draftText: ConsentTextEditPageProps = {
    textKey: 'signup_required',
    version: 3,
    draftVersion: 'both-1',
    status: 'draft',
    audience: 'patient',
    signupTick: 1,
    required: true,
    purposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    lockedPurposes: ['terms', 'privacy', 'recording', 'ai_listening'],
    texts: {
        en: {
            documentId: 'd-en',
            version: 'en-1',
            title: 'Terms and care',
            body: 'Your consults are recorded.',
            updateUrl: '/admin/consent-texts/d-en',
        },
        bn: {
            documentId: 'd-bn',
            version: 'bn-1',
            title: 'শর্ত ও সেবা',
            body: 'আপনার পরামর্শ রেকর্ড করা হয়।',
            updateUrl: '/admin/consent-texts/d-bn',
        },
    },
    actions: { publish: `${TEXT_URL}/publish`, back: '/admin/consent-texts' },
};

export const consentLog: ConsentLogPageProps = {
    filters: { personId: AMINA, key: null, from: null, to: null },
    textKeys: [
        'caregiver_link',
        'dependant_permission',
        'family_membership',
        'offers_sms',
        'signup_optional',
        'signup_required',
    ],
    needsReason: false,
    person: { personId: AMINA, name: 'Amina Begum' },
    records: pageOf([
        {
            id: 'c2',
            documentKey: 'signup_required',
            version: 2,
            locale: 'bn',
            purpose: 'ai_listening',
            action: 'withdrawn',
            method: 'in_app_tick',
            context: 'settings',
            givenByName: 'Amina Begum',
            recordedAt: '2026-12-20T18:30:00+06:00',
        },
        {
            id: 'c1',
            documentKey: 'offers_sms',
            version: 1,
            locale: 'en',
            purpose: null,
            action: 'given',
            method: 'caregiver_on_behalf',
            context: 'new_place',
            givenByName: 'Karim Uddin',
            recordedAt: '2026-11-02T09:00:00+06:00',
        },
    ]),
    actions: { search: '/admin/consent-log/search' },
};

export const MOVE_URL = '/admin/phone-moves/m1';

export const pendingMove: PhoneMovePageProps = {
    move: {
        requestId: 'm1',
        accountName: 'Amina Begum',
        oldPhoneMasked: '*******111',
        newPhoneMasked: '*******222',
        status: 'pending',
        nameMatched: true,
        birthDateMatched: true,
        objectedAt: null,
        createdAt: '2026-12-20T10:00:00+06:00',
        approvableAt: '2026-12-21T10:00:00+06:00',
        checkedByName: null,
        checkNote: null,
        approvedByName: null,
        approvedAt: null,
        completedAt: null,
        evidence: [
            {
                evidenceId: 'e1',
                kind: 'nid_photo',
                url: `${MOVE_URL}/evidence/e1`,
            },
        ],
    },
    viewerIsChecker: false,
    actions: {
        check: `${MOVE_URL}/check`,
        approve: null,
        refuse: `${MOVE_URL}/refuse`,
        back: '/admin/phone-moves',
    },
};

export const verifiedMove: PhoneMovePageProps = {
    ...pendingMove,
    move: {
        ...pendingMove.move,
        status: 'verified',
        checkedByName: 'Nadia Rahman',
        checkNote: 'Video call done, the face matches the photo',
    },
    actions: {
        ...pendingMove.actions,
        check: null,
        approve: `${MOVE_URL}/approve`,
    },
};

/** Types the PIN in the open step-up dialog; the server takes it and the page sends the write again. */
export async function passStepUp(user: UserEvent) {
    const dialog = screen.getByRole('alertdialog', {
        name: 'Confirm it is you',
    });

    await user.type(dialog.querySelector('input')!, '482913');
    answer('post');
}
