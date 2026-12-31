// All tokens in sums, and the invites in numbers (WP-14c). Sums only: no name, no login, no single movement.
import { StatTile } from '@/kit/display/stat-tile';
import { Alert } from '@/kit/feedback/alert';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { PerkNumbersPage } from '@/types/perks-pages';
import { Fact, cardClass } from '../money/parts';
import { PerkTabs } from './parts';

const grid = 'grid gap-3 sm:grid-cols-2 lg:grid-cols-4';

export default function Tokens({
    tokens,
    days,
    sources,
    inviteDays,
    invites,
}: PerkNumbersPage) {
    const { t } = useI18n();
    const format = useFormat();
    const waiting = invites.friends - invites.counted - invites.passedOver;

    return (
        <AdminPage
            title={t('perks_admin.tokens.title')}
            description={t('perks_admin.tokens.description')}
            activeKey="perks"
        >
            <PerkTabs current="tokens" />
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('perks_admin.tokens.all')}
                </h2>
                <div className={grid}>
                    <StatTile
                        label={t('perks_admin.tokens.open')}
                        value={tokens.open}
                        trend={null}
                    />
                    <StatTile
                        label={t('perks_admin.tokens.worth')}
                        value={format.money(tokens.worthTaka)}
                        trend={null}
                    />
                    <StatTile
                        label={t('perks_admin.tokens.spent')}
                        value={tokens.spent}
                        trend={null}
                    />
                    <StatTile
                        label={t('perks_admin.tokens.ended')}
                        value={tokens.ended}
                        trend={null}
                    />
                </div>
                <p className="text-body text-text-secondary">
                    {t('perks_admin.tokens.more', {
                        given: format.number(tokens.given),
                        aside: format.number(tokens.putAside),
                        per_taka: format.number(tokens.perTaka),
                    })}
                </p>
                <p className="text-body text-text-secondary">
                    {t('perks_admin.rules.default', {
                        tokens: format.number(tokens.perTakaPaid),
                        share: format.share(tokens.mostBp),
                    })}
                </p>
            </section>
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('perks_admin.tokens.sources', {
                        days: format.number(days),
                    })}
                </h2>
                {sources.length === 0 ? (
                    <p className="text-body text-text-secondary">
                        {t('perks_admin.tokens.none')}
                    </p>
                ) : (
                    <dl className={`${cardClass} ${grid}`}>
                        {sources.map(({ source, tokens: sum }) => (
                            <Fact
                                key={source}
                                label={t(`perks_admin.source.${source}`)}
                            >
                                {format.number(sum)}
                            </Fact>
                        ))}
                    </dl>
                )}
            </section>
            <section className="flex flex-col gap-3">
                <h2 className="text-h2 text-text-primary">
                    {t('perks_admin.invites.title', {
                        days: format.number(inviteDays),
                    })}
                </h2>
                {invites.isOpen ? null : (
                    <Alert
                        tone="warning"
                        title={t('perks_admin.invites.paused')}
                    />
                )}
                <div className={grid}>
                    {(
                        [
                            ['friends', invites.friends],
                            ['counted', invites.counted],
                            ['waiting', waiting],
                            ['passed_over', invites.passedOver],
                        ] as const
                    ).map(([key, value]) => (
                        <StatTile
                            key={key}
                            label={t(`perks_admin.invites.${key}`)}
                            value={value}
                            trend={null}
                        />
                    ))}
                </div>
                <p className="text-body text-text-secondary">
                    {t('perks_admin.invites.inviters', {
                        people: format.number(invites.inviters),
                    })}
                </p>
            </section>
        </AdminPage>
    );
}
