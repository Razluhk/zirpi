/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What a click on a file does when the invoice view does not take it.
 */

import { getFileActions } from '@nextcloud/files'

/**
 * @param {object} action a file action
 * @param {object} context what Files hands to it
 * @return {boolean} whether it takes the file; one that fails does not, as in Files
 */
function applies(action, context) {
	try {
		return action.enabled?.(context) ?? true
	} catch {
		return false
	}
}

/**
 * The default action Files would take without ours: of all that apply to the
 * file, the one with the lowest order.
 *
 * @param {object} context what Files hands to a file action
 * @param {string} ownId the action to leave out
 * @return {object|undefined} the file action, undefined when there is none
 */
export function otherDefault(context, ownId) {
	return getFileActions()
		.filter((action) => action.id !== ownId && action.default !== undefined && applies(action, context))
		.sort((a, b) => (a.order || 0) - (b.order || 0))[0]
}
