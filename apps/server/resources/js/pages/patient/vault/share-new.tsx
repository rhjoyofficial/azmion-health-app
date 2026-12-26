// PA-58, sharing papers with a doctor (plan-WP-18 decisions 39 to 41, CR-29): choose papers, one
// doctor and the end. No PIN is asked, so one question stands in its place: it names the doctor, the
// papers and the end before anything is sent.
import { FileX2 } from 'lucide-react';
import { useState } from 'react';
import {
    AccountCard,
    usePlainRun,
    wrapButton,
} from '@/kit/accounts/account-page';
import { LimitLine } from '@/kit/accounts/limit-line';
import { Button } from '@/kit/actions/button';
import { usePageErrors } from '@/kit/auth/code-step';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { ConfirmDialog } from '@/kit/feedback/confirm-dialog';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FieldError } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';
import { VaultFrame } from '@/kit/vault/vault-frame';
import { useNextPage } from '@/lib/next-page';
import { useServerClock } from '@/lib/server-clock';
import type {
    ShareableDoctorRow,
    ShareableItemRow,
    VaultShareNewPageProps,
} from '@/types/vault-pages';
import { DoctorSearch, doctorSearchId } from './parts/doctor-search';
import { useMoment } from './parts/moment';
import { usePaperLine } from './parts/paper';
import {
    ShareEndField,
    endOf,
    noEnd,
    shareEndId,
    useEndProblem,
} from './parts/share-end';
import { leaveSharedWord } from './parts/shared-word';

const ALLOWED = { filters: [], sorts: [] };
const HOUR = 60 * 60 * 1000;
/** The first paper: where "choose at least one paper" leads. */
const PAPERS_ID = 'share-papers';

type Problems = { papers?: string; doctor?: string; end?: string };

