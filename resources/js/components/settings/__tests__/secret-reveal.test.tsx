import { render, screen } from '@testing-library/react';
import { expect, it } from 'vitest';

import { SecretReveal } from '@/components/settings/secret-reveal';

// The API keys page uses it too.
it('is left out of a feedback screenshot', () => {
    const { container } = render(
        <SecretReveal
            title="New API key"
            description="Copy it now."
            value="sk-new"
            label="API key"
        />,
    );

    expect(screen.getByLabelText('API key')).toHaveValue('sk-new');
    expect(container.firstElementChild).toHaveAttribute('data-feedback-ignore');
});
