// The props of the health video pages as the server sends them (plan-WP-23, 23a), one good example of every page: for the tests of
// the pages, and to read what the contracts in types/console-videos.d.ts and types/admin-videos.d.ts mean. All people are samples.
import type {
    LibraryRow,
    LibraryVideoPageProps,
    ReviewQueueRow,
    VideoLibraryPageProps,
    VideoReviewPageProps,
    VideoToReview,
    VideoTopicsPageProps,
} from '@/types/admin-videos';
import type {
    FilmLimits,
    FilmStatus,
    FilmUploadState,
    FilmUploadUrls,
    MyVideoPageProps,
    MyVideoRow,
    MyVideosPageProps,
    NewVideoForm,
    VideoPreview,
    VideoTopicChoice,
} from '@/types/console-videos';

const VIDEO = '0194b3a0-0000-7000-8000-000000000001';

export const DIABETES: VideoTopicChoice = {
    id: '0194b3a0-0000-7000-8000-0000000000d1',
    name: { bn: 'ডায়াবেটিস', en: 'Diabetes' },
};

export const PRESSURE: VideoTopicChoice = {
    id: '0194b3a0-0000-7000-8000-0000000000d2',
    name: { bn: 'রক্তচাপ', en: 'Blood pressure' },
};

export const limits: FilmLimits = {
    maxMb: 2000,
    maxMinutes: 15,
    uploadHours: 48,
};

export function uploadUrls(
    surface: 'console' | 'admin' = 'console',
): FilmUploadUrls {
    const base = `/${surface}/videos/${VIDEO}/upload`;

    return {
        open: base,
        state: base,
        piece: `${base}/{number}`,
        complete: `${base}/complete`,
    };
}

/** 20 MB in three pieces, the second one is still missing. */
export const uploadState: FilmUploadState = {
    sizeBytes: 20_000_000,
    pieceBytes: 8_388_608,
    pieces: 3,
    expiresAt: '2027-01-17T06:00:00Z',
    arrived: [
        { number: 1, sizeBytes: 8_388_608, sha256: 'a'.repeat(64) },
        { number: 3, sizeBytes: 3_222_784, sha256: 'c'.repeat(64) },
    ],
};

/** A film in one of its states, with what that state brings. */
export function film(state: FilmStatus['state'] = 'there'): FilmStatus {
    return {
        state,
        // A film that is gone keeps its length.
        seconds: state === 'there' || state === 'gone' ? 184 : null,
        placeInQueue: state === 'waiting' ? 2 : null,
        isSlow: false,
        failedBecause:
            state === 'failed'
                ? 'The film is damaged. Play it on your phone first, then send it again.'
                : null,
        waitsForStaff: false,
        goneBecause:
            state === 'gone'
                ? 'The film was removed, because a person is shown who may not be shown.'
                : null,
        uploaded:
            state === 'uploading'
                ? {
                      bytes: 11_611_392,
                      ofBytes: 20_000_000,
                      until: '2027-01-17T06:00:00Z',
                      isOwn: true,
                  }
                : null,
    };
}

export function preview(
    surface: 'console' | 'admin' = 'console',
): VideoPreview {
    return {
        play: `/${surface}/videos/${VIDEO}/play`,
        coverUrl: `/${surface}/media/video-covers/${VIDEO}/480`,
        captionsUrl: `/${surface}/media/video-captions/${VIDEO}`,
        bytes: { standard: 58_000_000, lowData: 6_900_000 },
    };
}

export function newVideo(
    surface: 'console' | 'admin' = 'console',
): NewVideoForm {
    return {
        url: `/${surface}/videos`,
        topics: [DIABETES, PRESSURE],
        limits,
    };
}

export function myVideoRow(over: Partial<MyVideoRow> = {}): MyVideoRow {
    return {
        title: 'Sample: how to measure your blood pressure at home',
        href: `/console/videos/${VIDEO}`,
        state: 'published',
        topic: PRESSURE.name,
        language: 'bn',
        seconds: 184,
        coverUrl: `/console/media/video-covers/${VIDEO}/480`,
        changedAt: '2027-01-14T10:30:00Z',
        publishedAt: '2027-01-14T10:30:00Z',
        views: 412,
        ...over,
    };
}

const oneList = <T>(data: T[]) => ({
    data,
    meta: { limit: 20, has_more: false, next_cursor: null },
    links: { next: null },
});

export function myVideos(
    over: Partial<MyVideosPageProps> = {},
): MyVideosPageProps {
    return {
        videos: oneList([
            myVideoRow({
                title: 'Sample: food for people with diabetes',
                state: 'draft',
                topic: DIABETES.name,
                seconds: null,
                coverUrl: null,
                publishedAt: null,
                views: null,
            }),
            myVideoRow(),
        ]),
        filters: { state: null },
        isSuspended: false,
        create: newVideo(),
        unfinished: { now: 1, max: 3 },
        ...over,
    };
}

