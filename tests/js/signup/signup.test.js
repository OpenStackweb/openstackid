import React from 'react';
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react';

jest.mock('@marsidev/react-turnstile', () => require('../helpers/turnstile_mock'));

import { mockTurnstile } from '../helpers/turnstile_mock';
import { SignUpPage } from '../../../resources/js/signup/signup';

// The sign up page from ticket 86b9txttj: a type-ahead country picker, the same live
// password checklist, match indicator and show/hide toggle as the reset page, a submit
// button that stays disabled until the password would pass the server, and optional
// terms / privacy links.

const PASSWORD_POLICY = {
  min_length: 10,
  max_length: 30,
  shape_pattern: '^(?=.*?[A-Z])(?=.*?[a-z])(?=.*?[0-9])(?=.*?[#?!@$%^&*+\\-])[A-Za-z0-9#?!@$%^&*+\\-]+$',
  allowed_special_characters: '[A-Za-z0-9#?!@$%^&*+-]',
  allowed_special_characters_text: '#?!@$%^&*+-',
  shape_warning: 'Password must include upper, lower, number and special character',
};

const COUNTRIES = [
  { value: 'AR', text: 'Argentina' },
  { value: 'US', text: 'United States' },
  { value: 'GB', text: 'United Kingdom' },
];

const renderPage = (props = {}) => render(
  <SignUpPage
    appLogo=""
    captchaPublicKey="site-key"
    clientId=""
    codeOfConductUrl=""
    countries={COUNTRIES}
    csrfToken="csrf-token"
    infoBannerContent=""
    initialValues={{
      first_name: '', last_name: '', email: '', country_iso_code: '',
      password: '', password_confirmation: '', agree_code_of_conduct: false,
    }}
    passwordPolicy={PASSWORD_POLICY}
    privacyPolicyUrl=""
    redirectUri=""
    showInfoBanner={false}
    signInAction="/auth/login"
    signUpAction="/auth/register"
    signUpError=""
    tenantName="FNTECH"
    termsOfServiceUrl=""
    {...props}
  />
);

const type = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const submit = () => screen.getByRole('button', { name: 'Create FNid' });
const metRules = () => within(document.getElementById('password_requirements'))
  .getAllByRole('listitem')
  .filter((li) => li.dataset.met === 'true')
  .map((li) => li.textContent.replace(/, (done|not yet)$/, ''));
const postedCountry = () => document.querySelector('input[type="hidden"][name="country_iso_code"]').value;

describe('SignUpPage', () => {
  let formSubmit;

  beforeEach(() => {
    mockTurnstile.clear();
    formSubmit = jest.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {});
  });

  afterEach(() => formSubmit.mockRestore());

  it('ticks each requirement as the password meets it', () => {
    renderPage();
    expect(metRules()).toEqual([]);

    type('Password', 'abcD3');
    expect(metRules()).toEqual(['One number', 'Uppercase letter', 'Lowercase letter']);

    type('Password', 'abcD3fghi+');
    expect(metRules()).toEqual(['10–30 characters', 'One number', 'Uppercase letter', 'Special character', 'Lowercase letter']);
  });

  it('keeps Create FNid disabled until the password passes and the confirmation matches', async () => {
    renderPage();
    expect(submit()).toBeDisabled();

    type('Password', 'Abcdefgh1+');
    expect(submit()).toBeDisabled();

    type('Confirm password', 'Abcdefgh1-');
    await waitFor(() => expect(submit()).toBeDisabled());
    expect(document.querySelector('[data-state]').dataset.state).toBe('mismatch');

    type('Confirm password', 'Abcdefgh1+');
    await waitFor(() => expect(submit()).toBeEnabled());
    expect(document.querySelector('[data-state]').dataset.state).toBe('match');
  });

  it('keeps Create FNid disabled for a password the server would reject', async () => {
    renderPage();

    // "ma" is no special character: the server pattern rejects it.
    type('Password', 'Passwordma1');
    type('Confirm password', 'Passwordma1');

    await waitFor(() => expect(screen.getByLabelText('Password')).toHaveValue('Passwordma1'));
    expect(submit()).toBeDisabled();
  });

  it('shows the toggle on the password only', () => {
    renderPage();
    const password = screen.getByLabelText('Password');

    fireEvent.click(screen.getByRole('button', { name: 'Show password' }));
    expect(password).toHaveAttribute('type', 'text');
    expect(screen.getByLabelText('Confirm password')).toHaveAttribute('type', 'password');
    expect(screen.getAllByRole('button', { name: /show password|hide password/i })).toHaveLength(1);
  });

  it('filters countries as the user types and posts the ISO code of the one picked', async () => {
    renderPage();
    const country = screen.getByLabelText('Country');

    fireEvent.change(country, { target: { value: 'unit' } });
    const options = await screen.findAllByRole('option');
    expect(options.map((o) => o.textContent)).toEqual(['United States', 'United Kingdom']);

    fireEvent.click(screen.getByRole('option', { name: 'United Kingdom' }));
    expect(country).toHaveValue('United Kingdom');
    expect(postedCountry()).toBe('GB');
    expect(country).not.toHaveAttribute('name');
  });

  it('links only the legal pages that are configured', () => {
    const { unmount } = renderPage();
    expect(screen.queryByText(/you agree to our/i)).not.toBeInTheDocument();
    unmount();

    renderPage({ termsOfServiceUrl: 'https://example.com/terms', privacyPolicyUrl: 'https://example.com/privacy' });
    expect(screen.getByRole('link', { name: 'terms' })).toHaveAttribute('href', 'https://example.com/terms');
    expect(screen.getByRole('link', { name: 'privacy policy' })).toHaveAttribute('href', 'https://example.com/privacy');
  });

  it('asks for the code of conduct only when one is configured, and posts it as "true"', async () => {
    const { unmount } = renderPage();
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    unmount();

    renderPage({ codeOfConductUrl: 'https://example.com/coc' });
    const consent = screen.getByRole('checkbox');
    expect(screen.getByRole('link', { name: /FNTECH Community Code of Conduct/ })).toHaveAttribute('href', 'https://example.com/coc');

    fireEvent.click(consent);
    await waitFor(() => expect(consent).toBeChecked());
    expect(consent).toHaveAttribute('name', 'agree_code_of_conduct');
    expect(consent).toHaveAttribute('value', 'true');
  });

  it('points existing users to sign in', () => {
    renderPage();
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/auth/login');
  });
});
