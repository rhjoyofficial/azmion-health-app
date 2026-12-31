// One complaint for whoever of ours may read it (AD-19, plan-WP-15 decisions 27 to 30): the case, its history, and the steps that this
// reader may take. What a step costs (the person reads it, the case leaves this reader) stands before the button.
import { Link } from '@inertiajs/react';
import { Button } from '@/kit/actions/button';
import { useState } from 'react';
import { ActButton, WholeNumber } from '@/kit/support/office-parts';
import { Alert } from '@/kit/feedback/alert';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { OtherErrors } from '@/kit/forms/other-errors';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, useAdminRun } from '@/kit/layouts/admin-page';
import type { ComplaintLine, ComplaintPage } from '@/types/complaint-pages';
import { AddVisit, ChangeCase } from './desk-change';
import { CaseRecording } from './desk-recording';
import { DeskState } from './desk-state';
import { Questions, WriteInCase } from './desk-write';
import { Fact } from './parts';
import type { DeskFrame } from './parts';

export function DeskComplaint({
    Frame,
    page,
}: {
    Frame: DeskFrame;
    page: ComplaintPage;
}) {
    const { t } = useI18n();
    const { run, dialog } = useAdminRun();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const { complaint, urls } = page;
    const isInWork =
        complaint.state !== 'resolved' && complaint.state !== 'closed';

    return (
        <Frame
            title={complaint.number}
            back={{ href: page.listUrl, label: t('complaints_desk.back') }}
            dialog={dialog}
        >
            <OtherErrors errors={errors} fields={[]} />
            {complaint.urgentAt === null ? null : (
                <Alert tone="danger" title={t('complaints_desk.danger.title')}>
                    <p>{t('complaints_desk.danger.body')}</p>
                    <div className="mt-3">
                        <ActButton
                            url={urls.seen}
                            data={{ urgent_at: complaint.urgentAt }}
                            label={t('complaints_desk.seen')}
                            run={run}
                            onRefused={setErrors}
                            variant="primary"
                        />
                    </div>
                </Alert>
            )}
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <div className="flex min-w-0 flex-col gap-6 lg:order-2">
                    <Facts page={page} />
                    {complaint.may.take ? (
                        <AdminCard>
                            <ActButton
                                url={urls.take}
                                label={t('complaints_desk.take')}
                                run={run}
                                onRefused={setErrors}
                                variant="primary"
                            />
                        </AdminCard>
                    ) : null}
                    {complaint.isMine ? (
                        <ChangeCase page={page} run={run} />
                    ) : null}
                    {complaint.may.addVisit ? (
                        <AddVisit page={page} run={run} />
                    ) : null}
                </div>
                <div className="flex min-w-0 flex-col gap-6">
                    <AdminCard title={t('complaints_desk.words')}>
                        <p className="text-body break-words whitespace-pre-line text-text-primary">
                            {complaint.words}
                        </p>
                    </AdminCard>
                    <AdminCard title={t('complaints_desk.history')}>
                        <ol className="flex flex-col gap-4">
                            {complaint.lines.map((line) => (
                                <Line key={line.id} line={line} />
                            ))}
                        </ol>
                    </AdminCard>
                    {page.recording === null ? null : (
                        <CaseRecording
                            caseId={complaint.id}
                            recording={page.recording}
                        />
                    )}
                    {page.aidsUrl === null ? null : (
                        <Button
                            asChild
                            variant="secondary"
                            className="self-start"
                        >
                            <Link href={page.aidsUrl}>
                                {t('complaints_desk.aids')}
                            </Link>
                        </Button>
                    )}
                    {complaint.isMine ? (
                        <WriteInCase page={page} />
                    ) : isInWork ? (
                        <p className="text-body text-text-secondary">
                            {t(
                                complaint.may.take
                                    ? 'complaints_desk.take_hint'
                                    : complaint.reopened > 2
                                      ? 'complaints_desk.admin_only'
                                      : 'complaints_desk.other_handles',
                            )}
                        </p>
                    ) : null}
                    {complaint.doctor === null ? null : (
                        <Questions page={page} />
                    )}
                </div>
            </div>
        </Frame>
    );
}

