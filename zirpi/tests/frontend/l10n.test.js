/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Texts are plain text, and what the bundle leaves out for that.
 */

import { register, unregister } from '@nextcloud/l10n'
import { readFileSync } from 'node:fs'
import realMajor from 'semver/functions/major.js'
import realValid from 'semver/functions/valid.js'
import { afterEach, describe, expect, it } from 'vitest'
import { t } from '../../src/l10n.js'
import noSanitizer from '../../src/shims/dompurify.js'
import major from '../../src/shims/semver-major.js'
import valid from '../../src/shims/semver-valid.js'

describe('t', () => {
	afterEach(() => unregister('zirpi'))

	it('translates and fills in the values as they are', () => {
		register('zirpi', { 'E-invoice {name}': 'E-Rechnung {name}' })
		expect(t('zirpi', 'E-invoice {name}', { name: 'M&S <1>.xml' })).toBe('E-Rechnung M&S <1>.xml')
		expect(t('zirpi', '{done} of {total} copied', { done: 0, total: 4 })).toBe('0 of 4 copied')
	})

	it('leaves a text without values alone', () => {
		expect(t('zirpi', 'Totals & payment')).toBe('Totals & payment')
	})
})

describe('the stand-ins of the bundle', () => {
	it('refuse to pass a text off as sanitized', () => {
		expect(() => noSanitizer.sanitize('<b>x</b>')).toThrow('no HTML sanitizer')
	})

	it('read versions as semver does', () => {
		for (const version of ['3.3.3', '10.0.1', '4.0.0-beta.2', '4.0.0+build.5', '3.3', '', 'x', undefined]) {
			expect(valid(version) === null, String(version)).toBe(realValid(version) === null)
			if (valid(version) !== null) {
				expect(major(version)).toBe(realMajor(version))
			}
		}
	})

	it('took the place of the packages in the built script', () => {
		const licences = readFileSync(new URL('../../js/main.js.license', import.meta.url), 'utf8')
		expect(licences).toContain('@nextcloud/l10n ')
		expect(licences).not.toMatch(/^(dompurify|semver) /m)
	})
})
