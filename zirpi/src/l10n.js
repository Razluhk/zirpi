/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t as translate } from '@nextcloud/l10n'

/**
 * A text in the user's language, as plain text.
 *
 * Every text of this app is set as a text node or an attribute, never as
 * HTML. So nothing is escaped here (an ampersand in a file name would be read
 * out as "&amp;"), and nothing is sanitized, which keeps the HTML sanitizer
 * out of the script (see shims/dompurify.js). Never use the result as HTML.
 *
 * @param {string} appId the app the text belongs to
 * @param {string} text the English source text
 * @param {object} [vars] values for the {placeholders}
 * @return {string} the translated text
 */
export function t(appId, text, vars) {
	return translate(appId, text, vars, undefined, { escape: false, sanitize: false })
}
