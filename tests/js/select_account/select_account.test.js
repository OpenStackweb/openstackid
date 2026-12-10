import React from 'react';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';

jest.mock('../../../resources/js/select_account/actions', () => ({
  removeAccount: jest.fn(),
}));
jest.mock('sweetalert2', () => jest.fn());

import { removeAccount } from '../../../resources/js/select_account/actions';
import { SelectAccountPage } from '../../../resources/js/select_account/select_account';

const ACCOUNTS = [
  { id: 1, username: 'ana@example.com', full_name: 'Ana Perez', pic: '', login_url: 'http://idp/auth/login?login_hint=ana%40example.com' },
  { id: 2, username: 'bob@example.com', full_name: 'Bob Diaz', pic: '', login_url: 'http://idp/auth/login?login_hint=bob%40example.com' },
];

const renderPage = (accounts = ACCOUNTS) =>
  render(
    <SelectAccountPage
      appLogo=""
      appName="OpenStackID"
      accounts={accounts}
      removeAccountEndpoint="http://idp/auth/select-account/remove"
      token="csrf"
      useAnotherUrl="http://idp/auth/login?use_another=1"
    />
  );

describe('SelectAccountPage', () => {
  let originalLocation;

  beforeEach(() => {
    jest.clearAllMocks();
    localStorage.clear();
    originalLocation = window.location;
    delete window.location;
    window.location = { href: 'http://idp/auth/select-account' };
  });

  afterEach(() => {
    window.location = originalLocation;
  });

  it('lists each account with name and email, linking to the login pre-filled for that user', () => {
    renderPage();

    expect(screen.getByText('Ana Perez')).toBeInTheDocument();
    expect(screen.getByText('ana@example.com')).toBeInTheDocument();
    expect(screen.getByText('Ana Perez').closest('a')).toHaveAttribute('href', ACCOUNTS[0].login_url);
    expect(screen.getByText('Bob Diaz').closest('a')).toHaveAttribute('href', ACCOUNTS[1].login_url);
  });

  it('offers "Use another account" pointing at the plain login form', () => {
    renderPage();

    expect(screen.getByText('Use another account').closest('a')).toHaveAttribute(
      'href',
      'http://idp/auth/login?use_another=1'
    );
  });

  it('removes an account through the endpoint and keeps the others, without navigating', async () => {
    removeAccount.mockResolvedValue([ACCOUNTS[1]]);
    renderPage();

    fireEvent.click(screen.getByLabelText('Remove account ana@example.com'));

    await waitFor(() => expect(screen.queryByText('Ana Perez')).not.toBeInTheDocument());
    expect(removeAccount).toHaveBeenCalledWith('http://idp/auth/select-account/remove', 'csrf', 1);
    expect(screen.getByText('Bob Diaz')).toBeInTheDocument();
    expect(window.location.href).toBe('http://idp/auth/select-account');
  });

  it('goes to the plain login form when the last account is removed', async () => {
    removeAccount.mockResolvedValue([]);
    renderPage([ACCOUNTS[0]]);

    fireEvent.click(screen.getByLabelText('Remove account ana@example.com'));

    await waitFor(() => expect(window.location.href).toBe('http://idp/auth/login?use_another=1'));
  });

  it('keeps the row and warns when the removal fails', async () => {
    removeAccount.mockRejectedValue(new Error('boom'));
    renderPage();

    fireEvent.click(screen.getByLabelText('Remove account ana@example.com'));

    await waitFor(() => expect(removeAccount).toHaveBeenCalled());
    expect(screen.getByText('Ana Perez')).toBeInTheDocument();
  });

  it('does not start another removal while one is pending, so a finished removal is never undone', async () => {
    // both requests would carry the same idp_acc cookie: the second response would bring Ana back
    let resolveFirst;
    removeAccount.mockReturnValueOnce(new Promise((resolve) => { resolveFirst = resolve; }));
    renderPage();

    fireEvent.click(screen.getByLabelText('Remove account ana@example.com'));
    expect(screen.getByLabelText('Remove account bob@example.com')).toBeDisabled();
    fireEvent.click(screen.getByLabelText('Remove account bob@example.com'));
    expect(removeAccount).toHaveBeenCalledTimes(1);

    resolveFirst([ACCOUNTS[1]]);

    await waitFor(() => expect(screen.queryByText('Ana Perez')).not.toBeInTheDocument());
    expect(screen.getByLabelText('Remove account bob@example.com')).not.toBeDisabled();
  });

  it('allows removing again after a failed removal', async () => {
    removeAccount.mockRejectedValueOnce(new Error('boom'));
    renderPage();

    fireEvent.click(screen.getByLabelText('Remove account ana@example.com'));

    await waitFor(() => expect(screen.getByLabelText('Remove account ana@example.com')).not.toBeDisabled());
  });

  it('labels the logo with the app name and announces each account once', () => {
    renderPage([{ ...ACCOUNTS[0], pic: 'http://idp/pic/ana.png' }]);

    expect(screen.getByRole('heading', { level: 1, name: 'Choose an account' })).toBeInTheDocument();
    expect(screen.getByAltText('OpenStackID')).toBeInTheDocument();
    // the avatar repeats the name shown next to it, so it must stay out of the link's name
    expect(screen.getByRole('link', { name: /^Ana Perez\s*ana@example\.com$/ })).toHaveAttribute(
      'href',
      ACCOUNTS[0].login_url
    );
  });

  it('never writes account data to localStorage', () => {
    renderPage();

    expect(localStorage.length).toBe(0);
  });
});
