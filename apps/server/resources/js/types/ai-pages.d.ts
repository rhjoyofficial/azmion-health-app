// The props contract of the page "AI" of the office (AD-31, plan-WP-20). Staff only. Numbers, switches and states: no patient, no
// doctor and no word anybody said or wrote may ever be added here.

/** The work of one switch in one month. */
export type AiUsageRow = {
    capability: string;
    jobs: number;
    failed: number;
    /** Whole taka, rounded up. */
    costTaka: number;
};

/** The money of today against the limit of a day. */
export type AiBudgetRow = {
    capability: string;
    spentTaka: number;
    budgetTaka: number;
    isReached: boolean;
};

export type AiState = {
    /** The service answers us with its own signature. */
    isThere: boolean;
    /** Its answers are made up. */
    isPractice: boolean;
    /** False: every task ends without an answer, by our own rules. */
    mayAnswer: boolean;
    /** Capabilities that rest for a moment after several faults. */
    stopped: string[];
    today: AiBudgetRow[];
    lastTest: { status: string; at: string | null } | null;
};

export type AiSwitch = {
    key: string;
    label: string;
    /** Null: not a switch but a value; it is read on its own page. */
    isOn: boolean | null;
    /** Its page under Settings; null for who may not change it. */
    url: string | null;
};

/** admin/ai/index. */
export type AdminAiPage = {
    /** YYYY-MM. */
    month: string;
    previousUrl: string;
    /** Null in the month of today. */
    nextUrl: string | null;
    /** Null without `ai.usage.read`. */
    usage: AiUsageRow[] | null;
    /** Null without `ai.switches.change`: finance sees the cost alone. */
    state: AiState | null;
    switches: AiSwitch[] | null;
    /** What doctors changed; null without `ai.draft_diffs.read`. */
    changesUrl: string | null;
    /** Null for who may not send a test. */
    testUrl: string | null;
};

/** What one doctor made of one kind of draft in a month. */
export type AiChangesRow = {
    doctorName: string;
    kind: 'soap' | 'prescription' | 'care_plan';
    drafts: number;
    kept: number;
    edited: number;
    removed: number;
    /** What the doctor wrote besides. */
    added: number;
};

/** admin/ai/changes: numbers only. */
export type AdminAiChangesPage = {
    month: string;
    previousUrl: string;
    nextUrl: string | null;
    rows: AiChangesRow[];
    /** The next doctors. */
    moreUrl: string | null;
};

/** admin/ai/consult: it asks for a reason and holds nothing of the consult. */
export type AdminAiConsultPage = {
    openUrl: string;
    reasonMinChars: number;
    /** The open case the lead came from; without one there are the drafts alone. */
    case: { kind: string; id: string } | null;
};
