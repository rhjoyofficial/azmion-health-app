// Whoever approves reads the words of whoever asked, and sees nobody (RL-12): beside every such field stands that no person belongs in it.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import bnPartners from '../../../../../lang/json/partners/bn.json';
import enPartners from '../../../../../lang/json/partners/en.json';
import { renderKit } from '@/kit/test/render';
import { DecisionDialog } from './parts';

const decide = {
    busy: false,
    setAsking: () => undefined,
} as unknown as Parameters<typeof DecisionDialog>[0]['decide'];

it.each([undefined, 'Words of this page.'])(
    'asks for no names and no illness beside the note, also where a page has its own hint (%s)',
    (noteHint) => {
        renderKit(
            <DecisionDialog
                decide={decide}
                open
                onOpenChange={() => undefined}
                title="Ask"
                confirmLabel="Send"
                onConfirm={() => undefined}
                noteHint={noteHint}
            />,
        );

        expect(screen.getByText(/No names, no illness\./)).toBeInTheDocument();
    },
);

it('asks the same where the share of a partner is asked for', () => {
    expect(enPartners['partners.share_note_hint']).toContain(
        'No names, no illness.',
    );
    expect(bnPartners['partners.share_note_hint']).toContain('নাম');
});
