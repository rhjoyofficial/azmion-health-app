// The two files of a video that are chosen by hand (plan-WP-23 decisions 10 and 24): the cover and the subtitles.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { CoverField, SubtitleField } from './subtitle-field';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
const word = (key: string, values = {}) => w('en', key, values);
const save = (what: 'cover' | 'subtitles') =>
    screen.getByRole('button', {
        name: word(`videos_common.form.${what}_save`),
    });
const input = (what: 'cover' | 'subtitles') =>
    screen.getByLabelText(word(`videos_common.form.${what}`), {
        selector: 'input',
    });
const vtt = (size = 10, name = 'speech.vtt') =>
    new File(['x'.repeat(size)], name, { type: 'text/vtt' });

beforeEach(() => vi.clearAllMocks());

it('says which files they take, axe clean', async () => {
    const { container } = renderKit(
        <>
            <CoverField url="/cover" version="v1" />
            <SubtitleField url="/captions" version="v1" isThere={false} />
        </>,
    );

    expect(input('cover')).toHaveAttribute('accept', 'image/jpeg,image/png');
    expect(input('subtitles')).toHaveAttribute('accept', '.vtt,text/vtt');
    expect(
        screen.getByText(word('videos_common.form.subtitles_none')),
    ).toBeInTheDocument();
    await expectNoAxeViolations(container);
});

it('sends the subtitles with the version, once', async () => {
    renderKit(<SubtitleField url="/captions" version="v1" isThere />);
    const file = vtt();
    await userEvent.upload(input('subtitles'), file);
    await userEvent.dblClick(save('subtitles'));

    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        '/captions',
        { captions: file, version: 'v1' },
    ]);
});

it('sends the cover', async () => {
    renderKit(<CoverField url="/cover" version="v1" />);
    const file = new File(['x'], 'cover.png', { type: 'image/png' });
    await userEvent.upload(input('cover'), file);
    await userEvent.click(save('cover'));

    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        '/cover',
        { cover: file, version: 'v1' },
    ]);
});

describe('nothing goes on its way', () => {
    it('without a file', async () => {
        renderKit(<SubtitleField url="/captions" version="v1" isThere />);
        await userEvent.click(save('subtitles'));

        expect(post).not.toHaveBeenCalled();
        expect(input('subtitles')).toHaveAccessibleDescription(
            /Choose a subtitle file first/,
        );
    });

    it('with a subtitle file over 512 KB', async () => {
        renderKit(<SubtitleField url="/captions" version="v1" isThere />);
        await userEvent.upload(input('subtitles'), vtt(512 * 1024 + 1));
        await userEvent.click(save('subtitles'));

        expect(post).not.toHaveBeenCalled();
        expect(input('subtitles')).toHaveAccessibleDescription(
            /The subtitle file is too large/,
        );
    });
});

it('says what the server refused, and is empty again after it was taken', async () => {
    renderKit(<SubtitleField url="/captions" version="v1" isThere />);
    await userEvent.upload(input('subtitles'), vtt());
    await userEvent.click(save('subtitles'));
    const heard = () => post.mock.calls.at(-1)![2] as Required<VisitOptions>;
    act(() => {
        heard().onError({ captions: 'The subtitle file cannot be read.' });
        heard().onFinish({} as never);
    });
    expect(input('subtitles')).toHaveAccessibleDescription(
        /The subtitle file cannot be read/,
    );

    await userEvent.click(save('subtitles'));
    act(() => {
        heard().onSuccess({ props: {} } as never);
        heard().onFinish({} as never);
    });
    expect(screen.queryByText('speech.vtt')).toBeNull();
    expect(input('subtitles')).not.toHaveAccessibleDescription(
        /The subtitle file cannot be read/,
    );
});
