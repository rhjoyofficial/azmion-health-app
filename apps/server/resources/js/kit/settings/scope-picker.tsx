// ScopePicker (plan-WP-09 decision 6): who a change applies to. "Everyone", or one target of a
// scope type the definition allows, found by name through the scope-target URL of the props
// (GET ?q=, 2 to 50 characters; the server answers {data: [{id, label}]} and lists only real
// targets). Nothing is searched for fewer than 2 characters.
import { useEffect, useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { FormField } from '@/kit/forms/form-field';
import { Select } from '@/kit/forms/select';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { requestJson } from '@/kit/admin/request-json';
import type { ScopeType } from '@/types/admin-pages';

export type ScopeChoice = {
    scope: ScopeType;
    scopeId: string | null;
    label: string | null;
};

type Target = { id: string; label: string };

const SEARCH_DELAY_MS = 250;

export function ScopePicker({
    scopes,
    urls,
    value,
    onChange,
    error,
    disabled,
}: {
    scopes: ScopeType[];
    urls: Partial<Record<ScopeType, string>>;
    value: ScopeChoice;
    onChange: (choice: ScopeChoice) => void;
    error?: string;
    disabled?: boolean;
}) {
    const { t } = useI18n();
    const resultsId = useId();
    const [term, setTerm] = useState('');
    const [found, setFound] = useState<Target[] | null>(null);
    const [failed, setFailed] = useState(false);
    const url = value.scope === 'global' ? undefined : urls[value.scope];
    const offered = scopes.filter(
        (scope) => scope === 'global' || urls[scope] !== undefined,
    );

    useEffect(() => {
        const typed = term.trim();

        if (!url || typed.length < 2 || typed.length > 50) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            void requestJson<{ data: Target[] }>(
                `${url}?q=${encodeURIComponent(typed)}`,
                { method: 'GET', signal: controller.signal },
            ).then((result) => {
                if (controller.signal.aborted) {
                    return;
                }

                setFailed(!result.ok);
                setFound(result.ok ? result.data.data : []);
            });
        }, SEARCH_DELAY_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [term, url]);

    return (
        <div className="flex flex-col gap-3">
            <FormField
                label={t('admin_settings.editor.scope')}
                error={
                    value.scope !== 'global' && value.scopeId === null
                        ? error
                        : undefined
                }
                disabled={disabled}
            >
                {(control) => (
                    <Select
                        {...control}
                        value={value.scope}
                        disabled={disabled}
                        options={offered.map((scope) => ({
                            value: scope,
                            label: t(`admin_settings.scope.${scope}`),
                        }))}
                        onChange={(event) => {
                            setTerm('');
                            setFound(null);
                            onChange({
                                scope: event.target.value as ScopeType,
                                scopeId: null,
                                label: null,
                            });
                        }}
                    />
                )}
            </FormField>
            {url ? (
                <div className="flex flex-col gap-2">
                    <FormField
                        label={t('admin_settings.editor.find')}
                        hint={t('admin_settings.editor.find_hint')}
                        disabled={disabled}
                    >
                        {(control) => (
                            <TextInput
                                {...control}
                                type="search"
                                value={term}
                                maxLength={50}
                                disabled={disabled}
                                aria-controls={resultsId}
                                onChange={(event) =>
                                    setTerm(event.target.value)
                                }
                            />
                        )}
                    </FormField>
                    {value.scopeId !== null && value.label ? (
                        <p
                            role="status"
                            className="text-body-strong text-text-primary"
                        >
                            {t('admin_settings.editor.chosen', {
                                name: value.label,
                            })}
                        </p>
                    ) : null}
                    <div id={resultsId} aria-live="polite">
                        {failed ? (
                            <p className="text-small text-text-danger">
                                {t('admin_settings.editor.search_failed')}
                            </p>
                        ) : found !== null && found.length === 0 ? (
                            <p className="text-small text-text-secondary">
                                {t('admin_settings.editor.found_none')}
                            </p>
                        ) : found !== null ? (
                            <ul
                                aria-label={t('admin_settings.editor.results')}
                                className="flex flex-wrap gap-2"
                            >
                                {found.map((target) => (
                                    <li key={target.id}>
                                        <Button
                                            variant={
                                                target.id === value.scopeId
                                                    ? 'primary'
                                                    : 'secondary'
                                            }
                                            size="sm"
                                            aria-pressed={
                                                target.id === value.scopeId
                                            }
                                            disabled={disabled}
                                            onClick={() =>
                                                onChange({
                                                    scope: value.scope,
                                                    scopeId: target.id,
                                                    label: target.label,
                                                })
                                            }
                                        >
                                            {target.label}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                </div>
            ) : null}
        </div>
    );
}
