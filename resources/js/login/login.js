import React from "react";
import ReactDOM from "react-dom";
import Avatar from "@material-ui/core/Avatar";
import Button from "@material-ui/core/Button";
import CssBaseline from "@material-ui/core/CssBaseline";
import Typography from "@material-ui/core/Typography";
import Container from "@material-ui/core/Container";
import Chip from "@material-ui/core/Chip";
import { MuiThemeProvider, createTheme } from "@material-ui/core/styles";
import {
  verifyAccount,
  emitOTP,
  resendVerificationEmail,
  verify2FA,
  resend2FA,
  verifyRecoveryCode,
  enrollRecoveryCodes,
  acknowledgeRecoveryCodes,
  cancelLogin,
} from "./actions";
import { emailValidator } from "../validator";
import CustomSnackbar from "../components/custom_snackbar";
import Banner from "../components/banner/banner";
import { handleErrorResponse } from "../utils";
import {
  classifyAccountVerifyError,
  isSessionExpired,
  ACCOUNT_NOT_FOUND,
  SESSION_EXPIRED,
  SESSION_EXPIRED_MESSAGE,
} from "./error_handling";

import EmailInputForm from "./components/email_input_form";
import PasswordInputForm from "./components/password_input_form";
import OTPInputForm from "./components/otp_input_form";
import HelpLinks from "./components/help_links";
import OTPHelpLinks from "./components/otp_help_links";
import EmailErrorActions from "./components/email_error_actions";
import ThirdPartyIdentityProviders from "./components/third_party_identity_providers";
import TwoFactorForm from "./components/two_factor_form";
import RecoveryCodeForm from "./components/recovery_code_form";
import RecoveryCodeModal from "../components/recovery_code_modal";
import {
  RECOVERY_CODES_LOW_WARNING_DISMISSED_KEY,
  DEFAULT_RECOVERY_CODES_LOW_THRESHOLD,
} from "../shared/recovery_codes";

import styles from "./login.module.scss";
import recoveryCodesStyles from "../components/recovery_codes.module.scss";
import "./third_party_identity_providers.scss";
import {
  FLOW,
  HTTP_CODES,
  MFA_ERROR_CODE,
  OTP_LENGTH_DEFAULT,
  OTP_TTL_DEFAULT,
  MFA_METHOD_DEFAULT,
  CODE_RESENT_MESSAGE,
} from "./constants";

class LoginPage extends React.Component {
  constructor(props) {
    super(props);
    this.state = {
      user_name: props.userName,
      user_password: "",
      otpCode: "",
      user_pic: props.user_pic ?? null,
      user_fullname: props.user_fullname ?? null,
      user_verified: props.user_verified ?? false,
      user_active: props.user_active ?? null,
      email_verified: props.email_verified ?? null,
      invalid_email_format: false,
      account_not_found: false,
      account_verify_error: null,
      errors: {
        email: "",
        otp: props.authError ?? "",
        password: props.authError ?? "",
        twofactor: "",
        recovery: "",
      },
      // A server error for a page that opens on the email step (no user: e.g. a refused
      // social sign-in) has no password/otp field to show it, so it goes in the snackbar.
      notification:
        props.authError && !props.user_verified
          ? { message: props.authError, severity: "error" }
          : { message: null, severity: "info" },
      showPassword: false,
      disableInput: false,
      authFlow: props.flow,
      allowNativeAuth: props.allowNativeAuth,
      showInfoBanner: props.showInfoBanner,
      infoBannerContent: props.infoBannerContent,
      // Two-factor state (populated from the flash redirect when a challenge is required).
      otpLength: props.otpLength ?? OTP_LENGTH_DEFAULT,
      otpLifetime: props.otpLifetime ?? OTP_TTL_DEFAULT,
      mfaMethod: props.mfaMethod ?? MFA_METHOD_DEFAULT,
      trustDevice: false,
      twoFactorCode: "",
      recoveryCode: "",
      codeVersion: 0,
      // Lifetime of the pending passwordless OTP. Seeded from props.otpLifetime
      // on mount so a refresh restores the REMAINING countdown (props.otpLifetime
      // is already the session-derived remaining time - see login.blade.php's
      // otp_issued_at math, same mechanism the MFA challenge screen uses).
      // emitOtpAction() overwrites this with the live response on a fresh
      // send/resend. Unlike otpLifetime's OTP_TTL_DEFAULT fallback, null is the
      // correct fallback here (not a stand-in default): passwordlessLifetime
      // only has meaning while authFlow === FLOW.OTP, and Task 1's backend
      // change writes otp_lifetime atomically with flow, so props.otpLifetime
      // is only ever missing when there's no pending OTP to show a countdown for.
      passwordlessLifetime: props.otpLifetime ?? null,
      // Set once a recovery-code login succeeds with a low remaining count, so
      // the redirect can be held until the user acknowledges the warning -
      // this is the only point where the SPA still controls the page (see
      // onVerifyRecovery()/onContinueAfterLowRecoveryCodes() below).
      lowRecoveryCodesWarning: null,
      // Set while the recovery-code enrollment modal is up after a 2FA
      // verification that reported recovery_codes_enrollment_required:
      // {codes, batchId, redirectUrl, csrfToken, busy, error}. Navigation to redirectUrl
      // waits until the batch is acknowledged (SDS idp-mfa.md §4.10.1).
      recoveryEnrollment: null,
    };

    if (props.authError != "" && !this.state.user_fullname) {
      this.state.user_fullname = props.userName;
    }

    if (
      this.state.errors.password &&
      this.state.errors.password.includes("is not yet verified")
    ) {
      this.state.errors.password =
        this.state.errors.password +
        `Or <a target='_self' href='${this.props.verifyEmailAction}?email=${encodeURIComponent(this.props.userName)}'>have another verification email sent to you.</a>`;
    }

    this.onHandleUserNameChange = this.onHandleUserNameChange.bind(this);
    this.onValidateEmail = this.onValidateEmail.bind(this);
    this.handleDelete = this.handleDelete.bind(this);
    this.onAuthenticate = this.onAuthenticate.bind(this);
    this.onUserPasswordChange = this.onUserPasswordChange.bind(this);
    this.onOTPCodeChange = this.onOTPCodeChange.bind(this);
    this.shouldShowCaptcha = this.shouldShowCaptcha.bind(this);
    this.handleClickShowPassword = this.handleClickShowPassword.bind(this);
    this.handleMouseDownPassword = this.handleMouseDownPassword.bind(this);
    this.handleEmitOtpAction = this.handleEmitOtpAction.bind(this);
    this.resendVerificationEmail = this.resendVerificationEmail.bind(this);
    this.handleSnackbarClose = this.handleSnackbarClose.bind(this);
    this.showAlert = this.showAlert.bind(this);
    this.onTwoFactorCodeChange = this.onTwoFactorCodeChange.bind(this);
    this.onRecoveryCodeChange = this.onRecoveryCodeChange.bind(this);
    this.onTrustDeviceChange = this.onTrustDeviceChange.bind(this);
    this.onVerify2FA = this.onVerify2FA.bind(this);
    this.onResend2FA = this.onResend2FA.bind(this);
    this.onVerifyRecovery = this.onVerifyRecovery.bind(this);
    this.proceedAfterVerifiedLogin = this.proceedAfterVerifiedLogin.bind(this);
    this.onContinueAfterLowRecoveryCodes = this.onContinueAfterLowRecoveryCodes.bind(this);
    this.onAcknowledgeRecoveryCodes = this.onAcknowledgeRecoveryCodes.bind(this);
    this.onGenerateNewRecoveryCodes = this.onGenerateNewRecoveryCodes.bind(this);
    this.onUseRecovery = this.onUseRecovery.bind(this);
    this.onBackToOtp = this.onBackToOtp.bind(this);
    this.resetToPasswordFlow = this.resetToPasswordFlow.bind(this);
    this.cancelPendingLogin = this.cancelPendingLogin.bind(this);
  }

