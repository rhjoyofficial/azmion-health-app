// The medical lead reads what the AI wrote about one consult (plan-WP-20, routes of 20b): first the reason, and every look is written
// down with it. Nothing can be changed here. HEALTH DATA after the reason: it lives in this page alone and in no address.
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { requestJson } from '@/kit/admin/request-json';
import { Proposals, TalkLines } from '@/kit/ai/proposals';
import { Alert } from '@/kit/feedback/alert';
import { FormField } from '@/kit/forms/form-field';
import { Textarea } from '@/kit/forms/textarea';
import { useI18n } from '@/kit/i18n/i18n';
import type { AdminAiConsultPage } from '@/types/ai-pages';
import type { WorkAi, WorkTalk } from '@/types/work-pages';

/** `talk` null: no open case was named. */
type Found = { ai: WorkAi; talk: WorkTalk | null };

const KINDS = ['soap', 'prescription', 'care_plan'] as const;
/** Everything is closed here: these are never called. */
const nothing = { take: () => null, decide: () => {}, again: () => {} };

export default function AiOfConsult({
    openUrl,
    reasonMinChars,
    case: behind,
}: AdminAiConsultPage) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const [found, setFound] = useState<Found | null>(null);
    const [isBusy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const open = async (cursor: string | null) => {
        setBusy(true);
        const got = await requestJson<Found>(
            cursor === null
                ? openUrl
                : `${openUrl}?cursor=${encodeURIComponent(cursor)}`,
            {
                method: 'POST',
                body: {
                    reason,
                    ...(behind === null
                        ? {}
                        : { case: behind.kind, case_id: behind.id }),
                },
            },
        );
        setBusy(false);

        if (!got.ok) {
            setProblem(
                got.errors.reason ?? got.message ?? t('ai.work.no_answer'),
            );

            return;
        }

        setProblem(null);
        setFound((before) => ({
            ai: got.data.ai,
            talk:
                got.data.talk === null
                    ? null
                    : {
                          ...got.data.talk,
                          data: [
                              ...(cursor === null
                                  ? []
                                  : (before?.talk?.data ?? [])),
                              ...got.data.talk.data,
                          ],
                      },
        }));
    };

    return (
        <AdminPage
            title={t('admin_ai.consult.title')}
            description={t('admin_ai.consult.description')}
            activeKey="ai"
        >
            {found === null ? (
                <AdminCard>
                    <FormField
                        label={t('admin_ai.consult.reason')}
                        hint={t('admin_ai.consult.reason_hint')}
                        required
                    >
                        {(control) => (
                            <Textarea
                                {...control}
                                rows={3}
                                maxLength={500}
                                value={reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button
                        className="self-start"
                        disabled={reason.trim().length < reasonMinChars}
                        loading={isBusy}
                        onClick={() => void open(null)}
                    >
                        {t('admin_ai.consult.open')}
                    </Button>
                </AdminCard>
            ) : (
                <>
                    {KINDS.map((kind) => (
                        <AdminCard
                            key={kind}
                            title={t(`ai.work.title.${kind}`)}
                        >
                            <Proposals
                                ai={found.ai}
                                draft={found.ai.drafts[kind]}
                                title={t(`ai.work.title.${kind}`)}
                                actions={nothing}
                                isBusy={false}
                            />
                        </AdminCard>
                    ))}
                    <AdminCard title={t('ai.work.talk.title')}>
                        {found.talk === null ? (
                            <p className="text-body text-text-primary">
                                {t('admin_ai.consult.talk_shut')}
                            </p>
                        ) : found.talk.data.length === 0 ? (
                            <p className="text-body text-text-primary">
                                {t('ai.work.talk.empty')}
                            </p>
                        ) : (
                            <TalkLines talk={found.talk} />
                        )}
                        {!found.talk?.nextCursor ? null : (
                            <Button
                                variant="secondary"
                                className="self-start"
                                loading={isBusy}
                                onClick={() =>
                                    void open(found.talk?.nextCursor ?? null)
                                }
                            >
                                {t('ai.work.talk.more')}
                            </Button>
                        )}
                    </AdminCard>
                </>
            )}
            {problem === null ? null : (
                <Alert tone="danger" announce title={problem} />
            )}
        </AdminPage>
    );
}
