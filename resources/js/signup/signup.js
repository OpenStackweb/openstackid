import React, { useEffect, useRef, useState } from "react";
import ReactDOM from "react-dom";
import CssBaseline from "@material-ui/core/CssBaseline";
import Cancel from "@material-ui/icons/Cancel";
import CheckCircle from "@material-ui/icons/CheckCircle";
import KeyboardArrowDown from "@material-ui/icons/KeyboardArrowDown";
import RadioButtonUnchecked from "@material-ui/icons/RadioButtonUnchecked";
import VisibilityOutlined from "@material-ui/icons/VisibilityOutlined";
import VisibilityOffOutlined from "@material-ui/icons/VisibilityOffOutlined";
import Autocomplete from "@material-ui/lab/Autocomplete";
import Swal from "sweetalert2";
import {MuiThemeProvider, createTheme} from "@material-ui/core/styles";
import {useFormik} from "formik";
import { object, string } from "yup";
import Banner from "../components/banner/banner";
import {buildPasswordValidationSchema} from "../validator";
import {passwordFieldState} from "../components/password_requirements";
import { TurnstileCaptcha, useTurnstileCaptcha } from "../components/turnstile_captcha";

import styles from "./signup.module.scss";

const buildValidationSchema = (passwordPolicy) =>
  object({
    first_name: string("Enter your first name").required("First name is required"),
    last_name: string("Enter your last name").required("Last name is required"),
    email: string("Enter your email")
      .email("Enter a valid email")
      .required("Email is required"),
    country_iso_code: string("Select a country").required("Country is required"),
    ...buildPasswordValidationSchema(passwordPolicy, true)
  });

