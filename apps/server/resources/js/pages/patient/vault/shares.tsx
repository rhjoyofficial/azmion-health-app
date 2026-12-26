// PA-59, "My shares" (plan-WP-18 decisions 41 and 46, CR-29): which doctor can open which papers and
// until when; stopping is one tap without a question and without a PIN. A share leaves its trace for
// 30 days after its end. Own side only; everybody else gets a 404.
import { Link } from '@inertiajs/react';
import { CalendarClock, Share2 } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import {
    AccountCard,
    useIntoView,
    usePlainRun,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { Alert } from '@/kit/feedback/alert';
import { Sheet } from '@/kit/feedback/sheet';
import { StateBlock } from '@/kit/feedback/state-block';
import { formatDate } from '@/kit/i18n/format';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { VaultFrame } from '@/kit/vault/vault-frame';
import { useNextPage } from '@/lib/next-page';
import { useServerClock } from '@/lib/server-clock';
import type {
    EndedShareRow,
    LiveSharePaper,
    LiveShareRow,
    ShareWindow,
    VaultSharesPageProps,
} from '@/types/vault-pages';
import { useMoment } from './parts/moment';
import {
    ShareEndField,
    endChoices,
    useEndProblem,
    useShareEnd,
} from './parts/share-end';
import { takeSharedWord } from './parts/shared-word';

function DoctorName({
    name,
    number,
}: {
    name: string | null;
    number: string | null;
}) {
    const { t } = useI18n();

    return (
        <div className="min-w-0">
            <h3 className="text-body-strong break-words text-text-primary">
                {name ?? t('vault_pages.shares.no_doctor')}
            </h3>
            {number ? (
                <p className="text-caption-regular text-text-secondary">
                    {`${t('data.doctor.bmdc')} ${number}`}
                </p>
            ) : null}
        </div>
    );
}

/** A later end for one paper of one doctor. */
function ExtendForm({
    paper,
    endsAt,
    shareWindow,
    clock,
    onDone,
    onRefused,
}: {
    paper: LiveSharePaper;
    endsAt: string;
    shareWindow: ShareWindow;
    clock: () => Date;
    onDone: () => void;
    onRefused: () => void;
}) {
    const { t } = useI18n();
    const moment = useMoment();
    const run = usePlainRun(useNextPage());
    const problemOf = useEndProblem();
    const [error, setError] = useState<string>();
    const [busy, setBusy] = useState(false);
    const { end, endsAt: newEnd, choose } = useShareEnd(clock, busy);
    const [after] = useState(() => new Date(endsAt));
    const [possible] = useState(() => {
        const { hours, days } = endChoices(shareWindow, after, clock());

        return hours.length > 0 || days !== null;
    });

    return (
        <form
            noValidate
            className="flex flex-col gap-4 px-4 pb-2"
            onSubmit={(event) => {
                event.preventDefault();
                setError(problemOf(end));

                if (busy || newEnd === null) {
                    return;
                }

                setBusy(true);
                run(
                    {
                        method: 'post',
                        url: paper.extendUrl,
                        data: { ends_at: newEnd.toISOString() },
                    },
                    {
                        onSuccess: onDone,
                        onError: ({ ends_at }) => {
                            if (ends_at) {
                                setError(ends_at);
                            } else {
                                // The words of a refusal stand at the top of the page.
                                onRefused();
                            }
                        },
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            <p className="text-body text-text-secondary">
                {t('vault_pages.shares.until', {
                    date: moment(endsAt),
                })}
            </p>
            {possible ? (
                <>
                    <ShareEndField
                        shareWindow={shareWindow}
                        clock={clock}
                        after={after}
                        value={end}
                        endsAt={newEnd}
                        onChange={(next) => {
                            choose(next);
                            setError(undefined);
                        }}
                        error={error}
                    />
                    <LimitLine sending={busy} />
                    <Button type="submit" block loading={busy}>
                        {t('vault_pages.shares.extend')}
                    </Button>
                </>
            ) : (
                <p className="text-body text-text-primary">
                    {t('vault_pages.shares.longest')}
                </p>
            )}
        </form>
    );
}

function LiveShare({
    row,
    several,
    stopping,
    onStop,
    onExtend,
}: {
    row: LiveShareRow;
    /** This doctor has papers under another end time too. */
    several: boolean;
    /** The address of the stop that is on its way. */
    stopping: string | null;
    onStop: (url: string) => void;
    onExtend: (paper: LiveSharePaper) => void;
}) {
    const { t, digits } = useI18n();
    const moment = useMoment();
    const id = useId();

    return (
        <li className="flex min-w-0 flex-col gap-4 rounded-lg border border-border-default bg-surface-card p-4">
            <DoctorName name={row.doctorName} number={row.doctorNumber} />
            <p className="text-body text-text-primary">
                {t('vault_pages.shares.until', {
                    date: moment(row.endsAt),
                })}
            </p>
            <ul
                aria-label={t('vault_pages.shares.papers')}
                className="flex flex-col gap-4"
            >
                {row.papers.map((paper, index) => {
                    const date = formatDate(paper.startedAt, { digits });

                    return (
                        <li
                            key={paper.stopUrl}
                            className="flex min-w-0 flex-col gap-2 border-t border-border-default pt-4"
                        >
                            <p
                                id={`${id}-${index}`}
                                className="text-body-strong break-words text-text-primary"
                            >
                                {paper.title ??
                                    t('vault_pages.shares.no_title')}
                            </p>
                            <p className="text-caption-regular break-words text-text-secondary">
                                {paper.sharedByName
                                    ? t('vault_pages.shares.by', {
                                          name: paper.sharedByName,
                                          date,
                                      })
                                    : t('vault_pages.shares.since', { date })}
                            </p>
                            <div className="flex flex-wrap gap-3">
                                <Button
                                    variant="secondary"
                                    icon={CalendarClock}
                                    className={wrapButton}
                                    aria-describedby={`${id}-${index}`}
                                    disabled={stopping !== null}
                                    onClick={() => onExtend(paper)}
                                >
                                    {t('vault_pages.shares.extend')}
                                </Button>
                                <Button
                                    variant="danger"
                                    className={wrapButton}
                                    aria-describedby={`${id}-${index}`}
                                    disabled={stopping !== null}
                                    loading={stopping === paper.stopUrl}
                                    onClick={() => onStop(paper.stopUrl)}
                                >
                                    {t('vault_pages.shares.stop')}
                                </Button>
                            </div>
                        </li>
                    );
                })}
            </ul>
            {row.papers.length > 1 || several ? (
                <Button
                    variant="danger"
                    className={`self-start ${wrapButton}`}
                    disabled={stopping !== null}
                    loading={stopping === row.stopAllUrl}
                    onClick={() => onStop(row.stopAllUrl)}
                >
                    {t('vault_pages.shares.stop_all')}
                </Button>
            ) : null}
        </li>
    );
}

function EndedShare({ row }: { row: EndedShareRow }) {
    const { t } = useI18n();
    const moment = useMoment();

    return (
        <li className="flex min-w-0 flex-col gap-1 border-t border-border-default pt-4 first:border-t-0 first:pt-0">
            <DoctorName name={row.doctorName} number={row.doctorNumber} />
            <ul
                aria-label={t('vault_pages.shares.papers')}
                className="list-disc pl-6 text-body text-text-primary"
            >
                {row.titles.map((title, index) => (
                    <li key={index} className="break-words">
                        {title ?? t('vault_pages.shares.deleted')}
                    </li>
                ))}
            </ul>
            {row.sharedByName ? (
                <p className="text-caption-regular break-words text-text-secondary">
                    {t('vault_pages.shares.shared_by', {
                        name: row.sharedByName,
                    })}
                </p>
            ) : null}
            <p className="text-caption-regular text-text-secondary">
                {t('vault_pages.shares.from_to', {
                    start: moment(row.startedAt),
                    end: moment(row.endedAt),
                })}
            </p>
        </li>
    );
}

/** How long a share that is over stays on this page (the server cuts the list). */
const ENDED_DAYS = 30;

export default function VaultShares(props: VaultSharesPageProps) {
    const { t } = useI18n();
    const run = usePlainRun(useNextPage());
    const [stopping, setStopping] = useState<string | null>(null);
    const [done, setDone] = useState<'shared' | 'stopped' | 'extended' | null>(
        null,
    );
    const donePlace = useIntoView(done);
    /** What the server did with the papers that were just shared: a later end from before stays. */
    const told = done === 'shared' ? props.justShared : undefined;
    const moment = useMoment();
    useEffect(() => takeSharedWord(() => setDone('shared')), []);
    const [extending, setExtending] = useState<{
        paper: LiveSharePaper;
        endsAt: string;
    } | null>(null);
    const { live, ended } = props;
    const clock = useServerClock(props.now);

    const stop = (url: string) => {
        setDone(null);
        setStopping(url);
        run(
            { method: 'delete', url },
            {
                onSuccess: () => setDone('stopped'),
                onFinish: () => setStopping(null),
            },
        );
    };

    return (
        <VaultFrame
            title={t('vault_pages.shares.title')}
            documentTitle={t('vault_pages.shares.title')}
            barName={props.barName}
            intro={t('vault_pages.shares.intro', { name: props.personName })}
            backUrl={props.backUrl}
            failedWrite="stop"
        >
            <Button asChild className={`self-start ${wrapButton}`}>
                <Link href={props.newUrl}>
                    <Icon icon={Share2} />
                    {t('vault_pages.action.share')}
                </Link>
            </Button>
            {done ? (
                <div ref={donePlace}>
                    <Alert
                        tone={told?.given === 0 ? 'info' : 'success'}
                        announce
                        title={t(
                            `vault_pages.shares.${told?.given === 0 ? 'nothing_new' : done}`,
                        )}
                    >
                        {told && told.kept.length > 0 ? (
                            <>
                                {told.kept.map(({ count, endsAt }) => (
                                    <p key={endsAt}>
                                        {t('vault_pages.shares.kept', {
                                            count,
                                            date: moment(endsAt),
                                        })}
                                    </p>
                                ))}
                                <p>{t('vault_pages.shares.kept_stays')}</p>
                            </>
                        ) : null}
                    </Alert>
                </div>
            ) : null}
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('vault_pages.shares.live')}
                </h2>
                {live.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={Share2}
                        title={t('vault_pages.shares.none')}
                        message={t('vault_pages.shares.none_hint')}
                    />
                ) : (
                    <ul
                        aria-label={t('vault_pages.shares.live')}
                        className="flex flex-col gap-4"
                    >
                        {live.map((row) => (
                            <LiveShare
                                key={`${row.stopAllUrl} ${row.endsAt}`}
                                row={row}
                                several={
                                    live.filter(
                                        ({ stopAllUrl }) =>
                                            stopAllUrl === row.stopAllUrl,
                                    ).length > 1
                                }
                                stopping={stopping}
                                onStop={stop}
                                onExtend={(paper) => {
                                    setDone(null);
                                    setExtending({
                                        paper,
                                        endsAt: row.endsAt,
                                    });
                                }}
                            />
                        ))}
                    </ul>
                )}
            </section>
            {ended.length > 0 ? (
                <AccountCard
                    title={t('vault_pages.shares.ended', { days: ENDED_DAYS })}
                >
                    <ul className="flex flex-col gap-4">
                        {ended.map((row, index) => (
                            <EndedShare key={index} row={row} />
                        ))}
                    </ul>
                </AccountCard>
            ) : null}
            <Sheet
                open={extending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setExtending(null);
                    }
                }}
                title={t('vault_pages.shares.extend_title')}
                description={
                    extending?.paper.title ?? t('vault_pages.shares.no_title')
                }
            >
                {extending ? (
                    <ExtendForm
                        paper={extending.paper}
                        endsAt={extending.endsAt}
                        shareWindow={props.shareWindow}
                        clock={clock}
                        onDone={() => {
                            setExtending(null);
                            setDone('extended');
                        }}
                        onRefused={() => setExtending(null)}
                    />
                ) : null}
            </Sheet>
        </VaultFrame>
    );
}
