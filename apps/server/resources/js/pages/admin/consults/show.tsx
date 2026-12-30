// One consult for the office (plan-WP-16, routes): its rooms, who was in them by role, who could not come in, the breaks, the times
// nobody looked, and the numbers of the lines. Nothing that was said or written, and no patient's name.
import { useFormat } from '@/kit/i18n/hooks';
import { ScrollBox } from '@/kit/data/data-table';
import { Alert } from '@/kit/feedback/alert';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminCard, AdminPage } from '@/kit/layouts/admin-page';
import { Fact } from '@/pages/admin/bookings/parts';
import type {
    OfficeConsultPage,
    OfficeMinute,
    OfficeRoom,
    OfficeSummary,
} from '@/types/consults-office-pages';
import { ConsultState, QualityWord, useLength } from './parts';

const facts = 'grid grid-cols-2 gap-3 lg:grid-cols-3';

export default function OfficeConsult(page: OfficeConsultPage) {
    const { t } = useI18n();
    const at = useMoment();
    const length = useLength();

    return (
        <AdminPage
            title={t('call_office.one.title', { number: page.number })}
            activeKey="consults"
            back={{ href: '/admin/consults', label: t('call_office.title') }}
        >
            {page.waitsForOffice ? (
                <Alert tone="warning" title={t('call_office.waits')} />
            ) : null}
            <AdminCard title={t('call_office.one.facts')}>
                <dl className={facts}>
                    <Fact label={t('call_office.state')}>
                        <ConsultState status={page.status} />
                    </Fact>
                    <Fact label={t('call_office.doctor')}>
                        {page.doctorName ?? t('call_office.none')}
                    </Fact>
                    <Fact label={t('call_office.time')}>
                        {at(page.startsAt)}
                    </Fact>
                    <Fact label={t('call_office.one.began')}>
                        {at(page.startedAt)}
                    </Fact>
                    <Fact label={t('call_office.one.ended')}>
                        {at(page.endedAt)}
                    </Fact>
                    <Fact label={t('call_office.together')}>
                        {length(page.togetherSeconds)}
                    </Fact>
                    <Fact label={t('call_office.one.outcome')}>
                        {page.outcome === null
                            ? t('call_office.none')
                            : t(`call_office.outcome.${page.outcome}`)}
                    </Fact>
                </dl>
            </AdminCard>
            {page.summary === null ? null : <Summary summary={page.summary} />}
            {page.rooms.length === 0 ? (
                <AdminCard>
                    <p className="text-body text-text-secondary">
                        {t('call_office.one.no_room')}
                    </p>
                </AdminCard>
            ) : (
                page.rooms.map((room) => (
                    <Room key={room.attempt} room={room} />
                ))
            )}
            {page.holes.length === 0 ? null : (
                <AdminCard title={t('call_office.one.holes')}>
                    <p className="text-body text-text-secondary">
                        {t('call_office.one.holes_hint')}
                    </p>
                    <ul className="flex flex-col gap-1 text-body text-text-primary">
                        {page.holes.map((hole) => (
                            <li key={hole.from}>
                                {t('call_office.one.from_until', {
                                    from: at(hole.from),
                                    until: at(hole.until),
                                })}
                            </li>
                        ))}
                    </ul>
                </AdminCard>
            )}
            {page.minutes.length === 0 ? null : (
                <Minutes minutes={page.minutes} />
            )}
        </AdminPage>
    );
}

function useMoment() {
    const { t } = useI18n();
    const format = useFormat();

    return (moment: string | null) =>
        moment === null ? t('call_office.none') : format.dateTime(moment);
}

function Summary({ summary }: { summary: OfficeSummary }) {
    const { t } = useI18n();
    const number = useValue();
    const at = useMoment();
    const length = useLength();

    return (
        <AdminCard title={t('call_office.one.summary')}>
            <dl className={facts}>
                <Fact label={t('call_office.line')}>
                    <QualityWord quality={summary.quality} />
                </Fact>
                <Fact label={t('call_office.one.kbps')}>
                    {number(summary.kbps)}
                </Fact>
                <Fact label={t('call_office.one.lost')}>
                    {number(summary.lost)}
                </Fact>
                <Fact label={t('call_office.one.delay')}>
                    {number(summary.delayMs)}
                </Fact>
                <Fact label={t('call_office.breaks')}>
                    {number(summary.breaks)}
                </Fact>
                <Fact label={t('call_office.one.sound_only')}>
                    {length(summary.soundOnlySeconds)}
                </Fact>
                <Fact label={t('call_office.one.worst')}>
                    <span className="flex flex-wrap items-center gap-2">
                        {at(summary.worstMinute)}
                        <QualityWord quality={summary.worstQuality} />
                    </span>
                </Fact>
            </dl>
        </AdminCard>
    );
}

