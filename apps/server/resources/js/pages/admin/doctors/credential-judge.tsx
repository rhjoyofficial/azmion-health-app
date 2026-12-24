// The decision about ONE document (plan-WP-11 decision 16; R9, H5), used on AD-11 and in the credentials tab of AD-12.
// An accepted document takes a note that only colleagues read, a refused one takes the text the doctor reads: the box says
// which of the two it is, and a text typed in one is never sent as the other.
import { DateInput } from '@/kit/forms/date-input';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Textarea } from '@/kit/forms/textarea';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import type { Translate } from '@/kit/i18n/i18n';
import type { ReviewCredential } from '@/types/doctors-pages';

type Day = { value: string | null; text: string };

export type Judgement = {
    decision: 'verified' | 'rejected' | null;
    issuedOn: Day;
    expiresOn: Day;
    note: string;
    reason: string;
};

/** What the server gets for one document. */
export type SentJudgement = {
    decision: 'verified' | 'rejected';
    issued_on?: string | null;
    expires_on?: string | null;
    note?: string;
    reason?: string;
};

type Judged = Pick<
    ReviewCredential,
    'issuedOn' | 'expiresOn' | 'hasExpiry' | 'typeName'
>;

const LONGEST = 500;

export function emptyJudgement(credential: Judged): Judgement {
    return {
        decision: null,
        issuedOn: {
            value: credential.issuedOn,
            text: credential.issuedOn ?? '',
        },
        expiresOn: {
            value: credential.expiresOn,
            text: credential.expiresOn ?? '',
        },
        note: '',
        reason: '',
    };
}

/** What is still wrong, by field; empty when it can be sent. */
export function judgementProblems(
    credential: Judged,
    judgement: Judgement,
    t: Translate,
): Partial<Record<'decision' | 'issuedOn' | 'expiresOn' | 'reason', string>> {
    if (judgement.decision === null) {
        return { decision: t('doctors_admin.judge.none') };
    }
    if (judgement.decision === 'rejected') {
        return judgement.reason.trim() === ''
            ? { reason: t('doctors_admin.judge.reason_missing') }
            : {};
    }

    const isWrong = (day: Day) => day.value === null && day.text.trim() !== '';
    const wrong = t('doctors_admin.judge.date_wrong');

    return {
        ...(isWrong(judgement.issuedOn)
            ? { issuedOn: wrong }
            : // An empty box would leave the doctor's own date standing, so it is never sent.
              credential.issuedOn !== null && judgement.issuedOn.value === null
              ? { issuedOn: t('doctors_admin.judge.issued_missing') }
              : {}),
        ...(isWrong(judgement.expiresOn)
            ? { expiresOn: wrong }
            : credential.hasExpiry && judgement.expiresOn.value === null
              ? { expiresOn: t('doctors_admin.judge.end_missing') }
              : {}),
    };
}

export function sentJudgement(
    credential: Judged,
    judgement: Judgement,
): SentJudgement {
    if (judgement.decision !== 'verified') {
        return { decision: 'rejected', reason: judgement.reason.trim() };
    }

    return {
        decision: 'verified',
        issued_on: judgement.issuedOn.value,
        ...(credential.hasExpiry
            ? { expires_on: judgement.expiresOn.value }
            : {}),
        ...(judgement.note.trim() === ''
            ? {}
            : { note: judgement.note.trim() }),
    };
}

export function CredentialJudge({
    credential,
    judgement,
    onChange,
    problems,
    disabled = false,
}: {
    credential: Judged;
    judgement: Judgement;
    onChange: (judgement: Judgement) => void;
    problems: ReturnType<typeof judgementProblems>;
    disabled?: boolean;
}) {
    const { t, locale } = useI18n();
    const format = useFormat();
    // A year typed wrong keeps somebody at work after the licence is over: the other day stands beside the typed one.
    const given = (typed: Day, day: string | null) =>
        day === null || typed.value === null || typed.value === day
            ? undefined
            : t('doctors_admin.judge.doctor_gave', { date: format.date(day) });
    const change = (part: Partial<Judgement>) =>
        onChange({ ...judgement, ...part });

    return (
        <div className="flex flex-col gap-4 rounded-md bg-surface-sunken p-4">
            <RadioGroup<'verified' | 'rejected'>
                label={t('doctors_admin.judge.label', {
                    name: credential.typeName[locale],
                })}
                orientation="horizontal"
                value={judgement.decision ?? undefined}
                onChange={(decision) => change({ decision })}
                error={problems.decision}
                disabled={disabled}
                options={[
                    {
                        value: 'verified',
                        label: t('doctors_admin.judge.verified'),
                    },
                    {
                        value: 'rejected',
                        label: t('doctors_admin.judge.rejected'),
                    },
                ]}
            />
            {judgement.decision === 'verified' ? (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField
                            label={t('doctors_admin.credential.issued')}
                            hint={given(
                                judgement.issuedOn,
                                credential.issuedOn,
                            )}
                            error={problems.issuedOn}
                            disabled={disabled}
                            optional
                        >
                            {(control) => (
                                <DateInput
                                    {...control}
                                    defaultValue={judgement.issuedOn.value}
                                    onValueChange={(issuedOn) =>
                                        change({ issuedOn })
                                    }
                                />
                            )}
                        </FormField>
                        {credential.hasExpiry ? (
                            <FormField
                                label={t('doctors_admin.credential.expires')}
                                hint={given(
                                    judgement.expiresOn,
                                    credential.expiresOn,
                                )}
                                error={problems.expiresOn}
                                disabled={disabled}
                                required
                            >
                                {(control) => (
                                    <DateInput
                                        {...control}
                                        defaultValue={judgement.expiresOn.value}
                                        onValueChange={(expiresOn) =>
                                            change({ expiresOn })
                                        }
                                    />
                                )}
                            </FormField>
                        ) : null}
                    </div>
                    <FormField
                        label={t('doctors_admin.judge.note')}
                        hint={t('doctors_admin.judge.note.hint')}
                        disabled={disabled}
                        optional
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={2}
                                maxLength={LONGEST}
                                value={judgement.note}
                                onChange={(event) =>
                                    change({ note: event.target.value })
                                }
                            />
                        )}
                    </FormField>
                </>
            ) : null}
            {judgement.decision === 'rejected' ? (
                <FormField
                    label={t('doctors_admin.judge.reason')}
                    hint={t('doctors_admin.judge.reads')}
                    error={problems.reason}
                    disabled={disabled}
                    required
                >
                    {(control) => (
                        <Textarea
                            {...control}
                            rows={3}
                            maxLength={LONGEST}
                            value={judgement.reason}
                            onChange={(event) =>
                                change({ reason: event.target.value })
                            }
                        />
                    )}
                </FormField>
            ) : null}
        </div>
    );
}