  /**
   * Best-effort server-side invalidation of the pending MFA challenge.
   * The UI resets optimistically; if the request fails the user is told the
   * pending verification will only die by its own TTL.
   */
  cancelPendingLogin() {
    cancelLogin(this.props.token).catch((error) => {
      console.error("cancelLogin failed", error);
      this.showAlert(
        "We couldn't cancel the pending verification on the server. It will expire on its own in a few minutes.",
        "warning",
      );
    });
  }

  showAlert(message, severity) {
    this.setState({
      ...this.state,
      notification: {
        message: message,
        severity: severity,
      },
    });
  }

  emitOtpAction() {
    let user_fullname = this.state.user_fullname
      ? this.state.user_fullname
      : this.state.user_name;

    emitOTP(this.state.user_name, this.props.token).then(
      (payload) => {
        let { response } = payload;
        this.setState({
          ...this.state,
          authFlow: FLOW.OTP,
          errors: {
            email: "",
            otp: "",
            password: "",
          },
          user_verified: true,
          account_not_found: false,
          account_verify_error: null,
          user_fullname: user_fullname,
          // A fresh code was just issued: seed/reset its expiry countdown.
          passwordlessLifetime: response?.otp_lifetime ?? null,
          codeVersion: this.state.codeVersion + 1,
        });
        this.showAlert(
          CODE_RESENT_MESSAGE,
          "success",
        );
      },
      (error) => {
        let { response, status, message } = error;
        if (status == 412) {
          const { message, errors } = response.body;
          this.showAlert(errors[0], "error");
          return;
        }
        if (status === HTTP_CODES.TOO_MANY_REQUESTS) {
          const msg =
            response && response.body && response.body.error_message
              ? response.body.error_message
              : "Too many attempts. Please try again later.";
          this.showAlert(msg, "warning");
          return;
        }
        if (isSessionExpired(error)) {
          this.showAlert(SESSION_EXPIRED_MESSAGE, "error");
          return;
        }
        this.showAlert("Oops... Something went wrong!", "error");
      },
    );
    return false;
  }

  handleEmitOtpAction(ev) {
    ev.preventDefault();
    return this.emitOtpAction();
  }

  // captchaAttempts comes from the server-side counters (ILoginCaptchaGateService);
  // loginAttempts is the account's own count, used only for the lockout warning
  shouldShowCaptcha() {
    return (
      typeof this.props.maxLoginAttempts2ShowCaptcha !== "undefined" &&
      typeof this.props.captchaAttempts !== "undefined" &&
      this.props.captchaAttempts >= this.props.maxLoginAttempts2ShowCaptcha
    );
  }

