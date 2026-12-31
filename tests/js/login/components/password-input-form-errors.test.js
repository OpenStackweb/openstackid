import React from 'react';
import { render, screen } from '@testing-library/react';

jest.mock('@marsidev/react-turnstile', () => require('../../helpers/turnstile_mock'));

import PasswordInputForm from '../../../../resources/js/login/components/password_input_form';

const PROPS = {
  formAction: '/auth/login',
  disableInput: false,
  userNameValue: 'ada@example.com',
  csrfToken: 'csrf-token',
  captchaPublicKey: '',
  showPassword: false,
  passwordValue: '',
  passwordError: 'We are sorry, your username or password does not match an existing record.',
  onAuthenticate: jest.fn(),
  onUserPasswordChange: jest.fn(),
  handleClickShowPassword: jest.fn(),
  handleMouseDownPassword: jest.fn(),
  handleEmitOtpAction: jest.fn(),
  shouldShowCaptcha: () => false,
  forgotPasswordAction: '/auth/password/reset',
  maxLoginFailedAttempts: 10,
  helpAction: '/help',
};

const errorOf = (overrides) => {
  render(<PasswordInputForm {...PROPS} {...overrides} />);
  return screen.getByTestId('error-label');
};

describe('PasswordInputForm failed-attempt messages', () => {
  it('tells how many attempts are left below the maximum', () => {
    expect(errorOf({ loginAttempts: 9, userIsActive: true })).toHaveTextContent(
      'You have 1 more attempt before your account is locked.'
    );
  });

  // 10: locked by the attempt that reached the maximum. 11: an account that was still active at the maximum
  // when it failed again. Both are locked accounts.
  it.each([10, 11])('tells a locked account with %i failed attempts that it is locked', (loginAttempts) => {
    expect(errorOf({ loginAttempts, userIsActive: false })).toHaveTextContent(
      'Your account has been locked due to multiple failed login attempts.'
    );
  });
});
