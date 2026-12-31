// PA-57, one paper (plan-WP-18 decisions 12, 14 and 18 to 21): its pictures for every reader, and in
// `own` what only the own side may know or do. For a caregiver and a family adult that group is
// absent, and the page says nothing about it.
import { Link } from '@inertiajs/react';
import { EyeOff, ImageOff } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { AccountCard, wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { DateText } from '@/kit/display/text';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { useI18n } from '@/kit/i18n/i18n';
import { ValuesOfPaper } from '@/kit/vault/value-view';
import { VaultFrame } from '@/kit/vault/vault-frame';
import type { VaultItemPageProps } from '@/types/vault-pages';
import { OriginalPdf } from './parts/original-pdf';
import { OwnSideActions } from './parts/own-side';
import { PaperIcon } from './parts/paper';
import { takeAddedWord } from './parts/shared-word';
import { Viewer } from './parts/viewer';

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-wrap justify-between gap-x-4 gap-y-1">
            <dt className="text-body text-text-secondary">{label}</dt>
            <dd className="min-w-0 text-body-strong break-words text-text-primary">
                {children}
            </dd>
        </div>
    );
}

/** Said once, after the paper was added, and read out through the focus: the button that was pressed is gone. */
function AddedNote() {
    const { t } = useI18n();
    const [added, setAdded] = useState(false);
    const place = useRef<HTMLDivElement>(null);
    useEffect(() => takeAddedWord(() => setAdded(true)), []);
    useEffect(() => {
        if (added) {
            place.current?.focus({ preventScroll: true });
        }
    }, [added]);

    return added ? (
        <div
            ref={place}
            tabIndex={-1}
            role="group"
            aria-label={t('vault_pages.item.added')}
            className="rounded-md outline-none focus-visible:outline-solid"
        >
            <Alert tone="success" title={t('vault_pages.item.added')} />
        </div>
    ) : null;
}

export default function VaultItem(props: VaultItemPageProps) {
    const { t } = useI18n();
    const { own, title, kind, occurredOn, pages } = props;
    const [gone, setGone] = useState(false);
    const isGone = () => setGone(true);

    if (gone) {
        return (
            <VaultFrame
                title={t('vault_pages.item.title')}
                documentTitle={t('vault_pages.item.title')}
                barName={props.barName}
                backUrl={props.backUrl}
            >
                <StateBlock
                    kind="error"
                    title={t('vault_pages.viewer.gone')}
                    message={t('vault_pages.viewer.gone_hint')}
                />
                <Button asChild className={`self-center ${wrapButton}`}>
                    <Link href={props.backUrl}>
                        {t('vault_pages.viewer.gone_open')}
                    </Link>
                </Button>
            </VaultFrame>
        );
    }

    return (
        <VaultFrame
            title={title}
            documentTitle={t('vault_pages.item.title')}
            barName={props.barName}
            intro={t('vault_pages.item.from', { name: props.personName })}
            backUrl={props.backUrl}
            problem={own?.problem}
        >
            <AddedNote />
            {own?.duplicateOf ? (
                <Alert
                    tone="info"
                    title={t('vault_pages.item.duplicate', {
                        title: own.duplicateOf.title,
                    })}
                >
                    <Link
                        href={own.duplicateOf.url}
                        className="inline-flex min-h-touch items-center text-label underline underline-offset-4"
                    >
                        {t('vault_pages.item.duplicate_open')}
                    </Link>
                </Alert>
            ) : null}
            {pages.length > 0 ? (
                <Viewer
                    title={title}
                    pages={pages}
                    linkMinutes={props.linkMinutes}
                    mayDownload={props.mayDownload}
                    onGone={isGone}
                />
            ) : (
                <StateBlock
                    kind="empty"
                    icon={ImageOff}
                    title={t('vault_pages.item.no_picture')}
                    message={t('vault_pages.item.no_picture_hint')}
                />
            )}
            <AccountCard title={t('vault_pages.item.details')}>
                <div className="flex items-center gap-3">
                    <PaperIcon kind={kind} />
                    {/* The heading of the page is cut after two lines; here the name is whole. */}
                    <p className="min-w-0 text-body-strong break-words text-text-primary">
                        {title}
                    </p>
                </div>
                {own?.hide.showAgainUrl ? (
                    <Badge tone="neutral" icon={EyeOff} className="self-start">
                        {t('accounts.sharing.hidden.from_all')}
                    </Badge>
                ) : null}
                <dl className="flex flex-col gap-3">
                    <Fact label={t('vault_pages.item.kind')}>
                        {t(`vault_pages.kind.${kind}`)}
                    </Fact>
                    <Fact label={t('vault_pages.item.date')}>
                        <DateText value={occurredOn} />
                    </Fact>
                    {own?.uploadedByName ? (
                        <Fact label={t('vault_pages.item.added_by')}>
                            {own.uploadedByName}
                        </Fact>
                    ) : null}
                </dl>
                {own ? <OwnSideActions paper={props} own={own} /> : null}
            </AccountCard>
            {props.values.length > 0 || own ? (
                <AccountCard title={t('vault_values.view.from_paper')}>
                    {props.values.length > 0 ? (
                        <ValuesOfPaper values={props.values} />
                    ) : null}
                    {own ? (
                        <Button
                            asChild
                            variant="secondary"
                            className={`self-start ${wrapButton}`}
                        >
                            <Link href={own.valuesUrl}>
                                {t('vault_pages.values.type_paper')}
                            </Link>
                        </Button>
                    ) : null}
                </AccountCard>
            ) : null}
            {own?.original ? (
                <AccountCard title={t('vault_pages.original.title')}>
                    <OriginalPdf
                        own={own}
                        linkMinutes={props.linkMinutes}
                        onGone={isGone}
                    />
                </AccountCard>
            ) : null}
        </VaultFrame>
    );
}
