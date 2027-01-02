// The props of the page of our services (AD-59, plan-WP-26 part 26g), as ShowSystem gives them.
import type { Paginated } from '@/kit/data/list-query';

/** `once`: one bad look, which is no alarm yet. `unknown`: nobody has looked lately. */
export type ServiceState = 'well' | 'once' | 'red' | 'unknown';

export type ServiceLine = {
    service: string;
    state: ServiceState;
    since: string | null;
    /** What the service answered, in English, for whoever looks after the server. */
    detail: string | null;
};

export type BackupLine = {
    part: string;
    state: ServiceState;
    since: string | null;
    lastGoodAt: string | null;
};

export type ToldPerson = {
    /** A name, or a phone number with its middle hidden. Null: the login is gone. */
    who: string | null;
    way: 'app' | 'mail' | 'sms';
    hasGone: boolean;
    times: number;
};

export type AlarmRow = {
    id: string;
    service: string;
    detail: string | null;
    startedAt: string;
    endedAt: string | null;
    toldAt: string | null;
    told: ToldPerson[];
    seenAt: string | null;
    seenBy: string | null;
    /** Only while nobody has seen it, and only for an admin. */
    seenUrl: string | null;
};

export type SystemPage = {
    services: ServiceLine[];
    /** Null: not for this reader. */
    backups: BackupLine[] | null;
    isWatching: boolean;
    watchedAt: string | null;
    repeatMinutes: number;
    /** Not over yet, the newest first. */
    open: AlarmRow[];
    /** The ones that are over. */
    rows: Paginated<AlarmRow>;
};