function useValue() {
    const { t } = useI18n();
    const format = useFormat();

    return (value: number | null) =>
        value === null ? t('call_office.none') : format.number(value);
}

function Room({ room }: { room: OfficeRoom }) {
    const { t } = useI18n();
    const format = useFormat();
    const at = useMoment();
    const length = useLength();

    return (
        <AdminCard
            title={t('call_office.room.title', {
                number: format.number(room.attempt),
            })}
        >
            <dl className={facts}>
                <Fact label={t('call_office.room.opened')}>
                    {at(room.openedAt)}
                </Fact>
                <Fact label={t('call_office.room.gate')}>
                    {at(room.gateOpenedAt)}
                </Fact>
                <Fact label={t('call_office.one.ended')}>
                    {at(room.endedAt)}
                </Fact>
                <Fact label={t('call_office.room.reason')}>
                    {room.endReason === null
                        ? t('call_office.none')
                        : t(`call_office.reason.${room.endReason}`)}
                </Fact>
                <Fact label={t('call_office.together')}>
                    {length(room.togetherSeconds)}
                </Fact>
            </dl>
            <h3 className="text-h3 text-text-primary">
                {t('call_office.room.people')}
            </h3>
            <ul className="flex flex-col gap-2 text-body text-text-primary">
                {room.people.map((one, index) => (
                    <li key={`${one.role}-${index}`} className="flex flex-col">
                        <span className="text-label">
                            {t(`call_office.role.${one.role}`)}
                        </span>
                        <span>
                            {one.joinedAt === null
                                ? t('call_office.room.never_in')
                                : t('call_office.one.from_until', {
                                      from: at(one.joinedAt),
                                      until: at(one.leftAt),
                                  })}
                        </span>
                        {one.isReplaced ? (
                            <span>{t('call_office.room.replaced')}</span>
                        ) : null}
                        {one.triedReason === null ? null : (
                            <span>
                                {t('call_office.room.tried', {
                                    at: at(one.triedAt),
                                    reason: t(
                                        `call_office.tried_reason.${one.triedReason}`,
                                    ),
                                })}
                            </span>
                        )}
                    </li>
                ))}
            </ul>
            {room.breaks.length === 0 ? null : (
                <>
                    <h3 className="text-h3 text-text-primary">
                        {t('call_office.breaks')}
                    </h3>
                    <ul className="flex flex-col gap-1 text-body text-text-primary">
                        {room.breaks.map((one) => (
                            <li key={`${one.party}-${one.at}`}>
                                {t(`call_office.role.${one.party}`)}{' '}
                                {t('call_office.one.from_until', {
                                    from: at(one.at),
                                    until: at(one.backAt),
                                })}
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </AdminCard>
    );
}

function Minutes({ minutes }: { minutes: OfficeMinute[] }) {
    const { t } = useI18n();
    const number = useValue();
    const format = useFormat();
    const title = t('call_office.one.minutes');
    const cell = 'px-3 py-2';

    return (
        <AdminCard title={title}>
            <ScrollBox label={title}>
                <table className="w-full min-w-160 text-left text-body text-text-primary">
                    <caption className="sr-only">{title}</caption>
                    <thead className="text-label text-text-secondary">
                        <tr>
                            {[
                                'one.minute',
                                'one.who',
                                'line',
                                'one.kbps',
                                'one.lost',
                                'one.delay',
                                'one.picture',
                            ].map((word) => (
                                <th key={word} scope="col" className={cell}>
                                    {t(`call_office.${word}`)}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {minutes.map((one, index) => (
                            <tr
                                key={`${one.minute}-${index}`}
                                className="border-t border-border-default"
                            >
                                <td className={cell}>
                                    {format.time(one.minute)}
                                </td>
                                <td className={cell}>
                                    {t(`call_office.role.${one.role}`)}
                                </td>
                                <td className={cell}>
                                    <QualityWord quality={one.quality} />
                                </td>
                                <td className={cell}>{number(one.kbps)}</td>
                                <td className={cell}>{number(one.lost)}</td>
                                <td className={cell}>{number(one.delayMs)}</td>
                                <td className={cell}>
                                    {t(
                                        one.hasPicture
                                            ? 'call_office.one.yes'
                                            : 'call_office.one.no',
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </ScrollBox>
        </AdminCard>
    );
}
