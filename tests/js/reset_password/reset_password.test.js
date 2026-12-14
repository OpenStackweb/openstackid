import React from 'react';
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react';

jest.mock('@marsidev/react-turnstile', () => require('../helpers/turnstile_mock'));

import { mockTurnstile } from '../helpers/turnstile_mock';
import { ResetPasswordPage } from '../../../resources/js/reset_password/reset_password';

// The reset page from ticket 86b9txpuj: a live requirements checklist, a match
// indicator on the confirmation, a show/hide toggle on the new password only, and
// a submit button that stays disabled until the password would pass the server.

const PASSWORD_POLICY = {
  min_length: 10,
  max_length: 30,
  shape_pattern: '^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[#?!@$%^&*+\\-])[A-Za-z0-9#?!@$%^&*+\\-]+$',
  allowed_special_characters: '[A-Za-z0-9#?!@$%^&*+-]',
  allowed_special_characters_text: '#?!@$%^&*+-',
  shape_warning: 'Password must include upper, lower, number and special character',
};

const renderPage = () => render(
  <ResetPasswordPage
    appLogo=""
    captchaPublicKey="site-key"
    csrfToken="csrf-token"
    token="reset-token"
    infoBannerContent=""
    initialValues={{ email: 'ada@example.com', password: '', password_confirmation: '' }}
    passwordPolicy={PASSWORD_POLICY}
    resetPasswordAction="/auth/password/reset"
    resetPasswordError=""
    sessionStatus=""
    showInfoBanner={false}
    submitButtonText="Set password"
  />
);

const type = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const submit = () => screen.getByRole('button', { name: 'Set password' });
const metRules = () => within(document.getElementById('password_requirements'))
  .getAllByRole('listitem')
  .filter((li) => li.dataset.met === 'true')
  .map((li) => li.textContent.replace(/, (done|not yet)$/, ''));

describe('ResetPasswordPage', () => {
  beforeEach(() => mockTurnstile.clear());

  it('ticks each requirement as the new password meets it', () => {
    renderPage();
    expect(metRules()).toEqual([]);

    type('New password', 'abc');
    expect(metRules()).toEqual(['Lowercase letter']);

    type('New password', 'abcD3');
    expect(metRules()).toEqual(['One number', 'Uppercase letter', 'Lowercase letter']);

    type('New password', 'abcD3fghi+');
    expect(metRules()).toEqual(['10–30 characters', 'One number', 'Uppercase letter', 'Special character', 'Lowercase letter']);

    type('New password', 'abcD3fghi+'.repeat(4));
    expect(metRules()).not.toContain('10–30 characters');
  });

  it('keeps the submit button disabled until every rule passes and the confirmation matches', async () => {
    renderPage();
    expect(submit()).toBeDisabled();

    type('New password', 'Abcdefgh1+');
    expect(submit()).toBeDisabled();

    type('Confirm password', 'Abcdefgh1');
    expect(await screen.findByText('Passwords do not match')).toBeInTheDocument();
    expect(submit()).toBeDisabled();

    type('Confirm password', 'Abcdefgh1+');
    expect(await screen.findByText('Passwords match')).toBeInTheDocument();
    await waitFor(() => expect(submit()).toBeEnabled());

    // No special character: every other rule passes and the two fields match.
    type('New password', 'Passwordma1');
    type('Confirm password', 'Passwordma1');
    await waitFor(() => expect(submit()).toBeDisabled());
  });

  it('shows no match state until something is typed into the confirmation', () => {
    renderPage();
    type('New password', 'Abcdefgh1+');
    expect(screen.queryByText('Passwords match')).not.toBeInTheDocument();
    expect(screen.queryByText('Passwords do not match')).not.toBeInTheDocument();
  });

  it('does not repeat under the field what the checklist already shows', async () => {
    renderPage();
    const password = screen.getByLabelText('New password');
    fireEvent.change(password, { target: { value: 'abcD3' } });
    fireEvent.blur(password);

    await waitFor(() => expect(password).toHaveAttribute('aria-invalid', 'true'));
    expect(screen.queryByText(/at least 10 characters/)).not.toBeInTheDocument();
  });

  it('explains a failure the checklist cannot show', async () => {
    renderPage();
    type('New password', 'Abcdefgh1+;');
    type('Confirm password', 'Abcdefgh1+;');

    expect(await screen.findByText('Invalid character ";" at position 11')).toBeInTheDocument();
    expect(submit()).toBeDisabled();
  });

  it('toggles the visibility of the new password only', () => {
    renderPage();
    const password = screen.getByLabelText('New password');
    const confirmation = screen.getByLabelText('Confirm password');

    fireEvent.click(screen.getByRole('button', { name: 'Show password' }));
    expect(password).toHaveAttribute('type', 'text');
    expect(confirmation).toHaveAttribute('type', 'password');

    fireEvent.click(screen.getByRole('button', { name: 'Hide password' }));
    expect(password).toHaveAttribute('type', 'password');
  });

  it('shows the FNid being reset and posts it with the token', () => {
    const { container } = renderPage();
    expect(screen.getByText('ada@example.com')).toBeInTheDocument();
    expect(container.querySelector('input[type=hidden][name=email]')).toHaveValue('ada@example.com');
    expect(container.querySelector('input[type=hidden][name=token]')).toHaveValue('reset-token');
    expect(container.querySelectorAll('#email')).toHaveLength(0);
  });
});
