import React from 'react';
import { FLOW } from '../../../resources/js/login/constants';

// actions.js makes real XHR calls — stub every export so the module loads cleanly.
jest.mock('../../../resources/js/login/actions', () => ({
  verifyAccount: jest.fn(),
  emitOTP: jest.fn(),
  resendVerificationEmail: jest.fn(),
  verify2FA: jest.fn(),
  resend2FA: jest.fn(),
  verifyRecoveryCode: jest.fn(),
  cancelLogin: jest.fn(),
}));

import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { LoginPage } from '../../../resources/js/login/login';
import { verifyAccount, emitOTP, resendVerificationEmail } from '../../../resources/js/login/actions';


const PROPS = {
  userName: '',
  user_pic: null,
  user_fullname: null,
  user_verified: false,
  email_verified: null,
  flow: FLOW.PASSWORD,
  allowNativeAuth: true,
  showInfoBanner: false,
  infoBannerContent: null,
  otpLength: 6,
  otpLifetime: 300,
  mfaMethod: 'email_otp',
  authError: '',
  token: 'csrf-token',
  appName: 'Test IDP',
  appLogo: '',
  formAction: '/auth/login',
  forgotPasswordAction: '/auth/forgot',
  createAccountAction: '/auth/register',
  helpAction: '/help',
  captchaPublicKey: '',
  verifyEmailAction: '/auth/verify',
  thirdPartyProviders: [],
};

// The failure shape the real action rejects with: only `status` matters here.
const submitEmailAndFail = async (error) => {
  verifyAccount.mockReturnValue(Promise.reject(error));
  render(<LoginPage {...PROPS} />);
  fireEvent.change(screen.getByLabelText(/email address/i), {
    target: { value: 'ana@test.invalid' },
  });
  fireEvent.submit(screen.getByLabelText(/email address/i).closest('form'));
  await screen.findByTestId('error-label');
};

describe('LoginPage when POST /auth/login/account-verify fails', () => {
  beforeEach(() => {
    verifyAccount.mockReset();
    emitOTP.mockReset();
    resendVerificationEmail.mockReset();
  });

  it('shows the sign-up state only for a 404 (account not found)', async () => {
    await submitEmailAndFail({ status: 404 });

    expect(screen.getByText('Create an account for:')).toBeInTheDocument();
    expect(screen.getByText('Register and set a password')).toBeInTheDocument();
    expect(screen.queryByText('Reload page')).not.toBeInTheDocument();
    expect(screen.queryByText('Try again')).not.toBeInTheDocument();
  });

  it('a 419 (session expired / cookies blocked) offers Reload page, not sign-up', async () => {
    await submitEmailAndFail({ status: 419 });

    expect(screen.getByText('Sign in')).toBeInTheDocument();
    expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument();
    expect(screen.queryByText('Register and set a password')).not.toBeInTheDocument();
    expect(screen.getByText(/session has expired/i)).toBeInTheDocument();
    expect(screen.getByText('Reload page')).toBeInTheDocument();
    expect(screen.queryByText('Try again')).not.toBeInTheDocument();
  });

  it.each([
    ['a 500', { status: 500 }],
    ['a network error (no status)', {}],
  ])('%s offers Try again, not sign-up', async (_name, error) => {
    await submitEmailAndFail(error);

    expect(screen.getByText('Sign in')).toBeInTheDocument();
    expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument();
    expect(screen.queryByText('Register and set a password')).not.toBeInTheDocument();
    expect(screen.getByText(/something went wrong/i)).toBeInTheDocument();
    expect(screen.getByText('Try again')).toBeInTheDocument();
    expect(screen.queryByText('Reload page')).not.toBeInTheDocument();
  });

  it('a 429 keeps its message and still offers Try again, but no sign-up or reload', async () => {
    await submitEmailAndFail({ status: 429 });

    expect(screen.getByText(/too many requests/i)).toBeInTheDocument();
    expect(screen.getByText('Sign in')).toBeInTheDocument();
    expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument();
    expect(screen.queryByText('Register and set a password')).not.toBeInTheDocument();
    expect(screen.queryByText('Reload page')).not.toBeInTheDocument();
    // Continue is hidden while an email error is shown, so this is the only way to retry
    expect(screen.getByText('Try again')).toBeInTheDocument();
  });

  it('Try again re-submits the account verification', async () => {
    await submitEmailAndFail({ status: 500 });
    verifyAccount.mockClear();
    verifyAccount.mockReturnValue(Promise.reject({ status: 500 }));

    fireEvent.click(screen.getByText('Try again'));

    await waitFor(() => expect(verifyAccount).toHaveBeenCalledTimes(1));
  });

  it('drops the sign-up heading once a one-time code is issued for a corrected email', async () => {
    await submitEmailAndFail({ status: 404 });
    expect(screen.getByText('Create an account for:')).toBeInTheDocument();

    // the user fixes the typo and asks for a code instead of re-verifying
    fireEvent.change(screen.getByLabelText(/email address/i), {
      target: { value: 'ana@example.com' },
    });
    emitOTP.mockReturnValue(Promise.resolve({ response: { otp_lifetime: 300 } }));
    fireEvent.click(screen.getByText('Email me a one time use code'));

    await waitFor(() => expect(emitOTP).toHaveBeenCalledWith('ana@example.com', 'csrf-token'));
    await waitFor(() =>
      expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument()
    );
    expect(screen.getByText('Sign in')).toBeInTheDocument();
  });

  it('a 419 on POST /auth/login/otp shows the session-expired message', async () => {
    await submitEmailAndFail({ status: 404 });
    emitOTP.mockImplementation(() => Promise.reject({ status: 419 }));

    fireEvent.click(screen.getByText('Email me a one time use code'));

    expect(await screen.findByText(/session has expired/i)).toBeInTheDocument();
    expect(screen.queryByText(/oops/i)).not.toBeInTheDocument();
  });
});

