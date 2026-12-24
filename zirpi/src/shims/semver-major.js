/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Stands in for semver/functions/major in the bundle. @nextcloud/event-bus
 * compares two versions with it, only to warn about different ones.
 *
 * @param {string} version a version that valid() accepted
 * @return {number} its first number
 */
export default function major(version) {
	return Number.parseInt(version, 10)
}
