// PA-58, sharing papers with a doctor (plan-WP-18 decisions 39 to 41, CR-29): choose papers, one
// doctor and the end. No PIN is asked, so one question stands in its place: it names the doctor, the
// papers and the end before anything is sent.
import { FileX2 } from 'lucide-react';
import type { VisitOptions } from '@inertiajs/core';
import { useCallback, useEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import {
    AccountCard,
    usePlainRun,
    wrapButton,
} from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { usePageErrors } from '@/kit/auth/code-step';
import { LoadMore } from '@/kit/data/pagination';
import { useCursorList } from '@/kit/data/use-list';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { Checkbox } from '@/kit/forms/checkbox';
import { ErrorSummary } from '@/kit/forms/error-summary';
import { FieldError } from '@/kit/forms/form-field';
import { useI18n } from '@/kit/i18n/i18n';
import { SignedOutNote, stayAtSignIn } from '@/kit/vault/signed-out';
import { VaultFrame } from '@/kit/vault/vault-frame';
import { useNextPage } from '@/lib/next-page';
import { useServerClock } from '@/lib/server-clock';
import type {
    DoctorReads,
    DoctorReadsRow,
    ShareableDoctorRow,
    ShareableItemRow,
    VaultShareNewPageProps,
} from '@/types/vault-pages';
import { DoctorSearch, doctorSearchId } from './parts/doctor-search';
import { usePaperLine } from './parts/paper';
import {
    ShareEndField,
    shareEndId,
    useEndProblem,
    useShareEnd,
} from './parts/share-end';
import { ShareQuestion } from './parts/share-question';
import { leaveSharedWord } from './parts/shared-word';

const ALLOWED = { filters: [], sorts: [] };
const HOUR = 60 * 60 * 1000;
/** The first paper: where "choose at least one paper" leads. */
const PAPERS_ID = 'share-papers';

type Problems = { papers?: string; doctor?: string; end?: string };

export default function VaultShareNew(props: VaultShareNewPageProps) {
    const { t } = useI18n();
    const { chosen, maxItems } = props;
    const nextPage = useNextPage();
    /** The visit of "Yes, share": it stays on this page when the login is over. */
    const stay = useRef<ReturnType<typeof stayAtSignIn> | null>(null);
    const place = useCallback(
        (options: VisitOptions) =>
            nextPage({ ...options, ...stay.current?.options }),
        [nextPage],
    );
    const run = usePlainRun(place);
    const errors = usePageErrors();
    const paperLine = usePaperLine();
    const endProblem = useEndProblem();
    const list = useCursorList<ShareableItemRow>('items', props.items, ALLOWED);
    const [papers, setPapers] = useState<ShareableItemRow[]>(
        chosen ? [chosen] : [],
    );
    const [doctor, setDoctor] = useState<ShareableDoctorRow | null>(null);
    const [problems, setProblems] = useState<Problems>({});
    /** Every press brings the reader to what is wrong, also when it is the same again. */
    const [presses, setPresses] = useState(0);
    /** What the chosen doctor can read now, asked at every press; the question is open while it stands here. From the press until the question is closed the end stays as it was read (`look`). */
    const [reads, setReads] = useState<DoctorReadsRow[] | null>(null);
    const [look, setLook] = useState<
        'none' | 'looking' | 'answered' | 'failed' | 'signed out'
    >('none');
    const looking = useRef<AbortController | null>(null);
    const next = useRef<HTMLButtonElement>(null);
    const [busy, setBusy] = useState(false);
    const clock = useServerClock(props.now);
    const { end, endsAt, choose } = useShareEnd(
        clock,
        look === 'looking' || look === 'answered',
    );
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
        end: problems.end ?? errors.ends_at,
    };

    useEffect(() => () => looking.current?.abort(), []);

    /** Something else is chosen: an answer about the choice before is no answer any more. */
    const stopLooking = () => {
        looking.current?.abort();
        setLook('none');
    };
    const ask = async (readsUrl: string) => {
        looking.current?.abort();
        const request = new AbortController();
        looking.current = request;
        setLook('looking');
        const answer = await requestJson<DoctorReads>(readsUrl, {
            method: 'GET',
            signal: request.signal,
        });

        if (request.signal.aborted) {
            return;
        }

        if (answer.ok) {
            // A button that waits loses the focus: it has it again before the question opens, which gives it back when it closes.
            flushSync(() => setLook('answered'));
            next.current?.focus({ preventScroll: true });
            setReads(answer.data.data);
        } else {
            setLook(
                [401, 419].includes(answer.status) ? 'signed out' : 'failed',
            );
        }
    };
    const closeQuestion = () => {
        setReads(null);
        setLook('none');
    };
    const check = () => {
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

        if (papers.length > 0 && doctor !== null && endsAt !== null) {
            void ask(doctor.readsUrl);
        }
    };
    const share = () => {
        if (doctor === null || endsAt === null) {
            return;
        }

        // What is chosen lives on this page only: it stays, and the person signs in beside it.
        stay.current = stayAtSignIn(() => {
            closeQuestion();
            setLook('signed out');
        });
        setBusy(true);
        run(
            {
                method: 'post',
                url: props.shareUrl,
                data: {
                    item_ids: papers.map(({ id }) => id),
                    doctor_id: doctor.id,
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
                onError: closeQuestion,
                onFinish: () => {
                    stay.current?.end();
                    setBusy(false);
                },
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
                                            stopLooking();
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
                            stopLooking();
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
                        endsAt={endsAt}
                        onChange={(next) => {
                            stopLooking();
                            choose(next);
                            setProblems((now) => ({ ...now, end: undefined }));
                        }}
                        error={shown.end}
                    />
                </AccountCard>

                {look === 'failed' ? (
                    <Alert
                        tone="danger"
                        announce
                        title={t('vault_pages.share.look_failed')}
                    />
                ) : null}
                {look === 'signed out' ? <SignedOutNote /> : null}
                <Button
                    ref={next}
                    type="submit"
                    block
                    className={wrapButton}
                    loading={look === 'looking'}
                >
                    {t('vault_pages.share.next')}
                </Button>
            </form>

            {doctor && endsAt && reads ? (
                <ShareQuestion
                    doctor={doctor}
                    papers={papers}
                    reads={reads}
                    endsAt={endsAt}
                    sharesUrl={props.backUrl}
                    busy={busy}
                    onClose={closeQuestion}
                    onShare={share}
                />
            ) : null}
        </VaultFrame>
    );
}
