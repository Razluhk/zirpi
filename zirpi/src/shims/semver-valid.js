/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Stands in for semver/functions/valid in the bundle, see semver-major.js.
 *
 * @param {string} version what an event bus calls its version
 * @return {string|null} the version, null if it is none
 */
export default function valid(version) {
	return typeof version === 'string' && /^\d+\.\d+\.\d+(?:[-+][\w.+-]+)?$/.test(version) ? version : null
}
