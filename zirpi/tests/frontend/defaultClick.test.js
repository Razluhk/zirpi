/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What a click on a file does when the invoice view does not take it.
 */

import { describe, expect, it, vi } from 'vitest'
import { otherDefault } from '../../src/defaultClick.js'

const mocks = vi.hoisted(() => ({ actions: [] }))

vi.mock('@nextcloud/files', () => ({ getFileActions: () => mocks.actions }))

describe('otherDefault', () => {
	it('takes the default action with the lowest order', () => {
		mocks.actions = [
			{ id: 'a', order: 5, default: 'default', enabled: () => true },
			{ id: 'b', order: -1, default: 'default', enabled: () => true },
			{ id: 'c', default: 'default', enabled: () => true },
		]
		const result = otherDefault({}, undefined)
		expect(result.id).toBe('b')
	})

	it('leaves out ownId, and actions without a default property', () => {
		mocks.actions = [
			{ id: 'zirpi:view', order: -100, default: 'default' },
			{ id: 'menu', order: -50 },
			{ id: 'text', order: 0, default: 'default' },
		]
		const result = otherDefault({}, 'zirpi:view')
		expect(result.id).toBe('text')
	})

	it('an action without enabled applies; one whose enabled returns false does not', () => {
		mocks.actions = [
			{ id: 'noEnabled', order: 1, default: 'default' },
			{ id: 'disabled', order: 0, default: 'default', enabled: () => false },
		]
		const result = otherDefault({}, undefined)
		expect(result.id).toBe('noEnabled')
	})

	it('an action whose enabled throws does not apply, the next one is taken', () => {
		mocks.actions = [
			{ id: 'throws', order: 0, default: 'default', enabled: () => { throw new Error('boom') } },
			{ id: 'ok', order: 1, default: 'default', enabled: () => true },
		]
		const result = otherDefault({}, undefined)
		expect(result.id).toBe('ok')
	})

	it('enabled gets the context it was called with; and the result is undefined when mocks.actions is empty', () => {
		const context = { nodes: ['file.txt'] }
		let received = null
		mocks.actions = [
			{
				id: 'check',
				order: 0,
				default: 'default',
				enabled: (ctx) => {
					received = ctx
					return true
				},
			},
		]
		const result = otherDefault(context, undefined)
		expect(received).toBe(context)
		expect(result.id).toBe('check')
		mocks.actions = []
		expect(otherDefault(context, undefined)).toBeUndefined()
	})
})
