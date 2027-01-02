// The lines of a talk with the helper. What is not from the person is said by a program: that stands beside every one of them.
import { Link } from '@inertiajs/react';
import { wrapButton } from '@/kit/accounts/account-page';
import { Button } from '@/kit/actions/button';
import { DateText } from '@/kit/display/text';
import { useI18n } from '@/kit/i18n/i18n';
import { cn } from '@/lib/utils';
import type { HelperLine } from '@/types/helper-pages';

export function HelperLines({
    lines,
    doctorsUrl,
}: {
    lines: HelperLine[];
    doctorsUrl: string;
}) {
    const { t } = useI18n();

    return (
        <ul
            aria-label={t('helper_page.lines')}
            className="flex min-w-0 flex-col gap-3"
        >
            {lines.map((line) => (
                <Line key={line.id} line={line} doctorsUrl={doctorsUrl} />
            ))}
        </ul>
    );
}

function Line({ line, doctorsUrl }: { line: HelperLine; doctorsUrl: string }) {
    const { t, locale } = useI18n();
    const { topic, doctorKind } = line;
    const heading =
        topic === null
            ? line.content
            : locale === 'bn'
              ? topic.titleBn
              : topic.titleEn;

    return (
        <li
            className={cn(
                'flex max-w-[92%] min-w-0 flex-col gap-2 rounded-md px-3 py-2',
                line.isMe
                    ? 'self-end bg-surface-primary-subtle'
                    : 'self-start bg-surface-sunken',
            )}
        >
            <span className="flex flex-wrap items-baseline gap-x-2 text-caption-regular text-text-secondary">
                <span>
                    {t(line.isMe ? 'helper_page.you' : 'helper_page.ai')}
                </span>
                <DateText value={line.sentAt} mode="moment" />
            </span>
            {heading === null ? null : (
                <span className="text-body-strong wrap-anywhere text-text-primary">
                    {heading}
                </span>
            )}
            <span className="text-body wrap-anywhere whitespace-pre-line text-text-primary">
                {line.text}
            </span>
            {doctorKind === null ? null : (
                <Button asChild variant="secondary" className={wrapButton}>
                    <Link
                        href={doctorsUrl}
                        // The kind of doctor somebody looks for never stands in an address.
                        headers={{
                            'X-Dorodi-Filter': encodeURIComponent(
                                `speciality=${doctorKind.slug}`,
                            ),
                        }}
                    >
                        {t('helper_page.see_kind', {
                            kind:
                                locale === 'bn'
                                    ? doctorKind.nameBn
                                    : doctorKind.nameEn,
                        })}
                    </Link>
                </Button>
            )}
        </li>
    );
}