/** A video that is ready to be sent. */
export function myVideo(
    over: Partial<MyVideoPageProps> = {},
): MyVideoPageProps {
    const base = `/console/videos/${VIDEO}`;

    return {
        state: 'ready',
        version: `W/"${'1'.repeat(32)}"`,
        text: {
            title: 'Sample: how to measure your blood pressure at home',
            description: 'Sit quietly for five minutes first.',
            topicId: PRESSURE.id,
            language: 'bn',
            hasSpeech: true,
        },
        topics: [DIABETES, PRESSURE],
        film: film(),
        limits,
        preview: { ...preview(), captionsUrl: null },
        officeSaid: null,
        website: { isAllowed: true, isPublicNow: false, needsCaptions: true },
        sentBack: null,
        takenOff: null,
        personShown: null,
        submittedAt: null,
        publishedAt: null,
        views: null,
        isHiddenWithDoctor: false,
        submit: {
            url: `${base}/submit`,
            wordingVersion: '2026-12-3',
            promises: [
                {
                    key: 'rights',
                    text: 'The film and its music are mine, or I may use them.',
                },
                {
                    key: 'people',
                    text: 'No patient is seen, heard or named in it. Everybody else who is seen or heard has agreed.',
                },
                {
                    key: 'general',
                    text: 'It is general health information, not advice for one person.',
                },
            ],
            needsApproval: true,
        },
        actions: {
            save: base,
            upload: null,
            anotherFilm: `${base}/another-film`,
            cover: `${base}/cover`,
            captions: `${base}/captions`,
            filmCover: null,
            removeCaptions: null,
            website: `${base}/public-allowed`,
            takeBack: null,
            withdraw: null,
            remove: base,
            back: '/console/videos',
        },
        ...over,
    };
}

/** Staff said that a person is shown who may not be shown: the page stays, the film is gone, and nothing brings it back. */
export function myVideoMarked(
    over: Partial<MyVideoPageProps> = {},
): MyVideoPageProps {
    return myVideo({
        state: 'rejected',
        topics: [],
        film: film('gone'),
        preview: null,
        officeSaid: null,
        website: { isAllowed: false, isPublicNow: false, needsCaptions: false },
        personShown: {
            reason: 'A person in the background can be recognised.',
            at: '2027-01-14T10:30:00Z',
        },
        submittedAt: '2027-01-13T04:00:00Z',
        submit: null,
        actions: {
            save: null,
            upload: null,
            anotherFilm: null,
            cover: null,
            captions: null,
            filmCover: null,
            removeCaptions: null,
            website: null,
            takeBack: null,
            withdraw: null,
            remove: null,
            back: '/console/videos',
        },
        ...over,
    });
}

export function libraryRow(over: Partial<LibraryRow> = {}): LibraryRow {
    return {
        title: 'Sample: how to measure your blood pressure at home',
        href: `/admin/videos/${VIDEO}`,
        state: 'published',
        publisher: {
            kind: 'doctor',
            title: 'Dr.',
            name: 'Sample Rahman',
            bmdcNumber: 'SAMPLE-0001',
            isListed: true,
        },
        topic: PRESSURE.name,
        language: 'bn',
        seconds: 184,
        coverUrl: `/admin/media/video-covers/${VIDEO}/480`,
        createdAt: '2027-01-12T10:30:00Z',
        publishedAt: '2027-01-14T10:30:00Z',
        views: 412,
        isPublic: false,
        stuck: null,
        waitsForStaff: false,
        ...over,
    };
}

/** A doctor's video that was not sent: staff see that it is there and no more (plan-WP-23 decision 32). */
export function libraryRowNotSent(over: Partial<LibraryRow> = {}): LibraryRow {
    return libraryRow({
        title: null,
        state: 'ready',
        topic: null,
        language: null,
        coverUrl: null,
        publishedAt: null,
        views: null,
        ...over,
    });
}

/** As the medical lead sees it. A content editor gets `review: null`, whoever only reads gets `create` and `topicsHref` null too. */
export function videoLibrary(
    over: Partial<VideoLibraryPageProps> = {},
): VideoLibraryPageProps {
    return {
        videos: oneList([
            libraryRow({
                title: 'Sample: washing hands',
                state: 'processing',
                publisher: { kind: 'company' },
                seconds: null,
                coverUrl: null,
                publishedAt: null,
                views: null,
                stuck: { minutes: 95, attempt: 2 },
            }),
            libraryRowNotSent(),
            libraryRow(),
        ]),
        filters: { state: null, publisher: null, topic: null },
        topics: [
            { ...DIABETES, isActive: true },
            { ...PRESSURE, isActive: false },
        ],
        create: newVideo('admin'),
        unfinished: { now: 1, max: 3 },
        review: {
            href: '/admin/videos/review',
            waiting: 3,
            oldestAt: '2027-01-13T04:00:00Z',
        },
        topicsHref: '/admin/videos/topics',
        ...over,
    };
}

