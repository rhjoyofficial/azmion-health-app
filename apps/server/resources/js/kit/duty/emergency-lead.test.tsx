// The way to the question of an emergency access (plan-WP-19 decision 22).
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { w } from '@/kit/test/lang-words';
import { renderKit } from '@/kit/test/render';
import { EmergencyLead } from './emergency-lead';

const url = '/console/emergency-access/ask?place=queue_entry&place_id=e1';

it('names the patient on a page with more than one', () => {
    renderKit(<EmergencyLead url={url} name="Rahima Begum" />, {
        locale: 'en',
    });

    expect(
        screen.getByRole('link', {
            name: `${w('en', 'work_emergency.lead')}: Rahima Begum`,
        }),
    ).toHaveAttribute('href', url);
});

it('is not there without an address of the server', () => {
    renderKit(<EmergencyLead url={null} />, { locale: 'en' });

    expect(screen.queryByRole('link')).toBeNull();
});
