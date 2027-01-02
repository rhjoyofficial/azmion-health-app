// Around every page (KitRoot): a part of it that breaks while it is shown would leave all of it white. Here stand kind words and a
// way on instead, and the server hears the kind of the error and the page, never its words: they may hold something of a person.
// Small and without icons, because the first page of every visitor carries it.
import { Component } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/kit/actions/button';
import { useI18n } from '@/kit/i18n/i18n';

type Props = {
    children: ReactNode;
    /** Default: reload the browser page. */
    onReload?: () => void;
};

export class PageGuard extends Component<Props, { broken: boolean }> {
    state = { broken: false };

    static getDerivedStateFromError() {
        return { broken: true };
    }

    componentDidCatch(error: unknown) {
        tell(error);
    }

    componentDidUpdate(before: Props) {
        // Inertia hands over the next page: it gets its own chance.
        if (this.state.broken && before.children !== this.props.children) {
            this.setState({ broken: false });
        }
    }

    render() {
        return this.state.broken ? (
            <BrokenPage
                onReload={
                    this.props.onReload ?? (() => window.location.reload())
                }
            />
        ) : (
            this.props.children
        );
    }
}

/** PolicyReportController. Not heard is no second problem: the page has said already what it can. */
function tell(error: unknown) {
    void fetch('/policy-reports', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            'page-error': {
                'document-uri': window.location.href,
                name: error instanceof Error ? error.name : 'Error',
            },
        }),
        keepalive: true,
    }).catch(() => undefined);
}

function BrokenPage({ onReload }: { onReload: () => void }) {
    const { t } = useI18n();

    return (
        <main
            id="main"
            className="min-h-svh bg-surface-page px-4 py-10 text-text-primary"
        >
            <div
                role="alert"
                className="mx-auto flex max-w-xl flex-col items-center gap-3 text-center"
            >
                <h1 className="text-h2">
                    {t('feedback.error_page.500.title')}
                </h1>
                <p className="text-body text-text-secondary">
                    {t('feedback.error_page.500.message')}
                </p>
                <Button onClick={onReload}>
                    {t('feedback.error_page.reload')}
                </Button>
            </div>
        </main>
    );
}