/** A company video that can be seen. */
export function libraryVideo(
    over: Partial<LibraryVideoPageProps> = {},
): LibraryVideoPageProps {
    const base = `/admin/videos/${VIDEO}`;

    return {
        state: 'published',
        version: `W/"${'2'.repeat(32)}"`,
        publisher: { kind: 'company' },
        text: {
            title: 'Sample: washing hands',
            description: null,
            topicId: DIABETES.id,
            language: 'bn',
            hasSpeech: false,
        },
        topics: [DIABETES, PRESSURE],
        film: film(),
        failedBecauseForStaff: null,
        stuck: null,
        limits,
        preview: { ...preview('admin'), captionsUrl: null },
        isPublic: true,
        websiteLacks: [],
        submittedAt: null,
        publishedAt: '2027-01-14T10:30:00Z',
        views: 88,
        takenOff: null,
        personShown: null,
        sameFilm: [],
        sameFilmTakenOffAt: null,
        rounds: null,
        actions: {
            back: '/admin/videos',
            history: `${base}/history`,
            review: null,
            save: base,
            upload: null,
            promises: null,
            anotherFilm: null,
            cover: `${base}/cover`,
            captions: `${base}/captions`,
            filmCover: null,
            removeCaptions: null,
            website: null,
            tryAgain: null,
            giveUp: null,
            unpublish: `${base}/unpublish`,
            markPersonShown: null,
            publishAgain: null,
            remove: null,
        },
        ...over,
    };
}

/** A doctor's video whose film was refused, as the medical lead sees it: whose it is and what went wrong, not what is in it. */
export function libraryVideoNotSent(
    over: Partial<LibraryVideoPageProps> = {},
): LibraryVideoPageProps {
    const base = `/admin/videos/${VIDEO}`;

    return libraryVideo({
        state: 'failed',
        publisher: libraryRow().publisher,
        text: null,
        topics: [],
        film: film('failed'),
        failedBecauseForStaff: 'The film is damaged.',
        preview: null,
        isPublic: false,
        websiteLacks: [],
        publishedAt: null,
        views: null,
        rounds: [],
        actions: {
            back: '/admin/videos',
            history: null,
            review: null,
            save: null,
            upload: null,
            promises: null,
            anotherFilm: null,
            cover: null,
            captions: null,
            filmCover: null,
            removeCaptions: null,
            website: null,
            tryAgain: `${base}/run/try-again`,
            giveUp: null,
            unpublish: null,
            markPersonShown: null,
            publishAgain: null,
            remove: null,
        },
        ...over,
    });
}

const noActions: LibraryVideoPageProps['actions'] = {
    back: '/admin/videos',
    history: null,
    review: null,
    save: null,
    upload: null,
    promises: null,
    anotherFilm: null,
    cover: null,
    captions: null,
    filmCover: null,
    removeCaptions: null,
    website: null,
    tryAgain: null,
    giveUp: null,
    unpublish: null,
    markPersonShown: null,
    publishAgain: null,
    remove: null,
};

/** A doctor's video that was taken off, as a content editor sees it: what it is about, but no picture, no reason and no history. */
export function libraryVideoForEditor(
    over: Partial<LibraryVideoPageProps> = {},
): LibraryVideoPageProps {
    return libraryVideo({
        state: 'unpublished',
        publisher: libraryRow().publisher,
        text: {
            title: 'Sample: how to measure your blood pressure at home',
            description: 'Sit quietly for five minutes first.',
            topicId: PRESSURE.id,
            language: 'bn',
            hasSpeech: true,
        },
        topics: [],
        preview: null,
        isPublic: false,
        websiteLacks: [],
        submittedAt: '2027-01-13T04:00:00Z',
        takenOff: {
            by: 'Sample Staff',
            reason: null,
            at: '2027-01-15T04:00:00Z',
        },
        rounds: null,
        actions: noActions,
        ...over,
    });
}