  handleAuthenticateValidation() {

    switch (this.state.authFlow) {
      case FLOW.OTP:
        if (this.state.otpCode == "") {
          this.setState({
            ...this.state,
            disableInput: false,
            errors: { ...this.state.errors, otp: "Single-use code is empty" },
          });
          return false;
        }
        break;
      default:
        if (this.state.user_password == "") {
          this.setState({
            ...this.state,
            disableInput: false,
            errors: { ...this.state.errors, password: "Password is empty" },
          });
          return false;
        }
    }

    return true;
  }

  // Password and OTP flows submit as a native form POST: the backend login
  // strategies answer with a redirect plus flashed/persisted session state
  // (auth errors, login_attempts, the mfa_required '2fa' flow), which only a
  // top-level navigation renders correctly. The 2FA screen is rehydrated from
  // session by the blade on the post-redirect GET.
  onAuthenticate() {

    if (!this.handleAuthenticateValidation()) {
      return false;
    }

    this.setState({ ...this.state, disableInput: true });

    return true;
  }

  onHandleUserNameChange(ev) {
    let { value, id } = ev.target;
    if (this.state.invalid_email_format) {
      // clean the format error as soon as the user edits the field
      this.setState({
        ...this.state,
        user_name: value,
        invalid_email_format: false,
        // the format error replaces any previous account lookup result
        account_not_found: false,
        account_verify_error: null,
        errors: { ...this.state.errors, email: "" },
      });
      return;
    }
    this.setState({ ...this.state, user_name: value });
  }

  onUserPasswordChange(ev) {
    let { errors } = this.state;
    let { value, id } = ev.target;
    if (value == "")
      // clean error
      errors[id] = "";
    this.setState({
      ...this.state,
      user_password: value,
      errors: { ...errors },
    });
  }

  onOTPCodeChange(value) {
    this.setState({ ...this.state, otpCode: value });
  }

  onTwoFactorCodeChange(value) {
    this.setState({
      ...this.state,
      twoFactorCode: value,
      errors: { ...this.state.errors, twofactor: "" },
    });
  }

  onRecoveryCodeChange(ev) {
    let { value } = ev.target;
    // Recovery codes are generated and hashed without the "-" separator; it is
    // added only for on-screen readability (XXXX-XXXX). Strip any non-alphanumeric
    // characters here so a code typed or pasted exactly as displayed still matches.
    const normalized = value.replace(/[^A-Za-z0-9]/g, "").toUpperCase();
    this.setState({
      ...this.state,
      recoveryCode: normalized,
      errors: { ...this.state.errors, recovery: "" },
    });
  }

  onTrustDeviceChange(ev) {
    this.setState({ ...this.state, trustDevice: ev.target.checked });
  }

  /**
   * Resets client-side MFA state and returns the user to the password screen.
   */
  resetToPasswordFlow() {
    this.setState({
      ...this.state,
      authFlow: FLOW.PASSWORD,
      disableInput: false,
      twoFactorCode: "",
      user_password: "",
      recoveryCode: "",
      trustDevice: false,
      errors: {
        ...this.state.errors,
        twofactor: "",
        recovery: "",
        email: "",
        otp: "",
        password: "",
      },
    });
    this.cancelPendingLogin();
  }

  /**
   * Shared error handling for the 2FA verify / recovery AJAX calls.
   * @param {*} error superagent error
   * @param {string} field 'twofactor' | 'recovery'
   */
  handleMfaError(error, field) {
    const status = error ? error.status : undefined;
    const body = error && error.response ? error.response.body : null;
    const code = body ? body.error_code : null;

    if (
      status === HTTP_CODES.UNAUTHORIZED &&
      code === MFA_ERROR_CODE.MFA_SESSION_EXPIRED
    ) {
      this.resetToPasswordFlow();
      this.showAlert(
        "Your verification session has expired. Please sign in again.",
        "warning",
      );
      return;
    }

    if (status === HTTP_CODES.TOO_MANY_REQUESTS) {
      const msg =
        body && body.error_message
          ? body.error_message
          : "Too many attempts. Please try again later.";
      this.setState({
        ...this.state,
        disableInput: false,
        errors: { ...this.state.errors, [field]: msg },
      });
      return;
    }

    if (status === HTTP_CODES.UNAUTHORIZED) {
      const msg =
        field === "recovery"
          ? "Invalid recovery code. Please try again."
          : "Invalid or expired verification code. Please try again.";
      this.setState({
        ...this.state,
        disableInput: false,
        errors: { ...this.state.errors, [field]: msg },
      });
      return;
    }

    if (status === HTTP_CODES.PRECONDITION_FAILED) {
      this.setState({
        ...this.state,
        disableInput: false,
        errors: { ...this.state.errors, [field]: "Please enter a valid code." },
      });
      return;
    }

    /**
     * No HTTP status: the XHR likely followed a (possibly cross-origin) success redirect
     * it could not read. The IDP session may already be established, so reload and let
     * the server route us to the right place; a genuine network error just re-shows login.
     */
    if (typeof status === "undefined" || status === 0) {
      window.location.reload();
      return;
    }

    this.setState({ ...this.state, disableInput: false });
    this.showAlert("Oops... Something went wrong!", "error");
  }

