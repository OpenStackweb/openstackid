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

import { render, screen } from '@testing-library/react';
import { LoginPage } from '../../../resources/js/login/login';

const MESSAGE =
  'You signed in to Okta with a different account than the one you chose. Sign in to Okta with that account, or choose another way to sign in.';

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
  thirdPartyProviders: [{ label: 'Okta', name: 'okta' }],
};

describe('LoginPage auth error on the email step', () => {
  it('shows a server error when the page opens without a user (e.g. a refused social sign-in)', () => {
    render(<LoginPage {...PROPS} authError={MESSAGE} />);

    expect(screen.getByText(MESSAGE)).toBeInTheDocument();
    // the user picks another way in: the provider buttons stay
    expect(screen.getByText(/Okta/, { selector: 'a, a *' })).toBeInTheDocument();
  });

  it('shows nothing when there is no error', () => {
    render(<LoginPage {...PROPS} />);

    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('keeps a password-step error on the password step, not in a second place', () => {
    render(
      <LoginPage
        {...PROPS}
        userName="ana@test.invalid"
        user_fullname="Ana"
        user_verified={true}
        user_active={true}
        email_verified={true}
        authError="Wrong password."
      />
    );

    expect(screen.getAllByText('Wrong password.')).toHaveLength(1);
  });
});
