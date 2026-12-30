// "See another doctor" and "second opinion" after the call (DC-28, plan-WP-19 decision 28). The doctor names a speciality or a colleague
// and says why; the patient decides. HEALTH DATA: the reason lives in this page only until it is sent.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { useUnsaved } from '@/kit/booking/leave-guard';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { RadioGroup } from '@/kit/forms/radio-group';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard } from '@/kit/layouts/admin-page';
import { useOnce } from '@/kit/rx/use-once';
import type {
    WorkReferral,
    WorkReferralKind,
    WorkReferralTargets,
} from '@/types/work-pages';
import { useAsked } from './use-asked';

type Wish = {
    kind: WorkReferralKind | null;
    to: 'speciality' | 'doctor';
    speciality: string;
    doctor: string | null;
    reason: string;
};

const EMPTY: Wish = {
    kind: null,
    to: 'speciality',
    speciality: '',
    doctor: null,
    reason: '',
};

export function ReferPart({
    offer,
    onSent,
}: {
    offer: WorkReferral;
    /** The page asks the server what is open now. */
    onSent: () => void;
}) {
    const { t } = useI18n();
    const [isOpen, setOpen] = useState(false);
    const [isSent, setSent] = useState(false);
    // Here and not in the sheet: a sheet closed by mistake loses no word.
    const [wish, setWish] = useState(EMPTY);

    useUnsaved('words', wish.reason.trim() !== '');

    return (
        <AdminCard title={t('work_page.refer.title')}>
            <div className="flex flex-col items-start gap-3">
                {isSent ? (
                    <Alert
                        tone="success"
                        announce
                        title={t('work_page.refer.sent')}
                    />
                ) : null}
                <p className="text-body text-text-secondary">
                    {t(
                        offer.kinds.length === 0
                            ? 'work_page.refer.all_open'
                            : 'work_page.refer.hint',
                    )}
                </p>
                {offer.kinds.length === 0 ? null : (
                    <Button
                        variant="secondary"
                        className="h-auto whitespace-normal"
                        onClick={() => {
                            setSent(false);
                            setOpen(true);
                        }}
                    >
                        {t('work_page.refer.open')}
                    </Button>
                )}
            </div>
            <Sheet
                open={isOpen}
                onOpenChange={setOpen}
                title={t('work_page.refer.open')}
            >
                <div className="px-4">
                    {isOpen ? (
                        <Form
                            offer={offer}
                            wish={wish}
                            onWish={(next) =>
                                setWish((now) => ({ ...now, ...next }))
                            }
                            onSent={() => {
                                setOpen(false);
                                setWish(EMPTY);
                                setSent(true);
                                onSent();
                            }}
                        />
                    ) : null}
                </div>
            </Sheet>
        </AdminCard>
    );
}

function Form({
    offer,
    wish,
    onWish,
    onSent,
}: {
    offer: WorkReferral;
    wish: Wish;
    onWish: (next: Partial<Wish>) => void;
    onSent: () => void;
}) {
    const { t } = useI18n();
    const {
        answer: targets,
        hasFailed,
        isBusy,
        again,
    } = useAsked<WorkReferralTargets>(offer.url);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failure, setFailure] = useState<string | null>(null);
    const { run, busy } = useOnce();

    if (targets === null) {
        return hasFailed && !isBusy ? (
            <StateBlock
                kind="error"
                title={t('work_page.refer.failed')}
                onRetry={again}
            />
        ) : (
            <StateBlock kind="loading" title={t('work_page.refer.loading')} />
        );
    }

    const kind =
        wish.kind !== null && offer.kinds.includes(wish.kind)
            ? wish.kind
            : offer.kinds[0];
    const isToDoctor = wish.to === 'doctor';
    const target = isToDoctor ? wish.doctor : wish.speciality || null;
    const isWhole =
        target !== null && wish.reason.trim().length >= offer.reasonMin;
    const change = (next: Partial<Wish>) => {
        setErrors({});
        setFailure(null);
        onWish(next);
    };

    const send = async () => {
        setErrors({});
        setFailure(null);
        const result = await run(offer.url, {
            kind,
            to_doctor_id: isToDoctor ? target : null,
            to_speciality_id: isToDoctor ? null : target,
            reason: wish.reason.trim(),
        });

        if (result?.is === 'done') {
            onSent();
        } else if (result?.is === 'unknown') {
            setFailure(t('work_page.refer.unknown'));
        } else if (result?.is === 'refused') {
            setErrors(result.failure.errors);
            setFailure(
                Object.keys(result.failure.errors).length > 0
                    ? t('work_page.refer.wrong')
                    : (result.failure.message ?? t('work_page.refer.refused')),
            );
        }
    };

    return (
        <form
            className="flex flex-col gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                void send();
            }}
        >
            <RadioGroup
                label={t('work_page.refer.kind')}
                options={offer.kinds.map((one) => ({
                    value: one,
                    label: t(`work_page.refer.kind.${one}`),
                }))}
                value={kind}
                onChange={(next) => change({ kind: next })}
            />
            <RadioGroup
                label={t('work_page.refer.to')}
                options={(['speciality', 'doctor'] as const).map((one) => ({
                    value: one,
                    label: t(`work_page.refer.to.${one}`),
                }))}
                value={wish.to}
                onChange={(to) => change({ to })}
            />
            {isToDoctor ? (
                <Doctors
                    url={offer.url}
                    first={targets.doctors}
                    chosen={wish.doctor}
                    error={errors.to_doctor_id}
                    onChoose={(doctor) => change({ doctor })}
                />
            ) : (
                <FormField
                    label={t('work_page.refer.speciality')}
                    error={errors.to_speciality_id}
                    required
                >
                    {(control) => (
                        <Select
                            {...control}
                            options={targets.specialities.map((one) => ({
                                value: one.id,
                                label: one.name,
                            }))}
                            value={wish.speciality}
                            onChange={(event) =>
                                change({ speciality: event.target.value })
                            }
                        />
                    )}
                </FormField>
            )}
            <FormField
                label={t('work_page.refer.reason')}
                hint={t('work_page.refer.reason_hint', { n: offer.reasonMin })}
                error={errors.reason}
                required
            >
                {(control) => (
                    <Textarea
                        {...control}
                        rows={4}
                        maxLength={offer.reasonMax}
                        value={wish.reason}
                        onChange={(event) =>
                            change({ reason: event.target.value })
                        }
                    />
                )}
            </FormField>
            <p className="text-body text-text-primary">
                {t('work_page.refer.decides', { n: offer.validDays })}
            </p>
            {failure === null ? null : (
                <Alert tone="danger" announce title={failure} />
            )}
            <Button
                type="submit"
                className="self-start"
                loading={busy}
                disabled={!isWhole}
            >
                {t('work_page.refer.send')}
            </Button>
        </form>
    );
}

