// The parts of the number move page (plan-WP-08 decision 37): the two full numbers for the calls, the
// photos, what a check found, what to read before a decision, and the move a way back wants to undo.
// Every fact comes from the server; a part shows it and decides nothing.
import { router } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { requestJson } from '@/kit/admin/request-json';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { Icon } from '@/kit/icons/icon';
import { AdminCard } from '@/kit/layouts/admin-page';
import type {
    ChangedSinceMove,
    FirstMove,
    PhoneMoveEvidence,
    PhoneMovePageProps,
} from '@/types/admin-pages';

type Move = PhoneMovePageProps['move'];

/** The days `earlier` counts back (decision 37; types/admin-pages.d.ts, EarlierMoves). */
const EARLIER_DAYS = 90;

/** A list of facts: the label beside its value, one under the other on a phone. */
export function Facts({
    rows,
}: {
    rows: { label: string; value: ReactNode; className?: string }[];
}) {
    return (
        <dl className="grid gap-x-6 gap-y-2 text-body sm:grid-cols-[max-content_1fr]">
            {rows.map((row) => (
                <div key={row.label} className="contents">
                    <dt className="text-text-secondary">{row.label}</dt>
                    <dd
                        className={`min-w-0 break-words text-text-primary ${row.className ?? ''}`}
                    >
                        {row.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

export function MatchBadge({ matched }: { matched: boolean }) {
    const { t } = useI18n();

    return (
        <Badge tone={matched ? 'success' : 'warning'}>
            {matched
                ? t('accounts.admin.move.matches')
                : t('accounts.admin.move.no_match')}
        </Badge>
    );
}

/** The names of the two numbers. In a way back "old" and "new" would name them the wrong way round. */
export function useNumberNames(returns: boolean): {
    now: string;
    asks: string;
} {
    const { t } = useI18n();

    return returns
        ? {
              now: t('accounts.admin.move.fact.now'),
              asks: t('accounts.admin.move.fact.left'),
          }
        : {
              now: t('accounts.admin.moves.column.old'),
              asks: t('accounts.admin.moves.column.new'),
          };
}

/**
 * Both full numbers, for the calls staff make. Each press is logged by the server. They live in the
 * state of this part only: never in the page props, the address, the history or the clipboard.
 */
export function NumbersForCalls({
    url,
    returns,
}: {
    url: string;
    returns: boolean;
}) {
    const { t } = useI18n();
    const names = useNumberNames(returns);
    const [numbers, setNumbers] = useState<{ old: string; new: string } | null>(
        null,
    );
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);

    const show = async () => {
        setBusy(true);
        setFailure(null);

        const result = await requestJson<{ old: string; new: string }>(url);

        setBusy(false);

        if (result.ok) {
            setNumbers(result.data);

            return;
        }

        setFailure(result.message ?? t('accounts.admin.move.numbers.failed'));

        // The request is not what this page shows any more.
        if (result.status === 409) {
            router.reload();
        }
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-1">
                <h3 className="text-body-strong text-text-primary">
                    {t('accounts.admin.move.numbers.title')}
                </h3>
                <p className="text-small text-text-secondary">
                    {t('accounts.admin.move.numbers.body')}
                </p>
            </div>
            {failure ? <Alert tone="danger" title={failure} announce /> : null}
            <div aria-live="polite">
                {numbers ? (
                    <Facts
                        rows={[
                            {
                                label: names.now,
                                value: numbers.old,
                                className: 'text-mono',
                            },
                            {
                                label: names.asks,
                                value: numbers.new,
                                className: 'text-mono',
                            },
                        ]}
                    />
                ) : null}
            </div>
            {numbers ? null : (
                <Button
                    variant="secondary"
                    className="self-start"
                    loading={busy}
                    onClick={() => void show()}
                >
                    {t('accounts.admin.move.numbers.show')}
                </Button>
            )}
            <p className="text-small text-text-secondary">
                {t('accounts.admin.move.numbers.logged')}
            </p>
        </div>
    );
}

/** The photos as links: a picture opens on a press only, and the server logs each view. */
export function EvidenceLinks({ evidence }: { evidence: PhoneMoveEvidence[] }) {
    const { t } = useI18n();

    return evidence.length === 0 ? (
        <p className="text-body text-text-secondary">
            {t('accounts.admin.move.evidence.none')}
        </p>
    ) : (
        <ul className="flex flex-col gap-2">
            {evidence.map((item) => (
                <li key={item.evidenceId}>
                    <a
                        href={item.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex min-h-touch items-center gap-2 text-label text-text-link underline-offset-4 hover:underline"
                    >
                        <Icon icon={ExternalLink} size="sm" />
                        {t(`accounts.admin.move.evidence.${item.kind}`)}
                    </a>
                </li>
            ))}
        </ul>
    );
}

/** What a check found. The approver decides on this, so it stands where the approval is. */
export function CheckFacts({ move }: { move: Move }) {
    const { t } = useI18n();
    const format = useFormat();
    const missing = t('accounts.admin.move.result.not_written');

    return (
        <Facts
            rows={[
                {
                    label: t('accounts.admin.move.trail.checked_by'),
                    value:
                        move.checkedByName ??
                        t('accounts.admin.move.trail.not_yet'),
                },
                ...(move.checkedAt === null
                    ? []
                    : [
                          {
                              label: t('accounts.admin.move.result.checked_at'),
                              value: format.dateTime(move.checkedAt),
                          },
                      ]),
                ...(move.checkedByName === null
                    ? []
                    : [
                          {
                              label: t('accounts.admin.move.result.face'),
                              value: move.faceMatched
                                  ? t('accounts.admin.move.result.face_matched')
                                  : missing,
                          },
                          {
                              label: move.returns
                                  ? t(
                                        'accounts.admin.move.result.answer_return',
                                    )
                                  : t('accounts.admin.move.result.answer'),
                              value: move.oldNumberAnswer
                                  ? t(
                                        `accounts.admin.move.answer.${move.oldNumberAnswer}`,
                                    )
                                  : missing,
                          },
                      ]),
                ...(move.checkNote === null
                    ? []
                    : [
                          {
                              label: t('accounts.admin.move.note'),
                              value: move.checkNote,
                              className: 'whitespace-pre-wrap',
                          },
                      ]),
            ]}
        />
    );
}

/** The signs of trouble the server counted, as sentences; nothing when there is none. */
export function ReadFirst({ move }: { move: Move }) {
    const { t } = useI18n();
    const format = useFormat();
    const { earlier } = move;
    const lines = [
        move.otherClaims > 0 &&
            t('accounts.admin.move.care.other_claims', { n: move.otherClaims }),
        move.otherAccounts > 0 &&
            t('accounts.admin.move.care.other_accounts', {
                n: move.otherAccounts,
            }),
        earlier.objected > 0 &&
            [
                t('accounts.admin.move.care.objected', {
                    n: earlier.objected,
                    days: EARLIER_DAYS,
                }),
                ...(earlier.lastObjectedAt === null
                    ? []
                    : [
                          t('accounts.admin.move.care.objected_last', {
                              when: format.dateTime(earlier.lastObjectedAt),
                          }),
                      ]),
            ].join(' '),
        earlier.refused > 0 &&
            t('accounts.admin.move.care.refused', {
                n: earlier.refused,
                days: EARLIER_DAYS,
            }),
        (!move.nameMatched || !move.birthDateMatched) &&
            t('accounts.admin.move.care.mismatch'),
        move.tries > 1 &&
            t('accounts.admin.move.care.tries', { n: move.tries }),
    ].filter((line) => line !== false);

    return lines.length === 0 ? null : (
        <Alert tone="warning" title={t('accounts.admin.move.care.title')}>
            <ul className="flex list-disc flex-col gap-1 pl-5">
                {lines.map((line) => (
                    <li key={line}>{line}</li>
                ))}
            </ul>
        </Alert>
    );
}

/** The way back in the words of the plan: how the account left the number, and what locked it. */
export function BackStory({ first }: { first: FirstMove }) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <Alert tone="warning" title={t('accounts.admin.move.back.title')}>
            <p>
                {first.leftAt === null
                    ? t(`accounts.admin.move.back.left_${first.leftBy}_undated`)
                    : t(`accounts.admin.move.back.left_${first.leftBy}`, {
                          when: format.dateTime(first.leftAt),
                      })}
            </p>
            {first.lockedAt !== null && first.lockedBy !== null ? (
                <p>
                    {t(`accounts.admin.move.back.locked_${first.lockedBy}`, {
                        when: format.dateTime(first.lockedAt),
                    })}
                </p>
            ) : null}
            <p>{t('accounts.admin.move.back.holder')}</p>
        </Alert>
    );
}

/** What changed in the families since the move: the approval does not undo it, so somebody must ask. */
function ChangedSince({
    changes,
    status,
}: {
    changes: ChangedSinceMove[];
    status: Move['status'];
}) {
    const { t } = useI18n();
    const format = useFormat();

    return (
        <section className="flex flex-col gap-2">
            <h3 className="text-body-strong text-text-primary">
                {t('accounts.admin.move.changed.title')}
            </h3>
            <ul className="flex list-disc flex-col gap-1 pl-5 text-body text-text-primary">
                {changes.map((change) => (
                    <li key={`${change.what}-${change.at}-${change.name}`}>
                        {t(`accounts.admin.move.changed.${change.what}`, {
                            family: change.familyName,
                            name:
                                change.name ??
                                t('accounts.admin.move.changed.someone'),
                            when: format.dateTime(change.at),
                        })}
                    </li>
                ))}
            </ul>
            {status === 'rejected' ? null : (
                <p className="text-body text-text-secondary">
                    {status === 'completed'
                        ? t('accounts.admin.move.changed.done')
                        : t('accounts.admin.move.changed.ask')}
                </p>
            )}
        </section>
    );
}

/** The move a way back wants to undo: who decided it, on what, and with which photos. */
export function FirstMoveCard({
    first,
    status,
}: {
    first: FirstMove;
    status: Move['status'];
}) {
    const { t } = useI18n();
    // A move with both codes was checked by nobody.
    const decided = first.leftBy === 'support';

    return (
        <AdminCard title={t('accounts.admin.move.first.title')}>
            {first.changedSince.length > 0 ? (
                <ChangedSince changes={first.changedSince} status={status} />
            ) : null}
            {decided ? (
                <Facts
                    rows={[
                        ...(first.nameMatched === null
                            ? []
                            : [
                                  {
                                      label: t(
                                          'accounts.admin.move.typed_name',
                                      ),
                                      value: (
                                          <MatchBadge
                                              matched={first.nameMatched}
                                          />
                                      ),
                                  },
                              ]),
                        ...(first.birthDateMatched === null
                            ? []
                            : [
                                  {
                                      label: t(
                                          'accounts.admin.move.typed_birth_date',
                                      ),
                                      value: (
                                          <MatchBadge
                                              matched={first.birthDateMatched}
                                          />
                                      ),
                                  },
                              ]),
                        {
                            label: t('accounts.admin.move.trail.checked_by'),
                            value:
                                first.checkedByName ??
                                t('accounts.admin.move.result.not_written'),
                        },
                        {
                            label: t('accounts.admin.move.result.answer'),
                            value: first.oldNumberAnswer
                                ? t(
                                      `accounts.admin.move.answer.${first.oldNumberAnswer}`,
                                  )
                                : t('accounts.admin.move.result.not_written'),
                        },
                        ...(first.checkNote === null
                            ? []
                            : [
                                  {
                                      label: t('accounts.admin.move.note'),
                                      value: first.checkNote,
                                      className: 'whitespace-pre-wrap',
                                  },
                              ]),
                        {
                            label: t('accounts.admin.move.trail.approved_by'),
                            value:
                                first.approvedByName ??
                                t('accounts.admin.move.result.not_written'),
                        },
                    ]}
                />
            ) : (
                <p className="text-body text-text-primary">
                    {t('accounts.admin.move.first.not_checked')}
                </p>
            )}
            {first.evidence.length > 0 ? (
                <section className="flex flex-col gap-2">
                    <h3 className="text-body-strong text-text-primary">
                        {t('accounts.admin.move.first.evidence')}
                    </h3>
                    <EvidenceLinks evidence={first.evidence} />
                </section>
            ) : null}
        </AdminCard>
    );
}
