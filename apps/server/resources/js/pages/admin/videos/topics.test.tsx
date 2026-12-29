// The topics of the videos (plan-WP-23, 23a; Figma AD-71): both names, the order, on and off. A topic is never deleted.
import { router } from '@inertiajs/react';
import type { VisitOptions } from '@inertiajs/core';
import { act, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { LOOKS, applyTheme, lookName, setAdminPage } from '@/kit/test/admin';
import { like, w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { expectNoAxeViolations } from '@/kit/test/setup';
import { videoTopics } from '@/kit/test/video-fixtures';
import VideoTopics from './topics';

// oxlint-disable-next-line typescript/unbound-method
const post = vi.mocked(router.post);
// oxlint-disable-next-line typescript/unbound-method
const visit = vi.mocked(router.visit);
const word = (key: string, values = {}) => w('en', key, values);
const sheet = () => within(screen.getByRole('dialog'));
const field = (key: string) => sheet().getByLabelText(like('en', key));

beforeEach(() => {
    vi.clearAllMocks();
    setAdminPage('/admin/videos/topics');
});

describe.each(LOOKS.map((look) => [lookName(look), look] as const))(
    'the topics, %s',
    (_name, look) => {
        it('shows both names, the order, the videos and on or off in words, axe clean', async () => {
            applyTheme(look.theme);
            const { container } = renderKit(
                <VideoTopics {...videoTopics()} />,
                { locale: look.locale },
            );
            const [first, second] = screen.getAllByRole('row').slice(1);

            expect(first).toHaveTextContent('Diabetes');
            expect(first).toHaveTextContent('ডায়াবেটিস');
            expect(first).toHaveTextContent('sample_diabetes');
            expect(first).toHaveTextContent(
                w(look.locale, 'admin_videos.topic.on'),
            );
            expect(second).toHaveTextContent(
                w(look.locale, 'admin_videos.topic.off'),
            );
            expect(container.textContent).not.toMatch(/_videos\.|_common\./);
            await expectNoAxeViolations(container);
        });
    },
);

it('makes a topic', async () => {
    renderKit(<VideoTopics {...videoTopics()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.topic.new') }),
    );
    await userEvent.type(
        field('admin_videos.topic.column.key'),
        'child_health',
    );
    await userEvent.type(field('admin_videos.topic.name_bn'), 'শিশু');
    await userEvent.type(field('admin_videos.topic.name_en'), ' Children ');
    await userEvent.clear(field('admin_videos.topic.column.sort'));
    await userEvent.type(field('admin_videos.topic.column.sort'), '30');
    await userEvent.dblClick(
        sheet().getByRole('button', {
            name: word('admin_videos.topic.create'),
        }),
    );

    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0]!.slice(0, 2)).toEqual([
        '/admin/videos/topics',
        { key: 'child_health', name_bn: 'শিশু', name_en: 'Children', sort: 30 },
    ]);
});

it('says what is wrong before it is sent', async () => {
    renderKit(<VideoTopics {...videoTopics()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.topic.new') }),
    );
    await userEvent.type(
        field('admin_videos.topic.column.key'),
        '1 Child Health',
    );
    await userEvent.click(
        sheet().getByRole('button', {
            name: word('admin_videos.topic.create'),
        }),
    );

    expect(post).not.toHaveBeenCalled();
    expect(field('admin_videos.topic.column.key')).toHaveFocus();
    expect(field('admin_videos.topic.column.key')).toHaveAccessibleDescription(
        like('en', 'admin_videos.topic.key_error'),
    );
    expect(field('admin_videos.topic.name_bn')).toHaveAccessibleDescription(
        like('en', 'admin_videos.topic.name_error', { max: 120 }),
    );
});

it('says before it is sent that a word of the samples is not free, and after it which name is taken', async () => {
    renderKit(<VideoTopics {...videoTopics()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.topic.new') }),
    );
    const key = field('admin_videos.topic.column.key');
    const create = () =>
        userEvent.click(
            sheet().getByRole('button', {
                name: word('admin_videos.topic.create'),
            }),
        );
    await userEvent.type(key, 'sample_child');
    await userEvent.type(field('admin_videos.topic.name_bn'), 'শিশু');
    await userEvent.type(field('admin_videos.topic.name_en'), 'Children');
    await create();
    expect(post).not.toHaveBeenCalled();
    expect(key).toHaveAccessibleDescription(
        like('en', 'admin_videos.topic.key_sample'),
    );

    await userEvent.clear(key);
    await userEvent.type(key, 'child');
    await create();
    const heard = post.mock.calls[0]![2] as Required<VisitOptions>;
    act(() => {
        heard.onError({ name_en: word('admin_videos.topic.name_taken') });
        heard.onFinish({} as never);
    });
    expect(field('admin_videos.topic.name_en')).toHaveFocus();
    expect(field('admin_videos.topic.name_en')).toHaveAccessibleDescription(
        like('en', 'admin_videos.topic.name_taken'),
    );
});

it('keeps the button and "Cancel" beside each other in the foot of the sheet', async () => {
    renderKit(<VideoTopics {...videoTopics()} />);
    await userEvent.click(
        screen.getByRole('button', { name: word('admin_videos.topic.new') }),
    );
    const create = sheet().getByRole('button', {
        name: word('admin_videos.topic.create'),
    });
    const cancel = sheet().getByRole('button', {
        name: word('common.actions.cancel'),
    });

    expect(create.parentElement).toBe(cancel.parentElement);
    expect(create.closest('form')).toBeNull();
    await userEvent.click(cancel);
    expect(screen.queryByRole('dialog')).toBeNull();
});

it('switches a topic off on the version its values came from; its key stays', async () => {
    renderKit(<VideoTopics {...videoTopics()} />);
    await userEvent.click(
        screen.getByRole('button', {
            name: word('admin_videos.topic.edit_named', { name: 'Diabetes' }),
        }),
    );
    expect(
        sheet().getByText(
            word('admin_videos.topic.key_fixed', { key: 'sample_diabetes' }),
        ),
    ).toBeInTheDocument();
    // What it does: gone from the public website, still there for doctors and staff.
    expect(sheet().getByRole('checkbox')).toHaveAccessibleDescription(
        /public website.*[Dd]octors and staff/,
    );
    await userEvent.click(sheet().getByRole('checkbox'));
    await userEvent.click(
        sheet().getByRole('button', { name: word('admin_videos.topic.save') }),
    );
    const [topic] = videoTopics().topics;

    expect(visit.mock.calls[0]![0]).toBe(topic!.save);
    expect(visit.mock.calls[0]![1]).toMatchObject({
        method: 'patch',
        data: {
            name_bn: topic!.name.bn,
            name_en: topic!.name.en,
            sort: 1,
            is_active: false,
            version: topic!.version,
        },
    });
});

it('says what to do when there is none', () => {
    renderKit(<VideoTopics {...videoTopics({ topics: [] })} />);

    expect(
        screen.getByText(word('admin_videos.topic.empty.title')),
    ).toBeInTheDocument();
});
