import { postRawRequestFull } from "../base_actions";

/**
 * Drops one remembered account from this browser's list.
 * Resolves with the accounts that remain.
 */
export const removeAccount = (endpoint, token, id) =>
  postRawRequestFull(endpoint)(
    { id },
    { "X-CSRF-TOKEN": token, Accept: "application/json" }
  ).then(({ response }) => response.accounts);