function Doctors({
    url,
    first,
    chosen,
    error,
    onChoose,
}: {
    url: string;
    first: WorkReferralTargets['doctors'];
    chosen: string | null;
    error: string | undefined;
    onChoose: (id: string | null) => void;
}) {
    const { t } = useI18n();
    const [name, setName] = useState('');
    const [found, setFound] = useState({ name: '', list: first });
    const [hasFailed, setFailed] = useState(false);
    const [isBusy, setBusy] = useState(false);
    const { data, nextCursor } = found.list;

    const ask = async (wanted: string, cursor: string | null) => {
        const query = new URLSearchParams({
            ...(wanted === '' ? {} : { q: wanted }),
            ...(cursor === null ? {} : { cursor }),
        }).toString();
        setBusy(true);
        setFailed(false);
        const answer = await requestJson<WorkReferralTargets>(
            query === '' ? url : `${url}?${query}`,
            { method: 'GET' },
        );
        setBusy(false);

        if (!answer.ok) {
            setFailed(true);

            return;
        }

        const { doctors } = answer.data;
        setFound({
            name: wanted,
            list:
                cursor === null
                    ? doctors
                    : { ...doctors, data: [...data, ...doctors.data] },
        });

        // Whoever is chosen stands in the list.
        if (cursor === null) {
            onChoose(null);
        }
    };
    const search = () => void ask(name.trim(), null);

    return (
        <div className="flex flex-col gap-4">
            <FormField
                label={t('work_page.refer.search')}
                hint={t('work_page.refer.search_hint')}
            >
                {(control) => (
                    <TextInput
                        {...control}
                        maxLength={60}
                        autoComplete="off"
                        value={name}
                        onChange={(event) => setName(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                search();
                            }
                        }}
                    />
                )}
            </FormField>
            <Button
                variant="secondary"
                size="sm"
                className="self-start"
                loading={isBusy}
                disabled={name.trim().length === 1}
                onClick={search}
            >
                {t('work_page.refer.find')}
            </Button>
            {hasFailed ? (
                <Alert
                    tone="danger"
                    announce
                    title={t('work_page.refer.failed')}
                />
            ) : null}
            {data.length === 0 ? (
                <p role="status" className="text-body text-text-secondary">
                    {t('work_page.refer.none')}
                </p>
            ) : (
                <RadioGroup
                    label={t('work_page.refer.doctors')}
                    error={error}
                    required
                    options={data.map((one) => ({
                        value: one.id,
                        label: one.name,
                        hint: [one.specialities.join(', '), one.line]
                            .filter(Boolean)
                            .join(' · '),
                    }))}
                    value={chosen}
                    onChange={onChoose}
                />
            )}
            {nextCursor === null ? null : (
                <Button
                    variant="ghost"
                    size="sm"
                    className="self-start"
                    disabled={isBusy}
                    onClick={() => void ask(found.name, nextCursor)}
                >
                    {t('work_page.refer.more')}
                </Button>
            )}
        </div>
    );
}