export default function VaultShareNew(props: VaultShareNewPageProps) {
    const { t } = useI18n();
    const { chosen, maxItems } = props;
    const run = usePlainRun(useNextPage());
    const errors = usePageErrors();
    const paperLine = usePaperLine();
    const moment = useMoment();
    const endProblem = useEndProblem();
    const list = useCursorList<ShareableItemRow>('items', props.items, ALLOWED);
    const [papers, setPapers] = useState<ShareableItemRow[]>(
        chosen ? [chosen] : [],
    );
    const [doctor, setDoctor] = useState<ShareableDoctorRow | null>(null);
    const [end, setEnd] = useState(noEnd);
    const [problems, setProblems] = useState<Problems>({});
    /** Every press brings the reader to what is wrong, also when it is the same again. */
    const [presses, setPresses] = useState(0);
    /** The end the open question names; null = no question. */
    const [endsAt, setEndsAt] = useState<Date | null>(null);
    const [busy, setBusy] = useState(false);
    const clock = useServerClock(props.now);
    const [hourFromNow] = useState(() => new Date(clock().getTime() + HOUR));

    // The paper the person came from can stand on a later page of the list: it is shown first then.
    const rows =
        chosen && !list.rows.some(({ id }) => id === chosen.id)
            ? [chosen, ...list.rows]
            : list.rows;
    const full = papers.length >= maxItems;
    const shown: Problems = {
        papers: problems.papers ?? errors.item_ids,
        doctor: problems.doctor ?? errors.doctor_id,
        end: problems.end ?? errors.ends_at ?? errors.hours,
    };

    const check = () => {
        const chosenEnd = endOf(end, clock());
        setPresses((count) => count + 1);
        setProblems({
            papers:
                papers.length === 0
                    ? t('vault_pages.share.papers_missing')
                    : undefined,
            doctor:
                doctor === null
                    ? t('vault_pages.share.doctor_missing')
                    : undefined,
            end: endProblem(end),
        });

        if (papers.length > 0 && doctor !== null && chosenEnd !== null) {
            setEndsAt(chosenEnd.at);
        }
    };
    const share = () => {
        if (doctor === null || endsAt === null) {
            return;
        }

        setBusy(true);
        run(
            {
                method: 'post',
                url: props.shareUrl,
                data: {
                    item_ids: papers.map(({ id }) => id),
                    doctor_id: doctor.id,
                    // The end the person has just read, however long the question lay open.
                    ends_at: endsAt.toISOString(),
                },
            },
            {
                onSuccess: ({ component }) => {
                    // Another page (sign in again) says nothing about the papers.
                    if (component === 'patient/vault/shares') {
                        leaveSharedWord();
                    }
                },
                // The words of a refusal stand in the form or at the top of the page.
                onError: () => setEndsAt(null),
                onFinish: () => setBusy(false),
            },
        );
    };
    const frame = {
        title: t('vault_pages.share.title'),
        documentTitle: t('vault_pages.share.title'),
        barName: props.barName,
        backUrl: props.backUrl,
        backLabel: t('vault_pages.share.back'),
    };

    if (rows.length === 0) {
        return (
            <VaultFrame {...frame}>
                <StateBlock
                    kind="empty"
                    icon={FileX2}
                    title={t('vault_pages.share.empty')}
                    message={t('vault_pages.share.empty_hint')}
                />
            </VaultFrame>
        );
    }

    return (
        <VaultFrame
            {...frame}
            failedWrite="create"
            intro={t('vault_pages.share.intro', { name: props.personName })}
        >
            <form
                noValidate
                className="flex flex-col gap-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    check();
                }}
            >
                <ErrorSummary
                    errors={{ ...shown }}
                    fieldIds={{
                        papers: PAPERS_ID,
                        doctor: doctor === null ? doctorSearchId : null,
                        end: shareEndId(end),
                    }}
                    focusKey={presses}
                />
                <AccountCard
                    title={t('vault_pages.share.papers')}
                    description={t('vault_pages.share.papers_max', {
                        count: maxItems,
                    })}
                >
                    <ul
                        aria-label={t('vault_pages.share.papers')}
                        className="flex flex-col gap-3"
                    >
                        {rows.map((paper, index) => {
                            const ticked = papers.some(
                                ({ id }) => id === paper.id,
                            );

                            return (
                                <li key={paper.id} className="min-w-0">
                                    <Checkbox
                                        id={index === 0 ? PAPERS_ID : undefined}
                                        label={
                                            <span className="[overflow-wrap:anywhere]">
                                                {paper.title}
                                            </span>
                                        }
                                        hint={paperLine(paper)}
                                        checked={ticked}
                                        disabled={full && !ticked}
                                        onCheckedChange={(next) => {
                                            setProblems((now) => ({
                                                ...now,
                                                papers: undefined,
                                            }));
                                            setPapers((now) =>
                                                next === true
                                                    ? [...now, paper]
                                                    : now.filter(
                                                          ({ id }) =>
                                                              id !== paper.id,
                                                      ),
                                            );
                                        }}
                                    />
                                </li>
                            );
                        })}
                    </ul>
                    {list.hasMore ? (
                        <LoadMore
                            onClick={list.loadMore}
                            loading={list.loadingMore}
                            failed={list.moreFailed}
                        />
                    ) : null}
                    <p role="status" className="text-body text-text-secondary">
                        {full ? t('vault_pages.share.papers_full') : ''}
                    </p>
                    <FieldError>{shown.papers}</FieldError>
                </AccountCard>

                <AccountCard title={t('vault_pages.share.doctor')}>
                    <DoctorSearch
                        searchUrl={props.searchUrl}
                        value={doctor}
                        onChange={(next) => {
                            setDoctor(next);
                            setProblems((now) => ({
                                ...now,
                                doctor: undefined,
                            }));
                        }}
                        error={shown.doctor}
                    />
                </AccountCard>

                <AccountCard title={t('vault_pages.share.window')}>
                    <ShareEndField
                        shareWindow={props.shareWindow}
                        clock={clock}
                        after={hourFromNow}
                        value={end}
                        onChange={(next) => {
                            setEnd(next);
                            setProblems((now) => ({ ...now, end: undefined }));
                        }}
                        error={shown.end}
                    />
                </AccountCard>

                <Button type="submit" block className={wrapButton}>
                    {t('vault_pages.share.next')}
                </Button>
            </form>

            <ConfirmDialog
                open={endsAt !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEndsAt(null);
                    }
                }}
                title={t('vault_pages.share.confirm_title')}
                description={
                    doctor && endsAt
                        ? t('vault_pages.share.confirm_body', {
                              doctor: doctor.name,
                              number: doctor.bmdcNumber,
                              date: moment(endsAt),
                          })
                        : undefined
                }
                confirmLabel={t('vault_pages.share.confirm')}
                cancelLabel={t('vault_pages.share.cancel')}
                busy={busy}
                onConfirm={share}
            >
                <ul
                    aria-label={t('vault_pages.shares.papers')}
                    className="flex list-disc flex-col gap-1 pl-6 text-left text-body text-text-primary"
                >
                    {papers.map((paper) => (
                        <li key={paper.id} className="break-words">
                            {`${paper.title} (${paperLine(paper)})`}
                        </li>
                    ))}
                </ul>
                <LimitLine sending={busy} />
            </ConfirmDialog>
        </VaultFrame>
    );
}
