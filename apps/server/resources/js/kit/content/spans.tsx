// A run of text with its marks, as React text nodes (content-blocks.tsx says why). A file of its own: the questions of the home
// page need it, and no block.
import type { ReactNode } from 'react';
import type { CmsSpan } from '@/types/admin-pages';
import { safeHref } from './safe-href';

function Span({ span }: { span: CmsSpan }) {
    let node: ReactNode = span.text;
    const href = safeHref(span.href);

    if (span.marks?.includes('italic')) {
        node = <em>{node}</em>;
    }

    if (span.marks?.includes('bold')) {
        node = <strong>{node}</strong>;
    }

    if (href) {
        node = (
            <a
                href={href}
                className="text-text-link underline underline-offset-4"
            >
                {node}
            </a>
        );
    }

    return node;
}

/** A run of text with its marks, for example the answer of a question. */
export function Spans({ spans }: { spans: readonly CmsSpan[] }) {
    return spans.map((span, index) => <Span key={index} span={span} />);
}
