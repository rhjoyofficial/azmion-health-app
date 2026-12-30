// What waits for a word of the office (plan-WP-16 decision 11), the oldest first: did the patient get enough, and who was there at all.
// The first is answered here with a reason, the second on the page of the booking.
import { Link, router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { toast } from '@/kit/feedback/toast';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { Fact } from '@/pages/admin/bookings/parts';
import type {
    OfficeWaitingConsult,
    OfficeWaitingPage,
} from '@/types/consults-office-pages';
import { useLength } from './parts';

const REASON = { minLength: 10, maxLength: 500 };
const link =
    'inline-flex min-h-touch items-center text-label text-text-link underline underline-offset-4';

export default function OfficeWaiting({
    waiting,
    hasMore,
    asked,
}: OfficeWaitingPage) {
    const { t } = useI18n();
    const isGone =
        asked !== null && !hasMore && !waiting.some((one) => one.id === asked);

    return (
        <AdminPage
            title={t('call_office.waiting.title')}
            description={t('call_office.waiting.description')}
            activeKey="consults-waiting"
        >
            {isGone ? (
                <Alert tone="info" title={t('call_office.waiting.gone')} />
            ) : null}
            {waiting.length === 0 ? (
                <StateBlock
                    kind="empty"
                    title={t('call_office.waiting.empty')}
                    message={t('call_office.waiting.empty_hint')}
                />
            ) : (
                <ul className="flex flex-col gap-3">
                    {waiting.map((one) => (
                        <li key={one.id}>
                            <Waiting one={one} isAsked={one.id === asked} />
                        </li>
                    ))}
                </ul>
            )}
            {hasMore ? (
                <p className="text-body text-text-secondary">
                    {t('call_office.waiting.more')}
                </p>
            ) : null}
        </AdminPage>
    );
}

function Waiting({
    one,
    isAsked,
}: {
    one: OfficeWaitingConsult;
    isAsked: boolean;
}) {
    const { t } = useI18n();
    const format = useFormat();
    const length = useLength();
    /** The answer that is being given: true "enough", false "not enough". */
    const [answer, setAnswer] = useState<boolean | null>(null);

    return (
        <AdminCard title={one.number}>
            <div className="flex flex-wrap gap-2">
                {isAsked ? (
                    <Badge tone="info">{t('call_office.waiting.asked')}</Badge>
                ) : null}
                {one.isLate ? (
                    <Badge tone="danger">{t('call_office.waiting.late')}</Badge>
                ) : null}
            </div>
            <p className="text-body text-text-primary">
                {t(`call_office.waiting.why.${one.why}`)}
            </p>
            <dl className="grid grid-cols-2 gap-3 lg:grid-cols-3">
                <Fact label={t('call_office.waiting.since')}>
                    {format.dateTime(one.since)}
                </Fact>
                <Fact label={t('call_office.doctor')}>
                    {one.doctorName ?? t('call_office.none')}
                </Fact>
                <Fact label={t('call_office.together')}>
                    {length(one.togetherSeconds)}
                </Fact>
            </dl>
            {one.statement === null ? null : (
                <Alert
                    tone="info"
                    title={t(
                        one.statement.isEnough
                            ? 'call_office.waiting.said_enough'
                            : 'call_office.waiting.said_not_enough',
                    )}
                >
                    {one.statement.note === null ? null : (
                        <p className="wrap-anywhere whitespace-pre-line">
                            {one.statement.note}
                        </p>
                    )}
                </Alert>
            )}
            <div className="flex flex-wrap items-center gap-3">
                {one.answerUrl === null ? null : (
                    <>
                        <Button
                            variant="secondary"
                            onClick={() => setAnswer(true)}
                        >
                            {t('call_office.outcome.enough')}
                        </Button>
                        <Button
                            variant="secondary"
                            onClick={() => setAnswer(false)}
                        >
                            {t('call_office.outcome.not_enough')}
                        </Button>
                    </>
                )}
                {one.callUrl === null ? null : (
                    <Link href={one.callUrl} className={link}>
                        {t('call_office.waiting.to_call')}
                    </Link>
                )}
                {one.bookingUrl === null ? null : (
                    <Link href={one.bookingUrl} className={link}>
                        {t('call_office.waiting.to_booking')}
                    </Link>
                )}
            </div>
            {one.answerUrl === null ? null : (
                <Answer
                    url={one.answerUrl}
                    answer={answer}
                    onClose={() => setAnswer(null)}
                />
            )}
        </AdminCard>
    );
}

/** The reason is asked for in any case; "not enough" gives money back, so it says so. */
function Answer({
    url,
    answer,
    onClose,
}: {
    url: string;
    answer: boolean | null;
    onClose: () => void;
}) {
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    // The same answer goes with the same key until the server has spoken: it is written once.
    const sent = useRef<{ what: string; key: string } | null>(null);
    const word = answer === false ? 'not_enough' : 'enough';

    const send = async (reason: string) => {
        const body = { is_enough: answer === true, reason };
        const what = JSON.stringify(body);

        if (sent.current?.what !== what) {
            sent.current = { what, key: crypto.randomUUID() };
        }
        setBusy(true);
        setProblem(null);
        const result = await requestJson(url, {
            headers: { 'Idempotency-Key': sent.current.key },
            body,
        });
        setBusy(false);

        if (!result.ok) {
            setProblem(
                result.errors.reason ??
                    result.message ??
                    t('call_office.waiting.not_done'),
            );

            return;
        }
        toast.success(t('call_office.waiting.done'));
        onClose();
        router.reload();
    };

    return (
        <ConfirmDialog
            open={answer !== null}
            onOpenChange={(open) => {
                if (!open) {
                    setProblem(null);
                    onClose();
                }
            }}
            tone={answer === false ? 'danger' : 'confirm'}
            title={t(`call_office.waiting.ask.${word}`)}
            description={t(`call_office.waiting.ask.${word}_text`)}
            confirmLabel={t(`call_office.outcome.${word}`)}
            reasonRequired={REASON}
            busy={busy}
            onConfirm={(reason) => void send(reason ?? '')}
        >
            {problem === null ? null : (
                <Alert tone="danger" title={problem} announce />
            )}
        </ConfirmDialog>
    );
}
