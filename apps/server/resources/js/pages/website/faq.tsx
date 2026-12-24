// WB-06, questions and answers (plan-WP-10 decision 21, lead decision G7): the topics of the CMS with their
// questions; the search and the topic chips look only through what is on the page. Nothing that is
// typed leaves the browser.
import { MessageCircleQuestion, SearchX } from 'lucide-react';
import { useDeferredValue, useId, useState } from 'react';
import { Button } from '@/kit/actions/button';
import { StateBlock } from '@/kit/feedback/state-block';
import { FilterChip } from '@/kit/forms/filter-chip';
import { TextInput } from '@/kit/forms/text-input';
import { useI18n } from '@/kit/i18n/i18n';
import { ContentPage } from '@/site/content-page';
import { QuestionList } from '@/site/question-list';
import { Band, PageHeader } from '@/site/section';
import type { SiteFaqPageProps, SiteQuestion } from '@/types/site-pages';

/** One form of the same Bangla or English words, so that a search finds them however they were typed. */
const plain = (text: string) =>
    text.normalize('NFKC').toLocaleLowerCase().replace(/\s+/g, ' ').trim();

function holds(item: SiteQuestion, words: string[]): boolean {
    const text = plain(
        [item.question, ...item.answer.map((span) => span.text)].join(' '),
    );

    return words.every((word) => text.includes(word));
}

export default function Faq({ site, seo, topics }: SiteFaqPageProps) {
    const { t } = useI18n();
    const searchId = useId();
    const [search, setSearch] = useState('');
    const [topic, setTopic] = useState<number | null>(null);
    const words = plain(useDeferredValue(search)).split(' ').filter(Boolean);
    const narrowed = words.length > 0 || topic !== null;

    const found = topics
        .map((group, place) => ({
            title: group.title,
            place,
            questions: group.questions
                .map((item, index) => ({ ...item, key: `${place}-${index}` }))
                .filter((item) => holds(item, words)),
        }))
        .filter(
            (group) =>
                group.questions.length > 0 &&
                (topic === null || topic === group.place),
        );
    const count = found.reduce((sum, group) => sum + group.questions.length, 0);
    const showAll = () => {
        setSearch('');
        setTopic(null);
    };

    return (
        <ContentPage site={site} seo={seo}>
            <Band className="flex flex-col gap-8 pt-12 max-md:gap-5 max-md:pt-6">
                <PageHeader title={t('site.faq.heading')} />
                {topics.length === 0 ? (
                    <StateBlock
                        kind="empty"
                        icon={MessageCircleQuestion}
                        title={t('site.faq.empty_title')}
                    />
                ) : (
                    <>
                        <search
                            aria-label={t('site.faq.search')}
                            className="flex flex-col gap-4"
                        >
                            <label htmlFor={searchId} className="sr-only">
                                {t('site.faq.search')}
                            </label>
                            <TextInput
                                id={searchId}
                                type="search"
                                value={search}
                                placeholder={t('site.faq.search')}
                                autoComplete="off"
                                onChange={(event) =>
                                    setSearch(event.target.value)
                                }
                                className="min-h-13 rounded-md text-body"
                            />
                            {topics.length > 1 ? (
                                <div
                                    role="group"
                                    aria-label={t('site.faq.topics_label')}
                                    className="flex flex-wrap gap-2"
                                >
                                    <FilterChip
                                        selected={topic === null}
                                        onSelectedChange={() => setTopic(null)}
                                        className="min-h-touch"
                                    >
                                        {t('site.faq.all')}
                                    </FilterChip>
                                    {topics.map((group, place) => (
                                        <FilterChip
                                            key={place}
                                            selected={topic === place}
                                            onSelectedChange={(selected) =>
                                                setTopic(
                                                    selected ? place : null,
                                                )
                                            }
                                            className="min-h-touch max-w-full text-left break-words"
                                        >
                                            {group.title}
                                        </FilterChip>
                                    ))}
                                </div>
                            ) : null}
                            {/* Always in the page, also while it says nothing: a region that comes together
                                with its words is not read out. Empty, it takes no room. */}
                            <div
                                role="status"
                                className="text-body text-text-secondary empty:-mt-4"
                            >
                                {narrowed && count > 0
                                    ? t('site.faq.found', { count })
                                    : null}
                                {count === 0 ? (
                                    <StateBlock
                                        kind="empty"
                                        icon={SearchX}
                                        title={t('site.faq.no_match_title')}
                                        message={t('site.faq.no_match_message')}
                                        action={
                                            <Button
                                                variant="secondary"
                                                onClick={showAll}
                                            >
                                                {t('site.faq.show_all')}
                                            </Button>
                                        }
                                    />
                                ) : null}
                            </div>
                        </search>
                        {found.map((group, order) => (
                            <section
                                key={group.place}
                                className="flex flex-col gap-4"
                            >
                                <h2 className="text-h2 break-words text-text-primary">
                                    {group.title}
                                </h2>
                                <QuestionList
                                    questions={group.questions}
                                    openFirst={order === 0 && !narrowed}
                                />
                            </section>
                        ))}
                    </>
                )}
            </Band>
        </ContentPage>
    );
}