// A 200 from account-verify that flags the account: these messages share errors.email
// with the failure states above and must stay exactly as they were.
describe('LoginPage when account-verify succeeds for a flagged account', () => {
  beforeEach(() => {
    verifyAccount.mockReset();
    resendVerificationEmail.mockReset();
  });

  const submitEmail = async (response) => {
    verifyAccount.mockReturnValue(Promise.resolve({ response }));
    render(<LoginPage {...PROPS} />);
    fireEvent.change(screen.getByLabelText(/email address/i), {
      target: { value: 'ana@example.com' },
    });
    fireEvent.submit(screen.getByLabelText(/email address/i).closest('form'));
  };

  it('a locked account shows the locked message and never the sign-up state', async () => {
    await submitEmail({ is_active: false, is_verified: true, has_password_set: true, full_name: 'Ana', pic: '' });

    expect(await screen.findByText(/currently locked/i)).toBeInTheDocument();
    expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument();
    expect(screen.queryByText('Register and set a password')).not.toBeInTheDocument();
    expect(screen.queryByText('Try again')).not.toBeInTheDocument();
    expect(screen.queryByText('Reload page')).not.toBeInTheDocument();
  });

  it('an unverified email shows the verification message and the resend button', async () => {
    await submitEmail({ is_active: true, is_verified: false, has_password_set: true, full_name: 'Ana', pic: '' });

    expect(await screen.findByText(/email has not been verified/i)).toBeInTheDocument();
    expect(screen.getByText('Resend verification email')).toBeInTheDocument();
    expect(screen.queryByText('Create an account for:')).not.toBeInTheDocument();
    expect(screen.queryByText('Register and set a password')).not.toBeInTheDocument();
    expect(screen.queryByText('Try again')).not.toBeInTheDocument();
  });

  it('a 419 when resending the verification email shows the session-expired message', async () => {
    await submitEmail({ is_active: true, is_verified: false, has_password_set: true, full_name: 'Ana', pic: '' });
    resendVerificationEmail.mockImplementation(() => Promise.reject({ status: 419 }));

    await screen.findByText(/email has not been verified/i);
    fireEvent.click(screen.getByText('Resend verification email'));

    expect(await screen.findByText(/session has expired/i)).toBeInTheDocument();
  });
});
