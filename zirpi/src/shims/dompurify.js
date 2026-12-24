/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Stands in for DOMPurify in the bundle. @nextcloud/l10n calls it for texts
 * that are used as HTML; this app asks for plain text only (l10n.js).
 * Whoever calls it after all gets an error, never an unsanitized text.
 */
export default {
	sanitize() {
		throw new Error('zirpi: no HTML sanitizer in this bundle, use t() of src/l10n.js')
	},
}
