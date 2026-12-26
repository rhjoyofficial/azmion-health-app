// The box of a refused save (browser walk L8): it is read out when it appears.
import { screen } from '@testing-library/react';
import { expect, it } from 'vite-plus/test';
import { renderKit } from '@/kit/test/render';
import { RestOfErrors } from './form-parts';

it('tells a screen reader that the decision was not saved', () => {
    const { rerender } = renderKit(<RestOfErrors errors={{}} />);
    expect(screen.queryByRole('alert')).toBeNull();

    rerender(
        <RestOfErrors
            title="The decision was not saved"
            errors={{ form: 'Tick every item.', reason: 'Shown at the field.' }}
            shown={['reason']}
        />,
    );

    const alert = screen.getByRole('alert');
    expect(alert).toHaveTextContent('The decision was not saved');
    expect(alert).toHaveTextContent('Tick every item.');
    expect(alert).not.toHaveTextContent('Shown at the field.');
});

it('has no box for an error without words: the toast of the server has said it', () => {
    renderKit(<RestOfErrors errors={{ expired: '' }} />);
    expect(screen.queryByRole('alert')).toBeNull();
});
