// AD-61 message log (plan-WP-07 decision 8, R22): on a developer PC in sample mode the sign-in
// codes are written here instead of being sent; any other server has no such page (404). The last
// messages, newest first, with a search by exact phone number. Dhaka time (BR-12).
import { Head, router } from '@inertiajs/react';
import { MessageSquareText } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/kit/actions/button';
import { Badge } from '@/kit/display/badge';
import { Alert } from '@/kit/feedback/alert';
import { StateBlock } from '@/kit/feedback/state-block';
import { FormField } from '@/kit/forms/form-field';
import { TextInput } from '@/kit/forms/text-input';
import { useFormat } from '@/kit/i18n/hooks';
import { useI18n } from '@/kit/i18n/i18n';
import { SkipLink } from '@/kit/navigation/bars';
import { BrandLogo } from '@/kit/navigation/brand-logo';
import type { MessageLogPageProps } from '@/types/auth-pages';

export default function MessageLog({
    rows,
    phoneFilter,
    actions,
}: MessageLogPageProps) {
    const { t } = useI18n();
    const format = useFormat();
    const [phone, setPhone] = useState(phoneFilter ?? '');

    const search = (value: string) => {
        router.get(
            actions.search,
            value.trim() === '' ? {} : { filter: { phone: value.trim() } },
            { preserveScroll: true, preserveState: true },
        );
    };

    return (
        <div className="flex min-h-svh flex-col bg-surface-page">
            <Head title={t('auth.messages.title')} />
            <SkipLink />
            <header className="border-b border-border-default bg-surface-card">
                <div className="mx-auto flex max-w-6xl items-center gap-3 px-4 py-3">
                    <BrandLogo size="sm" />
                    <Badge tone="sample">{t('auth.messages.dev_only')}</Badge>
                </div>
            </header>
            <main
                id="main"
                tabIndex={-1}
                className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 p-6 outline-none max-md:p-4"
            >
                <h1 className="text-h1 text-text-primary">
                    {t('auth.messages.title')}
                </h1>
                <Alert tone="warning" title={t('auth.messages.warning_title')}>
                    {t('auth.messages.warning_body')}
                </Alert>
                <form
                    role="search"
                    aria-label={t('auth.messages.search_label')}
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        search(phone);
                    }}
                >
                    <FormField
                        id="filter-phone"
                        label={t('auth.messages.phone')}
                        hint={t('auth.messages.phone_hint')}
                        className="min-w-60 flex-1"
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                type="search"
                                inputMode="tel"
                                value={phone}
                                onChange={(event) =>
                                    setPhone(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    <Button type="submit">{t('auth.messages.search')}</Button>
                    {phoneFilter ? (
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setPhone('');
                                search('');
                            }}
                        >
                            {t('common.actions.clear')}
                        </Button>
                    ) : null}
                </form>
                {rows.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={MessageSquareText}
                        title={t('auth.messages.empty_title')}
                        message={
                            phoneFilter
                                ? t('auth.messages.empty_filtered')
                                : t('auth.messages.empty_body')
                        }
                    />
                ) : (
                    <div
                        role="region"
                        aria-label={t('auth.messages.caption')}
                        // oxlint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- a wide table scrolls sideways at 360 px; the keyboard must reach the scroll (WCAG 2.1.1)
                        tabIndex={0}
                        className="overflow-x-auto rounded-lg border border-border-default bg-surface-card"
                    >
                        <table className="w-full min-w-[40rem] text-left">
                            <caption className="sr-only">
                                {t('auth.messages.caption')}
                            </caption>
                            <thead className="bg-surface-sunken text-label text-text-primary">
                                <tr>
                                    <th scope="col" className="px-4 py-3">
                                        {t('auth.messages.col_time')}
                                    </th>
                                    <th scope="col" className="px-4 py-3">
                                        {t('auth.messages.col_to')}
                                    </th>
                                    <th scope="col" className="px-4 py-3">
                                        {t('auth.messages.col_purpose')}
                                    </th>
                                    <th scope="col" className="px-4 py-3">
                                        {t('auth.messages.col_message')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="text-body text-text-primary">
                                {rows.map((row) => (
                                    <tr
                                        key={row.id}
                                        className="border-t border-border-default align-top"
                                    >
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            <time dateTime={row.sentAt}>
                                                {format.dateTime(row.sentAt)}
                                            </time>
                                        </td>
                                        <td className="px-4 py-3">
                                            <bdi className="block">
                                                {row.toMasked}
                                            </bdi>
                                            <span className="mt-1 block">
                                                <Badge tone="neutral">
                                                    {row.channel === 'sms'
                                                        ? t('auth.messages.sms')
                                                        : t(
                                                              'auth.messages.email',
                                                          )}
                                                </Badge>
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-mono">
                                            {row.purpose}
                                        </td>
                                        <td className="px-4 py-3 break-words">
                                            {row.body}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </main>
        </div>
    );
}