  onVerify2FA() {
    if (this.state.disableInput) return;
    const { twoFactorCode, trustDevice, mfaMethod } = this.state;
    if (twoFactorCode === "") {
      this.setState({
        ...this.state,
        errors: {
          ...this.state.errors,
          twofactor: "Verification code is empty",
        },
      });
      return;
    }
    this.setState({
      ...this.state,
      disableInput: true,
      errors: { ...this.state.errors, twofactor: "" },
    });

    verify2FA(twoFactorCode, mfaMethod, trustDevice, this.props.token).then(
      (payload) => {
        // Success: the backend returns the same-origin post-login destination as JSON
        // data (never a redirect for this XHR to follow) - a real top-level navigation
        // to it lets the browser complete any further hop natively, cross-origin
        // included, which this XHR never could.
        // The recovery-codes standing rides along: warn before navigating when
        // the user is running low (see proceedAfterVerifiedLogin()). A user with
        // no unused codes here most likely never generated any, so 0 is not
        // "running low" on this path - that case belongs to enrollment, not here.
        const { response } = payload;
        this.proceedAfterVerifiedLogin(response, { warnWhenNoneLeft: false });
      },
      (error) => {
        this.handleMfaError(error, "twofactor");
      },
    );
  }

  onResend2FA() {
    const promise = resend2FA(this.state.mfaMethod, this.props.token);

    promise.then(
      (payload) => {
        const { response } = payload;
        this.setState({
          ...this.state,
          otpLength:
            response && response.otp_length
              ? response.otp_length
              : this.state.otpLength,
          otpLifetime:
            response && response.otp_lifetime
              ? response.otp_lifetime
              : this.state.otpLifetime,
          codeVersion: this.state.codeVersion + 1,
          errors: { ...this.state.errors, twofactor: "" },
        });
        this.showAlert(
          CODE_RESENT_MESSAGE,
          "success",
        );
      },
      (error) => {
        const status = error ? error.status : undefined;
        const body = error && error.response ? error.response.body : null;
        const code = body ? body.error_code : null;

        if (
          status === HTTP_CODES.UNAUTHORIZED &&
          code === MFA_ERROR_CODE.MFA_SESSION_EXPIRED
        ) {
          this.resetToPasswordFlow();
          this.showAlert(
            "Your verification session has expired. Please sign in again.",
            "warning",
          );
          return;
        }
        // Failures are surfaced INLINE, like handleMfaError() does for verify:
        // a snackbar auto-hides in seconds and leaves the screen looking as if
        // the resend had worked (the link keeps counting down, the old expiry
        // text stays) with no hint of what happened.
        if (status === HTTP_CODES.TOO_MANY_REQUESTS) {
          const msg =
            body && body.error_message
              ? body.error_message
              : "Too many attempts. Please try again later.";
          this.setState({
            ...this.state,
            errors: { ...this.state.errors, twofactor: msg },
          });
          return;
        }
        this.setState({
          ...this.state,
          errors: {
            ...this.state.errors,
            twofactor: "We couldn't send a new code. Please try again.",
          },
        });
        this.showAlert(
          "Oops... Something went wrong while resending the code.",
          "error",
        );
      },
    );

    // Returned so the form can reset its expiry countdown once the resend
    // resolves, and release the resend link if it fails.
    return promise;
  }

  onVerifyRecovery() {
    if (this.state.disableInput) return;
    const { recoveryCode } = this.state;
    if (recoveryCode === "") {
      this.setState({
        ...this.state,
        errors: { ...this.state.errors, recovery: "Recovery code is empty" },
      });
      return;
    }
    this.setState({
      ...this.state,
      disableInput: true,
      errors: { ...this.state.errors, recovery: "" },
    });

    verifyRecoveryCode(recoveryCode, this.props.token).then(
      (payload) => {
        const { response } = payload;
        // The user just burned a code, so 0 left means they used their last one.
        this.proceedAfterVerifiedLogin(response, { warnWhenNoneLeft: true });
      },
      (error) => {
        this.handleMfaError(error, "recovery");
      },
    );
  }

  /**
   * A well-formed enroll response carries a non-empty recovery_codes array and
   * an integer batch_id; anything else is treated as an enrollment failure.
   */
  isValidBatchResponse(response) {
    return (
      !!response &&
      Array.isArray(response.recovery_codes) &&
      response.recovery_codes.length > 0 &&
      Number.isInteger(response.batch_id)
    );
  }

  /**
   * Generates the user's recovery-code batch and shows it in the non-dismissable
   * modal. Never blocks the sign-in: when enrollment fails for any reason (412,
   * 429, network, malformed body) the page navigates to redirectUrl anyway; the
   * next sign-in is challenged again while enrollment is still required
   * (SDS idp-mfa.md §4.2 step 4, §4.10.1).
   *
   * @param {string} redirectUrl post-login destination returned by verify
   * @param {string} [csrfToken] the session's CSRF token after sign-in: Auth::login()
   *   rotates it, so the one this page was rendered with (props.token) is stale
   */
  startRecoveryEnrollment(redirectUrl, csrfToken) {
    const token = csrfToken || this.props.token;
    enrollRecoveryCodes(token).then(
      (payload) => {
        const { response } = payload;
        if (!this.isValidBatchResponse(response)) {
          window.location.href = redirectUrl;
          return;
        }
        this.setState({
          ...this.state,
          recoveryEnrollment: {
            codes: response.recovery_codes,
            batchId: response.batch_id,
            redirectUrl,
            csrfToken: token,
            busy: false,
            error: null,
          },
        });
      },
      () => {
        window.location.href = redirectUrl;
      },
    );
  }

