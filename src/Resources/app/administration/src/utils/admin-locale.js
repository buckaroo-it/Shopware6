/** Locale of the Administration, e.g. "de-DE" */
export function getAdminLocale(i18n) {
    const locale = i18n?.locale;
    const value = typeof locale === 'string' ? locale : locale?.value;

    return value || 'en-GB';
}
