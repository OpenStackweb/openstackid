import React, { useEffect, useRef, useState } from "react";
import ReactDOM from "react-dom";
import CssBaseline from "@material-ui/core/CssBaseline";
import AssignmentIndOutlined from "@material-ui/icons/AssignmentIndOutlined";
import Cancel from "@material-ui/icons/Cancel";
import CheckCircle from "@material-ui/icons/CheckCircle";
import LockOutlined from "@material-ui/icons/LockOutlined";
import RadioButtonUnchecked from "@material-ui/icons/RadioButtonUnchecked";
import VisibilityOutlined from "@material-ui/icons/VisibilityOutlined";
import VisibilityOffOutlined from "@material-ui/icons/VisibilityOffOutlined";
import Swal from "sweetalert2";
import {MuiThemeProvider, createTheme} from "@material-ui/core/styles";
import {useFormik} from "formik";
import {object} from "yup";
import Banner from "../components/banner/banner";
import { TurnstileCaptcha, useTurnstileCaptcha } from "../components/turnstile_captcha";

import styles from "./reset_password.module.scss";
import {buildPasswordValidationSchema} from "../validator";

/**
 * The live checklist under the password fields. Each rule mirrors one clause of
 * auth.password_shape_pattern plus the length bounds; the submit button still
 * gates on the full validation schema, which is the server's pattern.
 */
export const buildPasswordRequirements = (passwordPolicy, password = "") => {
  const specials = [...(passwordPolicy.allowed_special_characters_text || "")];
  return [
    {
      key: "length",
      label: `${passwordPolicy.min_length}–${passwordPolicy.max_length} characters`,
      met: password.length >= passwordPolicy.min_length && password.length <= passwordPolicy.max_length,
    },
    { key: "number", label: "One number", met: /[0-9]/.test(password) },
    { key: "uppercase", label: "Uppercase letter", met: /[A-Z]/.test(password) },
    { key: "special", label: "Special character", met: specials.some((c) => password.includes(c)) },
    { key: "lowercase", label: "Lowercase letter", met: /[a-z]/.test(password) },
  ];
};