  /**
   * "I've Saved These Codes" (and Retry): confirms the displayed batch and only
   * then navigates. A 412 means the batch was replaced meanwhile (another
   * sign-in generated a newer one): the dead codes are dropped and the modal
   * asks the user to generate new ones; this page never enrolls again on its
   * own (SDS idp-mfa.md §4.10.1). Any other failure keeps the modal open with the error.
   */
  onAcknowledgeRecoveryCodes() {
    const enrollment = this.state.recoveryEnrollment;
    if (!enrollment || enrollment.busy) return;

    this.setState({
      ...this.state,
      recoveryEnrollment: { ...enrollment, busy: true, error: null },
    });

    acknowledgeRecoveryCodes(enrollment.batchId, enrollment.csrfToken).then(
      () => {
        window.location.href = enrollment.redirectUrl;
      },
      (error) => {
        if (error && error.status === HTTP_CODES.PRECONDITION_FAILED) {
          this.setState({
            ...this.state,
            recoveryEnrollment: {
              ...enrollment,
              codes: null,
              replaced: true,
              busy: false,
              error: null,
            },
          });
          return;
        }
        this.setState({
          ...this.state,
          recoveryEnrollment: {
            ...enrollment,
            busy: false,
            error:
              "We could not confirm your recovery codes. Please try again.",
          },
        });
      },
    );
  }

  /**
   * "Generate new codes" after a 412: the user's explicit action. Enrolls once;
   * when that fails startRecoveryEnrollment navigates to redirectUrl.
   */
  onGenerateNewRecoveryCodes() {
    const enrollment = this.state.recoveryEnrollment;
    if (!enrollment || !enrollment.replaced || enrollment.busy) return;

    this.setState({
      ...this.state,
      recoveryEnrollment: { ...enrollment, busy: true },
    });
    this.startRecoveryEnrollment(enrollment.redirectUrl, enrollment.csrfToken);
  }

  /**
   * Shared tail of every successful 2FA verification (email OTP and recovery
   * code): show the "running low on recovery codes" warning once per browser
   * session, otherwise navigate to the post-login destination.
   *
   * @param {object} response verification response (redirect_url + recovery-codes standing)
   * @param {{warnWhenNoneLeft: boolean}} options whether 0 unused codes should warn
   */
  proceedAfterVerifiedLogin(response, { warnWhenNoneLeft }) {
    const redirectUrl =
      (response && response.redirect_url) || window.location.href;
    // The enrollment modal replaces the low-code banner: a user who has to
    // enroll gets a fresh batch instead of a warning about the old one.
    if (response && response.recovery_codes_enrollment_required === true) {
      this.startRecoveryEnrollment(redirectUrl, response.csrf_token);
      return;
    }
    const remaining = response && response.recovery_codes_remaining;
    const threshold =
      (response && response.recovery_codes_low_threshold) ??
      DEFAULT_RECOVERY_CODES_LOW_THRESHOLD;
    // Storage can throw (e.g. site data blocked); the sign-in already completed
    // server-side, so treat that as "not dismissed" and never skip navigation.
    let alreadyDismissed = false;
    try {
      alreadyDismissed =
        sessionStorage.getItem(RECOVERY_CODES_LOW_WARNING_DISMISSED_KEY) === "1";
    } catch (e) {
      alreadyDismissed = false;
    }

    const isLow =
      typeof remaining === "number" &&
      remaining < threshold &&
      (warnWhenNoneLeft || remaining > 0);

    if (isLow && !alreadyDismissed) {
      this.setState({
        ...this.state,
        lowRecoveryCodesWarning: { remaining, redirectUrl },
      });
      return;
    }

    // Real top-level navigation: the backend returns the destination as data so the
    // browser completes any cross-origin hop natively (an XHR could not).
    window.location.href = redirectUrl;
  }

  onContinueAfterLowRecoveryCodes() {
    try {
      sessionStorage.setItem(RECOVERY_CODES_LOW_WARNING_DISMISSED_KEY, "1");
    } catch (e) {
      // Best-effort: the warning may show again this session, but Continue must navigate.
    }
    window.location.href = this.state.lowRecoveryCodesWarning.redirectUrl;
  }

  onUseRecovery() {
    this.setState({
      ...this.state,
      authFlow: FLOW.RECOVERY,
      recoveryCode: "",
      errors: { ...this.state.errors, recovery: "" },
    });
  }

  onBackToOtp() {
    // Drop the abandoned recovery code as we leave the mode so a credential the
    // user chose not to spend is not kept in component state for the rest of the
    // session. A clean field on re-entry is already guaranteed by onUseRecovery();
    // this is about not holding the value, not about what the next render shows.
    this.setState({
      ...this.state,
      authFlow: FLOW.MFA,
      recoveryCode: "",
      errors: { ...this.state.errors, twofactor: "", recovery: "" },
    });
  }

