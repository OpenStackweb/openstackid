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
import { verifyAccount } from '../../../resources/js/login/actions';

const FORMAT_ERROR = 'Please enter a valid email address.';
const SIGN_UP_TITLE = 'Create an account for:';
const SIGN_UP_ACTION = 'Register and set a password';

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

const submitEmail = (value) => {
  const input = document.querySelector('input#email');
  fireEvent.change(input, { target: { value } });
  fireEvent.submit(input.closest('form'));
};

describe('LoginPage malformed email on the email step', () => {
  beforeEach(() => {
    verifyAccount.mockReset();
  });

  it('shows a format error and keeps the sign-up UI hidden', () => {
    render(<LoginPage {...PROPS} />);

    submitEmail('john doe@example.com');

    expect(screen.getByTestId('error-label')).toHaveTextContent(FORMAT_ERROR);
    expect(verifyAccount).not.toHaveBeenCalled();
    expect(screen.queryByText(SIGN_UP_TITLE)).not.toBeInTheDocument();
    expect(screen.queryByText(SIGN_UP_ACTION)).not.toBeInTheDocument();
  });

  it('hides the sign-up UI shown for an unknown account once a malformed email is submitted', async () => {
    verifyAccount.mockRejectedValue({ status: 404 });
    render(<LoginPage {...PROPS} />);

    submitEmail('nobody@example.com');
    expect(await screen.findByText(SIGN_UP_TITLE)).toBeInTheDocument();
    expect(screen.getByText(SIGN_UP_ACTION)).toBeInTheDocument();

    submitEmail('no body@example.com');

    await waitFor(() => {
      expect(screen.queryByText(SIGN_UP_TITLE)).not.toBeInTheDocument();
    });
    expect(screen.queryByText(SIGN_UP_ACTION)).not.toBeInTheDocument();
    expect(screen.getByTestId('error-label')).toHaveTextContent(FORMAT_ERROR);
    expect(verifyAccount).toHaveBeenCalledTimes(1);
  });

  it.each([['spaces only', '   '], ['empty', '']])(
    'shows the format error for %s input submitted with the form',
    (_, value) => {
      render(<LoginPage {...PROPS} />);

      submitEmail(value);

      expect(screen.getByTestId('error-label')).toHaveTextContent(FORMAT_ERROR);
      expect(verifyAccount).not.toHaveBeenCalled();
    }
  );

  it.each([['spaces only', '   '], ['empty', '']])(
    'shows the format error for %s input when the continue button is clicked',
    (_, value) => {
      render(<LoginPage {...PROPS} />);

      fireEvent.change(document.querySelector('input#email'), { target: { value } });
      fireEvent.click(screen.getByTitle('Continue'));

      expect(screen.getByTestId('error-label')).toHaveTextContent(FORMAT_ERROR);
      expect(verifyAccount).not.toHaveBeenCalled();
    }
  );
});
