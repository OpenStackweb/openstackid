import React from 'react';
import { FLOW } from '../../../resources/js/login/constants';

jest.mock('@marsidev/react-turnstile', () => require('../helpers/turnstile_mock'));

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

import { render, screen } from '@testing-library/react';
import { LoginPage } from '../../../resources/js/login/login';

// login.blade.php passes two counters: captchaAttempts (the server's captcha counters) decides
// the captcha; loginAttempts (the account's failed logins) only drives the lockout warning.

const THRESHOLD = 3;

const PASSWORD_STEP = {
  userName: 'ana@test.invalid',
  user_pic: null,
  user_fullname: 'Ana',
  user_verified: true,
  user_active: true,
  email_verified: true,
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
  captchaPublicKey: 'site-key',
  verifyEmailAction: '/auth/verify',
  thirdPartyProviders: [],
  maxLoginAttempts2ShowCaptcha: THRESHOLD,
};

describe('LoginPage captcha threshold', () => {
  it('shows the captcha when the server counters reach the threshold', () => {
    render(<LoginPage {...PASSWORD_STEP} captchaAttempts={THRESHOLD} />);

    expect(screen.getByTestId('turnstile')).toBeInTheDocument();
  });

  it('shows no captcha below the threshold', () => {
    render(<LoginPage {...PASSWORD_STEP} captchaAttempts={THRESHOLD - 1} />);

    expect(screen.queryByTestId('turnstile')).not.toBeInTheDocument();
  });

  it("does not take the account's failed logins as the captcha count", () => {
    render(<LoginPage {...PASSWORD_STEP} loginAttempts={THRESHOLD} />);

    expect(screen.queryByTestId('turnstile')).not.toBeInTheDocument();
  });
});
