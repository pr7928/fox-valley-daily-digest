/**
 * Fox Valley Daily Digest — site configuration
 *
 * FormSubmit.co delivers comment-form submissions to OWNER_EMAIL.
 * The first time someone submits the live form, FormSubmit sends a
 * one-time activation email to that inbox. Open it and confirm the
 * address before comments will start arriving.
 *
 * To use a different inbox later, update both FORM_ENDPOINT and
 * OWNER_EMAIL. Leave FORM_ENDPOINT empty to fall back to a mailto: link.
 */
window.FV_CONFIG = {
  FORM_ENDPOINT: "https://formsubmit.co/ajax/foxvalleydailydigest@gmail.com",
  OWNER_EMAIL: "foxvalleydailydigest@gmail.com",
  FORM_SUBJECT: "Fox Valley Daily Digest — reader comment",
  /* Set this to your public site origin when you publish (used in docs / future meta). */
  SITE_URL: "https://faithful-olivedrab-duck-36.hostingersite.com/"
};