  onValidateEmail(ev) {
    ev.preventDefault();
    let { user_name } = this.state;
    user_name = user_name?.trim();

    if (!user_name || !emailValidator(user_name)) {
      this.setState({
        ...this.state,
        invalid_email_format: true,
        // the format error replaces any previous account lookup result
        account_not_found: false,
        account_verify_error: null,
        errors: { ...this.state.errors, email: "Please enter a valid email address." },
      });
      return false;
    }
    this.setState({ ...this.state, invalid_email_format: false, disableInput: true });

    verifyAccount(user_name, this.props.token).then(
      (payload) => {
        let { response } = payload;

        let error = "";
        if (response.is_active === false) {
          error = `Your user account is currently locked. Please <a href="${this.props.helpAction}">contact support</a> for further assistance.`;
        } else if (
          response.is_active === true &&
          response.is_verified === false
        ) {
          error =
            "Your email has not been verified. Please check your inbox or resend the verification email.";
        }

        this.setState(
          {
            ...this.state,
            user_pic: response.pic,
            user_fullname: response.full_name,
            user_verified: true,
            account_not_found: false,
            account_verify_error: null,
            user_active: response.is_active,
            email_verified: response.is_verified,
            authFlow: response.has_password_set ? FLOW.PASSWORD : FLOW.OTP,
            errors: {
              email: error,
              otp: "",
              password: "",
            },
            disableInput: false,
          },
          function () {
            //Once the state is updated, it's now possible to trigger emitOtpAction.
            //No need to wait for the component to update.
            if (!response.has_password_set && response.is_verified !== false) {
              this.emitOtpAction();
            }
          },
        );
      },
      (error) => {
        let { response, status, message } = error;

        const { type, message: errorMessage } =
          classifyAccountVerifyError(status);

        let newErrors = {};

        newErrors["password"] = "";
        newErrors["email"] = errorMessage;

        this.setState({
          ...this.state,
          user_pic: null,
          user_fullname: null,
          user_verified: false,
          account_not_found: type === ACCOUNT_NOT_FOUND,
          account_verify_error: type === ACCOUNT_NOT_FOUND ? null : type,
          errors: newErrors,
          disableInput: false,
        });
      },
    );
    return true;
  }

  resendVerificationEmail(ev) {
    ev.preventDefault();
    let { user_name } = this.state;
    user_name = user_name?.trim();

    if (!user_name) {
      this.showAlert(
        "Something went wrong while trying to resend the verification email. Please try again later.",
        "error",
      );
      return;
    }

    resendVerificationEmail(user_name, this.props.token).then(
      (payload) => {
        this.showAlert(
          "We've sent you a verification email. Please check your inbox and click the link to verify your account.",
          "success",
        );
      },
      (error) => {
        if (isSessionExpired(error)) {
          this.showAlert(SESSION_EXPIRED_MESSAGE, "error");
          return;
        }
        handleErrorResponse(error, (title, messageLines, type) => {
          const message = (messageLines ?? []).join(", ");
          this.showAlert(`${title}: ${message}`, type);
        });
      },
    );
  }

  handleDelete(ev) {
    ev.preventDefault();
    if (this.isMfaFlow() || this.isPasswordlessFlow()) {
      // A pending 2FA/recovery challenge or passwordless OTP was issued
      // server-side (session state + an unredeemed OTP); invalidate it the
      // same way "Cancel" does instead of leaving it live/restorable until
      // its TTL.
      this.cancelPendingLogin();
    }
    this.setState({
      ...this.state,
      user_name: null,
      user_pic: null,
      user_fullname: null,
      user_verified: false,
      account_not_found: false,
      account_verify_error: null,
      user_active: null,
      email_verified: null,
      authFlow: "password",
      errors: {
        email: "",
        otp: "",
        password: "",
      },
    });
    return false;
  }

  handleClickShowPassword(ev) {
    ev.preventDefault();
    this.setState({ ...this.state, showPassword: !this.state.showPassword });
  }

  handleMouseDownPassword(ev) {
    ev.preventDefault();
  }

  existingUserCanContinue() {
    const { user_active, email_verified } = this.state;
    return user_active !== false && email_verified !== false;
  }

  isMfaFlow() {
    return (
      this.state.authFlow === FLOW.MFA || this.state.authFlow === FLOW.RECOVERY
    );
  }

  isPasswordlessFlow() {
    return this.state.authFlow === FLOW.OTP;
  }

  getSignUpSignInTitle() {
    const { account_not_found } = this.state;

    if (account_not_found && !this.state.invalid_email_format && this.existingUserCanContinue()) {
      return "Create an account for:";
    }
    return "Sign in";
  }

  handleSnackbarClose() {
    this.setState({
      ...this.state,
      notification: {
        message: null,
        severity: "info",
      },
    });
  }

