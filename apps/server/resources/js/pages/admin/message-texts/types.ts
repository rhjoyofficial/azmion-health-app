// The props of AD-37, the texts of our messages (plan-WP-15 decision 19), as ReadText and ListTexts give them.
import type { Paginated } from '@/kit/data/list-query';

export type MessageLanguage = 'bn' | 'en';

export type MessageTextRow = {
    /** The published Bangla version; its page shows both languages. */
    id: string;
    key: string;
    name: string;
    area: string;
    channel: 'in_app' | 'push' | 'sms' | 'email';
    words: { bn: string; en: string };
    /** How many SMS it is; null: no SMS. */
    parts: { bn: number | null; en: number | null };
    /** The languages with a draft that differs from what is sent. */
    waiting: MessageLanguage[];
};

export type MessageTextsPage = {
    rows: Paginated<MessageTextRow>;
    /** The first word of the keys. */
    areaKeys: string[];
};

export type MessageTextWords = {
    id: string;
    number: number;
    title: string | null;
    body: string;
    preview: { title: string | null; body: string };
    parts: number | null;
    /** Whoever publishes it says yes to this number of parts; null: nobody is asked. */
    costs: number | null;
    at: string;
    /** Who wrote it; null: one of our own first texts, empty: a login without a name. */
    by: string | null;
};

export type MessageTextOld = MessageTextWords & { restoreUrl: string | null };

export type MessageTextSide = {
    /** Goes with every write: what is sent now and the draft, as they stood on this page. */
    version: string;
    live: MessageTextWords;
    draft: MessageTextWords | null;
    /** Newest first. */
    old: MessageTextOld[];
    /** The values it may name. */
    values: string[];
    /** Those that its title may name too; empty for an SMS, which has none. */
    titleValues: string[];
    /** Those that may not be taken out. */
    mustKeep: string[];
    saveUrl: string;
    /** Null for who may not publish, and when there is no draft. */
    publishUrl: string | null;
};

export type MessageTextPage = {
    textKey: string;
    name: string;
    area: string;
    channel: MessageTextRow['channel'];
    pot: string | null;
    /** An SMS longer than this is refused. */
    mostParts: number;
    mayPublish: boolean;
    texts: { bn: MessageTextSide; en: MessageTextSide };
    backUrl: string;
};
