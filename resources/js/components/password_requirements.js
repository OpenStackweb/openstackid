/**
 * The live checklist under the password fields of the FNid pages (reset password, sign up).
 * Each rule mirrors one clause of auth.password_shape_pattern plus the length bounds; the
 * pages still gate their submit button on the full validation schema, which is the
 * server's pattern.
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

/**
 * Derives what the password fields show from the form state: the checklist, the confirm
 * field's match indicator, the error under the password field and the submit gate.
 */
export const passwordFieldState = (passwordPolicy, formik) => {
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
  const passwordReady = requirementsMet && !formik.errors.password && matchState === "match";
  return { password, confirmation, requirements, matchState, passwordError, passwordInvalid, passwordReady };
};