  render() {
    const showTwoFactorForm = this.state.authFlow === FLOW.MFA;
    const showRecoveryForm = this.state.authFlow === FLOW.RECOVERY;
    const isPasswordFlow =
      !showTwoFactorForm &&
      !showRecoveryForm &&
      !this.isMfaFlow() &&
      this.state.user_verified &&
      this.existingUserCanContinue() &&
      this.state.authFlow === FLOW.PASSWORD;
    const isOtpFlow =
      !showTwoFactorForm &&
      !showRecoveryForm &&
      !this.isMfaFlow() &&
      this.state.user_verified &&
      this.existingUserCanContinue() &&
      this.state.authFlow === FLOW.OTP;
    const showDefaultFlow = !showTwoFactorForm && !showRecoveryForm && !isPasswordFlow && !isOtpFlow;
    const createAccountAction = this.props.createAccountAction +
      (this.state.user_name ? `?email=${encodeURIComponent(this.state.user_name)}` : "");

    return (
      <Container
        component="main"
        maxWidth="xs"
        className={styles.main_container}
      >
        <CssBaseline />
        {this.state.recoveryEnrollment && (
          <RecoveryCodeModal
            open
            codes={this.state.recoveryEnrollment.codes}
            email={this.state.user_name}
            appName={this.props.appName}
            busy={this.state.recoveryEnrollment.busy}
            error={this.state.recoveryEnrollment.error}
            onAcknowledge={this.onAcknowledgeRecoveryCodes}
            onRetry={this.onAcknowledgeRecoveryCodes}
            replaced={!!this.state.recoveryEnrollment.replaced}
            onGenerateNew={this.onGenerateNewRecoveryCodes}
          />
        )}
        {this.state.showInfoBanner && (
          <Banner infoBannerContent={this.state.infoBannerContent} />
        )}
        <Container className={styles.login_container}>
          <div className={styles.inner_container}>
            <Typography component="h1" className={styles.app_logo_container}>
              <a href={window.location.href} target="_self">
                <img
                  className={styles.app_logo}
                  alt={this.props.appName}
                  src={this.props.appLogo}
                />
              </a>
            </Typography>
            <Typography component="h1" variant="h5">
              {this.getSignUpSignInTitle()}
              {this.state.user_fullname && (
                <Chip
                  avatar={
                    <Avatar
                      alt={this.state.user_name}
                      src={this.state.user_pic}
                    />
                  }
                  variant="outlined"
                  className={styles.valid_user_name_chip}
                  label={this.state.user_name}
                  // Switching accounts is not allowed while a verification is
                  // in flight (disableInput) - its late response would land on
                  // the password step or navigate somewhere the user already
                  // left - nor once the low recovery-codes warning is pending,
                  // since the sign-in already completed server-side and a
                  // switch would only strand the user beside a stale redirect.
                  onDelete={
                    this.state.lowRecoveryCodesWarning || this.state.disableInput
                      ? undefined
                      : this.handleDelete
                  }
                />
              )}
            </Typography>
            {showTwoFactorForm && !this.state.lowRecoveryCodesWarning && (
              <TwoFactorForm
                otpCode={this.state.twoFactorCode}
                otpError={this.state.errors.twofactor}
                otpLength={this.state.otpLength}
                otpLifetime={this.state.otpLifetime}
                codeVersion={this.state.codeVersion}
                trustDevice={this.state.trustDevice}
                disableInput={this.state.disableInput}
                onTrustDeviceChange={this.onTrustDeviceChange}
                onResend={this.onResend2FA}
                onUseRecovery={this.onUseRecovery}
                onCancel={this.resetToPasswordFlow}
                onCodeChange={this.onTwoFactorCodeChange}
                onVerify={this.onVerify2FA}
              />
            )}
            {showRecoveryForm && !this.state.lowRecoveryCodesWarning && (
              <RecoveryCodeForm
                recoveryCode={this.state.recoveryCode}
                recoveryError={this.state.errors.recovery}
                disableInput={this.state.disableInput}
                onRecoveryCodeChange={this.onRecoveryCodeChange}
                onVerify={this.onVerifyRecovery}
                onBackToOtp={this.onBackToOtp}
                onCancel={this.resetToPasswordFlow}
              />
            )}
            {this.state.lowRecoveryCodesWarning && (
              <div
                role="alert"
                className={recoveryCodesStyles.low_code_warning}
                data-testid="low-recovery-codes-warning"
              >
                <Typography variant="body2">
                  You have {this.state.lowRecoveryCodesWarning.remaining} recovery
                  code{this.state.lowRecoveryCodesWarning.remaining === 1 ? "" : "s"} left.
                  Regenerate them from your profile after signing in to avoid getting
                  locked out.
                </Typography>
                <Button
                  // The verify form that held focus unmounts when the warning
                  // appears; move keyboard focus to the only way forward.
                  autoFocus
                  variant="contained"
                  color="primary"
                  onClick={this.onContinueAfterLowRecoveryCodes}
                  data-testid="continue-after-low-recovery-codes"
                >
                  Continue
                </Button>
              </div>
            )}
            {isPasswordFlow && (
              // proceed to ask for password ( 2nd step )
              <div data-testid="password-form">
                <PasswordInputForm
                  formAction={this.props.formAction}
                  disableInput={this.state.disableInput}
                  showPassword={this.state.showPassword}
                  passwordValue={this.state.user_password}
                  passwordError={this.state.errors.password}
                  userNameValue={this.state.user_name}
                  csrfToken={this.props.token}
                  captchaPublicKey={this.props.captchaPublicKey}
                  forgotPasswordAction={this.props.forgotPasswordAction}
                  loginAttempts={this.props?.loginAttempts}
                  maxLoginFailedAttempts={this.props?.maxLoginFailedAttempts}
                  userIsActive={this.props?.user_is_active}
                  helpAction={this.props.helpAction}
                  onAuthenticate={this.onAuthenticate}
                  onUserPasswordChange={this.onUserPasswordChange}
                  handleClickShowPassword={this.handleClickShowPassword}
                  handleMouseDownPassword={this.handleMouseDownPassword}
                  shouldShowCaptcha={this.shouldShowCaptcha}
                  handleEmitOtpAction={this.handleEmitOtpAction}
                />
                <HelpLinks
                  userName={this.state.user_name}
                  appName={this.props.appName}
                  forgotPasswordAction={this.props.forgotPasswordAction}
                  verifyEmailAction={this.props.verifyEmailAction}
                  helpAction={this.props.helpAction}
                  showEmitOtpAction={false}
                  showForgotPasswordAction={false}
                  showVerifyEmailAction={false}
                  showHelpAction={true}
                  emitOtpAction={this.handleEmitOtpAction}
                />
              </div>
            )}
            {isOtpFlow && (
              // proceed to ask for password ( 2nd step )
              <>
                <OTPInputForm
                  disableInput={this.state.disableInput}
                  formAction={this.props.formAction}
                  otpCode={this.state.otpCode}
                  otpError={this.state.errors.otp}
                  otpLength={this.props.otpLength}
                  otpLifetime={this.state.passwordlessLifetime}
                  codeVersion={this.state.codeVersion}
                  userNameValue={this.state.user_name}
                  csrfToken={this.props.token}
                  captchaPublicKey={this.props.captchaPublicKey}
                  onCodeChange={this.onOTPCodeChange}
                  shouldShowCaptcha={this.shouldShowCaptcha}
                  onReset={this.handleDelete}
                  onAuthenticate={this.onAuthenticate}
                />
                <OTPHelpLinks
                  emitOtpAction={this.handleEmitOtpAction}
                  disableInput={this.state.disableInput}
                />
              </>
            )}
            {showDefaultFlow && (
              <>
                {this.state.allowNativeAuth && (
                  <EmailInputForm
                    value={this.state.user_name ?? ""}
                    disableInput={this.state.disableInput}
                    emailError={this.state.errors.email}
                    onValidateEmail={this.onValidateEmail}
                    onHandleUserNameChange={this.onHandleUserNameChange}
                  />
                )}
                {this.state.errors.email === "" &&
                  this.props.thirdPartyProviders.length > 0 && (
                    <ThirdPartyIdentityProviders
                      thirdPartyProviders={this.props.thirdPartyProviders}
                      formAction={this.props.formAction}
                      disableInput={this.state.disableInput}
                      allowNativeAuth={this.state.allowNativeAuth}
                    />
                  )}
                {
                  // we already had an interaction and got an user error...
                  this.state.errors.email !== "" && (
                    <>
                      {this.state.account_verify_error === SESSION_EXPIRED && (
                        <Button
                          variant="contained"
                          color="primary"
                          title="Reload page"
                          className={styles.apply_button}
                          onClick={() => window.location.reload()}
                        >
                          Reload page
                        </Button>
                      )}
                      {this.state.account_verify_error !== null &&
                        this.state.account_verify_error !== SESSION_EXPIRED &&
                        this.state.account_verify_error !== "too_many_requests" && (
                          <Button
                            variant="contained"
                            color="primary"
                            title="Try again"
                            className={styles.apply_button}
                            disabled={this.state.disableInput}
                            onClick={this.onValidateEmail}
                          >
                            Try again
                          </Button>
                        )}
                      {this.state.account_not_found &&
                        !this.state.invalid_email_format &&
                        this.existingUserCanContinue() && (
                        <EmailErrorActions
                          disableInput={this.state.disableInput}
                          createAccountAction={createAccountAction}
                          emitOtpAction={this.handleEmitOtpAction}
                          onValidateEmail={this.onValidateEmail}
                        />
                      )}
                      {this.state.user_active === true &&
                        this.state.email_verified === false && (
                          <Button
                            variant="contained"
                            color="primary"
                            title="Resend verification email"
                            className={styles.apply_button}
                            onClick={this.resendVerificationEmail}
                          >
                            Resend verification email
                          </Button>
                        )}
                      <HelpLinks
                        userName={this.state.user_name}
                        appName={this.props.appName}
                        forgotPasswordAction={this.props.forgotPasswordAction}
                        verifyEmailAction={this.props.verifyEmailAction}
                        helpAction={this.props.helpAction}
                        showEmitOtpAction={false}
                        showForgotPasswordAction={false}
                        showVerifyEmailAction={false}
                        showHelpAction={true}
                        emitOtpAction={this.handleEmitOtpAction}
                      />
                    </>
                  )
                }
              </>
            )}
            <CustomSnackbar
              message={this.state.notification.message}
              severity={this.state.notification.severity}
              onClose={this.handleSnackbarClose}
            />
          </div>
        </Container>
      </Container>
    );
  }
}

// Or Create your Own theme:
const theme = createTheme({
  palette: {
    primary: {
      main: "#3fa2f7",
    },
  },
  overrides: {
    MuiButton: {
      containedPrimary: {
        color: "white",
        textTransform: "none",
      },
    },
  },
});

export { LoginPage };

const root = document.querySelector("#root");
if (root) {
  ReactDOM.render(
    <MuiThemeProvider theme={theme}>
      <LoginPage {...config} />
    </MuiThemeProvider>,
    root,
  );
}