/** The same video for a medical lead who is its doctor: no name of a colleague, and no history. */
export function libraryVideoOwn(
    over: Partial<LibraryVideoPageProps> = {},
): LibraryVideoPageProps {
    return libraryVideoForEditor({
        preview: { ...preview('admin'), captionsUrl: null },
        takenOff: {
            by: null,
            reason: 'The number for high blood pressure was wrong.',
            at: '2027-01-15T04:00:00Z',
        },
        rounds: [
            {
                decision: 'approved',
                by: null,
                at: '2027-01-14T09:00:00Z',
                isSameFilm: false,
                note: null,
            },
        ],
        actions: {
            ...noActions,
            markPersonShown: `/admin/videos/${VIDEO}/person-shown`,
        },
        ...over,
    });
}

/** The same video with the mark, as a medical lead sees it. */
export function libraryVideoMarked(
    over: Partial<LibraryVideoPageProps> = {},
): LibraryVideoPageProps {
    return libraryVideoForEditor({
        state: 'rejected',
        film: film('gone'),
        takenOff: null,
        personShown: {
            reason: 'A person in the background can be recognised.',
            at: '2027-01-14T10:30:00Z',
            stillLive: [],
        },
        rounds: [],
        actions: { ...noActions, history: `/admin/videos/${VIDEO}/history` },
        ...over,
    });
}

export function queueRow(over: Partial<ReviewQueueRow> = {}): ReviewQueueRow {
    return {
        title: 'Sample: how to measure your blood pressure at home',
        href: `/admin/videos/review?video=${VIDEO}`,
        doctor: { title: 'Dr.', name: 'Sample Rahman' },
        topic: PRESSURE.name,
        language: 'bn',
        seconds: 184,
        submittedAt: '2027-01-13T04:00:00Z',
        isAgain: false,
        ...over,
    };
}

/** A video that staff took off once: the reviewer reads who and why. */
export function videoToReview(
    over: Partial<VideoToReview> = {},
): VideoToReview {
    return {
        version: `W/"${'3'.repeat(32)}"`,
        title: 'Sample: how to measure your blood pressure at home',
        description: 'Sit quietly for five minutes first.',
        topic: PRESSURE.name,
        language: 'bn',
        seconds: 184,
        doctor: {
            title: 'Dr.',
            name: 'Sample Rahman',
            bmdcNumber: 'SAMPLE-0001',
            photoSmallUrl: null,
            registeredUntil: '2028-06-30',
            isListed: true,
        },
        preview: { ...preview('admin'), captionsUrl: null },
        submittedAt: '2027-01-13T04:00:00Z',
        promisedAt: '2027-01-13T04:00:00Z',
        website: { isAllowed: true, lacksCaptions: true },
        takenOffBefore: {
            by: 'Sample Staff',
            reason: 'The number for high blood pressure was wrong.',
            at: '2027-01-10T09:00:00Z',
        },
        sameFilmTakenOffAt: null,
        isKnownFilm: false,
        isClosedFilm: false,
        stillLive: [],
        rounds: [
            {
                decision: 'approved',
                by: 'Sample Lead',
                at: '2027-01-08T09:00:00Z',
                isSameFilm: false,
                note: null,
            },
        ],
        checks: [
            { key: 'watched', text: 'I watched the video to the end.' },
            { key: 'advice', text: 'It gives no wrong or dangerous advice.' },
            { key: 'cure', text: 'It promises no cure.' },
            { key: 'advertising', text: 'It holds no advertising.' },
            {
                key: 'people',
                text: 'No patient is seen, heard or named. Nobody else is shown without having agreed.',
            },
            {
                key: 'language_topic',
                text: 'The language and the topic fit the video.',
            },
        ],
        answer: `/admin/videos/${VIDEO}/review`,
        page: `/admin/videos/${VIDEO}`,
        ...over,
    };
}

export function videoReview(
    over: Partial<VideoReviewPageProps> = {},
): VideoReviewPageProps {
    return {
        queue: oneList([
            queueRow({ isAgain: true }),
            queueRow({ title: 'Sample: food for people with diabetes' }),
        ]),
        open: videoToReview(),
        ...over,
    };
}

export function videoTopics(
    over: Partial<VideoTopicsPageProps> = {},
): VideoTopicsPageProps {
    return {
        topics: [
            {
                key: 'sample_diabetes',
                name: DIABETES.name,
                sort: 1,
                isActive: true,
                videos: 4,
                version: `W/"${'4'.repeat(32)}"`,
                save: `/admin/videos/topics/${DIABETES.id}`,
            },
            {
                key: 'sample_blood_pressure',
                name: PRESSURE.name,
                sort: 2,
                isActive: false,
                videos: 1,
                version: `W/"${'5'.repeat(32)}"`,
                save: `/admin/videos/topics/${PRESSURE.id}`,
            },
        ],
        actions: { create: '/admin/videos/topics', back: '/admin/videos' },
        ...over,
    };
}