const SignUpPage = ({
  appLogo,
  captchaPublicKey,
  clientId,
  codeOfConductUrl,
  countries,
  csrfToken,
  infoBannerContent,
  initialValues,
  passwordPolicy,
  privacyPolicyUrl,
  redirectUri,
  showInfoBanner,
  signInAction,
  signUpAction,
  signUpError,
  tenantName,
  termsOfServiceUrl,
}) => {
  const formEl = useRef(null);
  const captcha = useTurnstileCaptcha(captchaPublicKey);
  const [showPassword, setShowPassword] = useState(false);

  useEffect(() => {
    if (signUpError) {
      Swal("Something went wrong!", signUpError, "error");
    }
  }, [signUpError]);

  const doHtmlFormPost = () => {
    formEl.current.submit();
  };

  const formik = useFormik({
    initialValues: initialValues,
    validationSchema: buildValidationSchema(passwordPolicy),
    validate: (values) => {
      const errors = {};
      if (codeOfConductUrl && !values.agree_code_of_conduct) {
        errors.agree_code_of_conduct =
          "You must agree to the Community Code of Conduct";
      }
      return errors;
    },
    onSubmit: () => {
      if (!captcha.ensureToken()) {
        return;
      }
      doHtmlFormPost();
    },
  });

  const {
    password, confirmation, requirements, matchState, passwordError, passwordInvalid, passwordReady,
  } = passwordFieldState(passwordPolicy, formik);

  const fieldError = (name) => (formik.touched[name] && formik.errors[name]) || null;
  const selectedCountry = countries.find((c) => c.value === formik.values.country_iso_code) || null;

  const textField = ({ name, label, type = "text", autoComplete, className, placeholder, maxLength, autoFocus }) => {
    const error = fieldError(name);
    return (
      <div className={styles.field}>
        <label htmlFor={name} className={styles.label}>{label}</label>
        <input
            id={name}
            name={name}
            type={type}
            className={`${styles.input} ${className}`}
            placeholder={placeholder}
            autoComplete={autoComplete}
            autoFocus={autoFocus}
            maxLength={maxLength}
            value={formik.values[name]}
            onChange={formik.handleChange}
            onBlur={formik.handleBlur}
            aria-invalid={Boolean(error)}
            aria-describedby={error ? `${name}_error` : undefined}
        />
        {error && <p id={`${name}_error`} className={styles.field_error} data-field-error>{error}</p>}
      </div>
    );
  };

  const legalLinks = [
    termsOfServiceUrl && <a key="terms" href={termsOfServiceUrl} target="_blank" rel="noopener noreferrer">terms</a>,
    privacyPolicyUrl && <a key="privacy" href={privacyPolicyUrl} target="_blank" rel="noopener noreferrer">privacy policy</a>,
  ].filter(Boolean);

  const countryError = fieldError("country_iso_code");
  const consentError = formik.touched.agree_code_of_conduct && formik.errors.agree_code_of_conduct;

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
          action={signUpAction}
          target="_self"
          noValidate
      >
        <div className={styles.card}>
          <h1 className={styles.title}>Create your FNid.</h1>
          <p className={styles.subtitle}>One identity for every FNTECH event you attend.</p>

          <div className={styles.name_row}>
            {textField({ name: "first_name", label: "First name", autoComplete: "given-name", className: styles.input_text, maxLength: 100, autoFocus: true })}
            {textField({ name: "last_name", label: "Last name", autoComplete: "family-name", className: styles.input_text, maxLength: 100 })}
          </div>

          {textField({ name: "email", label: "Email", type: "email", autoComplete: "email", className: styles.input_plain, placeholder: "you@example.com", maxLength: 255 })}

          <div className={styles.field}>
            <label htmlFor="country_iso_code" className={styles.label}>Country</label>
            <Autocomplete
                id="country_iso_code"
                options={countries}
                autoHighlight
                classes={{ paper: styles.country_paper, option: styles.country_option }}
                getOptionLabel={(option) => option.text || ""}
                getOptionSelected={(option, value) => option.value === value.value}
                renderOption={(option) => <span data-value={option.value}>{option.text}</span>}
                value={selectedCountry}
                onChange={(_, selected) => {
                  formik.setFieldValue("country_iso_code", selected ? selected.value : "");
                }}
                onBlur={() => formik.setFieldTouched("country_iso_code", true)}
                renderInput={(params) => (
                    <div ref={params.InputProps.ref} className={styles.input_wrap}>
                      <input
                          {...params.inputProps}
                          type="text"
                          className={`${styles.input} ${styles.country_input}`}
                          placeholder="Select a country"
                          autoComplete="off"
                          aria-invalid={Boolean(countryError)}
                          aria-describedby={countryError ? "country_iso_code_error" : undefined}
                      />
                      <span className={styles.chevron} aria-hidden="true"><KeyboardArrowDown fontSize="inherit" /></span>
                    </div>
                )}
            />
            <input type="hidden" name="country_iso_code" value={formik.values.country_iso_code} />
            {countryError && <p id="country_iso_code_error" className={styles.field_error} data-field-error>{countryError}</p>}
          </div>

          <div className={styles.field}>
            <label htmlFor="password" className={styles.label}>Password</label>
            <div className={styles.input_wrap}>
              <input
                  id="password"
                  name="password"
                  type={showPassword ? "text" : "password"}
                  className={styles.input}
                  placeholder="Choose a password"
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
            {passwordError && <p id="password_error" className={styles.field_error} data-field-error>{passwordError}</p>}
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

          {codeOfConductUrl && (
              <>
                <label className={styles.consent}>
                  <input
                      type="checkbox"
                      id="agree_code_of_conduct"
                      name="agree_code_of_conduct"
                      value="true"
                      checked={Boolean(formik.values.agree_code_of_conduct)}
                      onChange={formik.handleChange}
                  />
                  <span>
                    I agree to the{" "}
                    <a href={codeOfConductUrl} target="_blank" rel="noopener noreferrer">
                      {tenantName} Community Code of Conduct
                    </a>
                  </span>
                </label>
                {consentError && <p className={`${styles.field_error} ${styles.consent_error}`} data-field-error>{consentError}</p>}
              </>
          )}

          <TurnstileCaptcha
              captcha={captcha}
              className={styles.turnstile}
              errorClassName={styles.error_label}
          />
          <button type="submit" className={styles.submit} disabled={!passwordReady}>
            Create FNid
          </button>

          {legalLinks.length > 0 && (
              <p className={styles.terms}>
                By creating an FNid, you agree to our{" "}
                {legalLinks.length === 2 ? <>{legalLinks[0]} and {legalLinks[1]}</> : legalLinks[0]}.
              </p>
          )}
        </div>
        <input type="hidden" value={csrfToken} id="_token" name="_token" />
        {clientId && (
          <input type="hidden" id="client_id" name="client_id" value={clientId} />
        )}
        {redirectUri && (
          <input type="hidden" id="redirect_uri" name="redirect_uri" value={redirectUri} />
        )}
      </form>
      <p className={styles.signin}>
        Already have an FNid? <a target="_self" href={signInAction}>Sign in</a>
      </p>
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

export { SignUpPage };

const root = document.querySelector("#root");
if (root) {
  ReactDOM.render(
    <MuiThemeProvider theme={theme}>
      <SignUpPage {...config} />
    </MuiThemeProvider>,
    root
  );
}