const ResetPasswordPage = ({
  appLogo,
  captchaPublicKey,
  csrfToken,
  token,
  infoBannerContent,
  initialValues,
  passwordPolicy,
  resetPasswordAction,
  resetPasswordError,
  sessionStatus,
  showInfoBanner,
  submitButtonText,
}) => {

  const formEl = useRef(null);
  const captcha = useTurnstileCaptcha(captchaPublicKey);
  const [showPassword, setShowPassword] = useState(false);

  useEffect(() => {
    if (resetPasswordError) {
      Swal("Something went wrong!", resetPasswordError, "error");
    } else if (sessionStatus) {
      Swal(sessionStatus);
    }
  }, [resetPasswordError, sessionStatus]);

  const doHtmlFormPost = () => {
    formEl.current.submit();
  };

  const formik = useFormik({
    initialValues: initialValues,
    validationSchema: object({
      ...buildPasswordValidationSchema(passwordPolicy, true)
    }),
    onSubmit: () => {
      if (!captcha.ensureToken()) {
        return;
      }
      doHtmlFormPost();
    },
  });

  const password = formik.values.password || "";
  const confirmation = formik.values.password_confirmation || "";
  const requirements = buildPasswordRequirements(passwordPolicy, password);
  const requirementsMet = requirements.every((r) => r.met);
  // State shows only once something was typed into confirm.
  const matchState = !confirmation ? "empty" : (password && confirmation === password ? "match" : "mismatch");
  // The checklist explains the failures it covers as they happen; a failure it cannot
  // show (an invalid character, for one) is spelled out under the field.
  const passwordError = formik.errors.password && requirementsMet ? formik.errors.password : null;
  const passwordInvalid = Boolean(passwordError || (formik.touched.password && formik.errors.password));
  const submitDisabled = !requirementsMet || Boolean(formik.errors.password) || matchState !== "match";

  return (
    <main className={styles.page}>
      <CssBaseline />
      {showInfoBanner && <Banner infoBannerContent={infoBannerContent} />}
      <div className={styles.logo}>
        <a href='/auth/login' target='_self'>
          <img className={styles.app_logo} alt="FNid" src={appLogo} />
        </a>
      </div>
      <form
          onSubmit={formik.handleSubmit}
          ref={formEl}
          method="post"
          action={resetPasswordAction}
          target="_self"
          noValidate
      >
        <div className={styles.card}>
          <h1 className={styles.title}>Set a new password.</h1>
          <p className={styles.subtitle}>Resetting the password for the FNid below.</p>

          <div className={styles.fnid}>
            <span className={styles.fnid_icon} aria-hidden="true"><AssignmentIndOutlined fontSize="inherit" /></span>
            <span className={styles.fnid_value}><span className={styles.sr_only}>FNid: </span>{formik.values.email}</span>
            <span className={styles.fnid_lock} aria-hidden="true"><LockOutlined fontSize="inherit" /></span>
          </div>

          <div className={styles.field}>
            <label htmlFor="password" className={styles.label}>New password</label>
            <div className={styles.input_wrap}>
              <input
                  id="password"
                  name="password"
                  type={showPassword ? "text" : "password"}
                  className={styles.input}
                  placeholder="Enter a new password"
                  autoComplete="new-password"
                  maxLength={passwordPolicy.max_length}
                  value={password}
                  onChange={formik.handleChange}
                  onBlur={formik.handleBlur}
                  aria-invalid={passwordInvalid}
                  aria-describedby={passwordError ? "password_requirements password_error" : "password_requirements"}
              />
              <button
                  type="button"
                  className={styles.toggle}
                  onClick={() => setShowPassword(!showPassword)}
                  aria-label={showPassword ? "Hide password" : "Show password"}
              >
                {showPassword ? <VisibilityOffOutlined fontSize="inherit" /> : <VisibilityOutlined fontSize="inherit" />}
              </button>
            </div>
            {passwordError && <p id="password_error" className={styles.field_error}>{passwordError}</p>}
          </div>

          <div className={styles.field_confirm}>
            <label htmlFor="password_confirmation" className={styles.label}>Confirm password</label>
            <div className={styles.input_wrap}>
              <input
                  id="password_confirmation"
                  name="password_confirmation"
                  type="password"
                  className={styles.input}
                  placeholder="Re-enter the password"
                  autoComplete="new-password"
                  maxLength={passwordPolicy.max_length}
                  value={confirmation}
                  onChange={formik.handleChange}
                  onBlur={formik.handleBlur}
                  aria-invalid={matchState === "mismatch"}
              />
              <span
                  className={`${styles.match} ${matchState === "match" ? styles.match_ok : ""} ${matchState === "mismatch" ? styles.match_bad : ""}`}
                  aria-hidden="true"
                  data-state={matchState}
              >
                {matchState === "match" ? <CheckCircle fontSize="inherit" />
                    : matchState === "mismatch" ? <Cancel fontSize="inherit" />
                        : <RadioButtonUnchecked fontSize="inherit" />}
              </span>
            </div>
            <span className={styles.sr_only} aria-live="polite">
              {matchState === "match" ? "Passwords match" : matchState === "mismatch" ? "Passwords do not match" : ""}
            </span>
          </div>

          <div className={styles.requirements} id="password_requirements">
            <p className={styles.requirements_title}>Your password must include:</p>
            <ul>
              {requirements.map((r) => (
                  <li key={r.key} className={r.met ? styles.met : undefined} data-met={r.met}>
                    <span className={styles.requirement_icon} aria-hidden="true">
                      {r.met ? <CheckCircle fontSize="inherit" /> : <RadioButtonUnchecked fontSize="inherit" />}
                    </span>
                    {r.label}
                    <span className={styles.sr_only}>{r.met ? ", done" : ", not yet"}</span>
                  </li>
              ))}
            </ul>
            <p className={styles.allowed}>
              Allowed: {[...(passwordPolicy.allowed_special_characters_text || "")].join(" ")}
            </p>
          </div>

          <TurnstileCaptcha
            captcha={captcha}
            className={styles.turnstile}
            errorClassName={styles.error_label}
          />
          <button type="submit" className={styles.submit} disabled={submitDisabled}>
            {submitButtonText}
          </button>
        </div>
        <input type="hidden" value={csrfToken} id="_token" name="_token"/>
        <input type="hidden" value={initialValues.email} name="email"/>
        <input type="hidden" name="token" value={token}/>
      </form>
      <p className={styles.help}>Need help? <a href="mailto:support@fntech.com">support@fntech.com</a></p>
    </main>
  );
};

const theme = createTheme({
  palette: {
    primary: {
      main: "#3fa2f7",
    },
    background: {
      default: "#FAFAF7",
    },
  },
});

export { ResetPasswordPage };

const root = document.querySelector("#root");
if (root) {
  ReactDOM.render(
    <MuiThemeProvider theme={theme}>
      <ResetPasswordPage {...config} />
    </MuiThemeProvider>,
    root
  );
}