function Facts({ page: { complaint, urls } }: { page: ComplaintPage }) {
    const { t } = useI18n();
    const format = useFormat();
    const { doctor } = complaint;

    return (
        <AdminCard title={t('complaints_desk.case')}>
            <div className="flex flex-wrap gap-2">
                <DeskState state={complaint.state} />
                {complaint.isClinical ? (
                    <Badge tone="info">{t('complaints_desk.clinical')}</Badge>
                ) : null}
                {complaint.isLate ? (
                    <Badge tone="danger">{t('complaints_desk.late')}</Badge>
                ) : null}
            </div>
            <dl className="flex flex-col gap-3 text-body text-text-primary">
                <Fact label={t('complaints_desk.column.topic')}>
                    {t(`complaints_desk.topic.${complaint.topic}`)}
                </Fact>
                <Fact label={t('complaints_desk.from')}>
                    {complaint.name ?? t('complaints_desk.nameless')}
                    {complaint.who === null
                        ? null
                        : ` (${t(`complaints_desk.who.${complaint.who}`)})`}
                </Fact>
                {complaint.email === null ? null : (
                    <Fact label={t('complaints_desk.email')}>
                        <a
                            href={`mailto:${complaint.email}`}
                            className="inline-flex min-h-touch items-center break-all text-text-link underline underline-offset-4"
                        >
                            {complaint.email}
                        </a>
                    </Fact>
                )}
                <Fact label={t('complaints_desk.received')}>
                    {format.dateTime(complaint.createdAt)}
                </Fact>
                <Fact label={t('complaints_desk.due')}>
                    {format.date(complaint.dueAt)}
                </Fact>
                {complaint.reopened === 0 ? null : (
                    <Fact label={t('complaints_desk.reopened')}>
                        {t('complaints_desk.times', {
                            count: complaint.reopened,
                        })}
                    </Fact>
                )}
                {complaint.hasVisit ? (
                    <Fact label={t('complaints_desk.visit')}>
                        {complaint.visitAt === null
                            ? t('complaints_desk.visit.now')
                            : format.dateTime(complaint.visitAt)}
                    </Fact>
                ) : null}
                {doctor === null ? null : (
                    <Fact label={t('complaints_desk.about_doctor')}>
                        {doctor.name}
                        {doctor.complaints === null ? null : (
                            <span className="block text-small text-text-secondary">
                                {t('complaints_desk.doctor_count', {
                                    count: doctor.complaints,
                                })}
                            </span>
                        )}
                    </Fact>
                )}
                {complaint.colleague === null ? null : (
                    <Fact label={t('complaints_desk.about_colleague')}>
                        {complaint.colleague.name ??
                            t('complaints_desk.somebody')}
                    </Fact>
                )}
                <Fact label={t('complaints_desk.column.handled_by')}>
                    {complaint.handledBy ?? t('complaints_desk.nobody')}
                </Fact>
            </dl>
            {complaint.seenBy === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('complaints_desk.seen_by', { name: complaint.seenBy })}
                </p>
            )}
            <WholeNumber masked={complaint.phone} url={urls.number} />
            {complaint.refundUrl === null ? null : (
                <a
                    href={complaint.refundUrl}
                    className="inline-flex min-h-touch items-center self-start text-label text-text-link underline underline-offset-4"
                >
                    {t('complaints_desk.refund')}
                </a>
            )}
        </AdminCard>
    );
}

function Line({ line }: { line: ComplaintLine }) {
    const { t } = useI18n();
    const changed = [
        ...new Set(
            line.changed.map((field) => t(`complaints_desk.changed.${field}`)),
        ),
    ];

    return (
        <li className="flex flex-col gap-1 border-t border-border-default pt-3 first:border-t-0 first:pt-0">
            <p className="flex flex-wrap items-baseline gap-x-2 text-small text-text-secondary">
                <span className="text-body-strong break-words text-text-primary">
                    {line.isFromPerson
                        ? t('complaints_desk.person')
                        : (line.by ?? t('complaints_desk.somebody'))}
                </span>
                <DateText value={line.at} mode="datetime" />
                <span>
                    {t(
                        line.isForPerson
                            ? 'complaints_desk.for_person'
                            : 'complaints_desk.for_us',
                    )}
                </span>
            </p>
            {line.state === null ? null : (
                <p className="text-body text-text-secondary">
                    {t('complaints_desk.to_state', {
                        state: t(`complaints_desk.state.${line.state}`),
                    })}
                </p>
            )}
            {changed.length === 0 ? null : (
                <p className="text-body text-text-secondary">
                    {t('complaints_desk.changed', { what: changed.join(', ') })}
                </p>
            )}
            {line.note === null ? null : (
                <p className="text-body break-words whitespace-pre-line text-text-primary">
                    {line.note}
                </p>
            )}
        </li>
    );
}
