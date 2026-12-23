// Questions that open one by one (plan-WP-10 decision 21, Figma WB-06): white cards, the first may be open.
import { Spans } from '@/kit/content/content-blocks';
import { Disclosure } from '@/kit/display/disclosure';
import type { SiteQuestion } from '@/types/site-pages';

export function QuestionList({
    questions,
    openFirst = false,
}: {
    /** `key` keeps an open question open while others are filtered away. */
    questions: readonly (SiteQuestion & { key?: string })[];
    openFirst?: boolean;
}) {
    return (
        <div className="flex flex-col gap-3">
            {questions.map((item, index) => (
                <Disclosure
                    key={item.key ?? index}
                    title={item.question}
                    defaultOpen={openFirst && index === 0}
                    className="rounded-lg border bg-surface-card px-4 py-1"
                >
                    <p>
                        <Spans spans={item.answer} />
                    </p>
                </Disclosure>
            ))}
        </div>
    );
}
