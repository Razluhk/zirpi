/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ANSWER_TTL_MS, createAnswerStore, MAX_ANSWERS } from '../../src/answerStore.js'

/**
 * Creates a fake storage built on a Map.
 *
 * @return {{getItem: function(string): (string|null), setItem: function(string, string): void, _map: Map}}
 */
function createFakeStorage() {
	const map = new Map()
	return {
		getItem(key) {
			return map.has(key) ? map.get(key) : null
		},
		setItem(key, value) {
			map.set(key, value)
		},
		_map: map,
	}
}

describe('answerStore', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		vi.setSystemTime(0)
	})

	afterEach(() => vi.useRealTimers())

	it('a second store with the same name and storage returns the format added by the first', () => {
		const storage = createFakeStorage()
		const store1 = createAnswerStore('test', storage)
		store1.add([['key1', 'format1']])
		const store2 = createAnswerStore('test', storage)
		expect(store2.get('key1')).toBe('format1')
	})

	it('a store with another name returns undefined', () => {
		const storage = createFakeStorage()
		const store1 = createAnswerStore('name1', storage)
		store1.add([['key1', 'format1']])
		const store2 = createAnswerStore('name2', storage)
		expect(store2.get('key1')).toBeUndefined()
	})

	it('after ANSWER_TTL_MS get returns undefined, one ms before it still returns the format', () => {
		const storage = createFakeStorage()
		const store = createAnswerStore('test', storage)
		store.add([['key1', 'format1']])
		vi.advanceTimersByTime(ANSWER_TTL_MS - 1)
		expect(store.get('key1')).toBe('format1')
		vi.advanceTimersByTime(1)
		expect(store.get('key1')).toBeUndefined()
	})

	it('broken JSON, {} and invalid entries give undefined and do not throw', () => {
		const storage1 = createFakeStorage()
		storage1._map.set('test', 'not json')
		const store1 = createAnswerStore('test', storage1)
		expect(store1.get('anything')).toBeUndefined()

		const storage2 = createFakeStorage()
		storage2._map.set('test', '{}')
		const store2 = createAnswerStore('test', storage2)
		expect(store2.get('anything')).toBeUndefined()

		const storage3 = createFakeStorage()
		storage3._map.set('test', '[[1,2],["a","cii"]]')
		const store3 = createAnswerStore('test', storage3)
		expect(store3.get('a')).toBeUndefined()
		expect(store3.get('anything')).toBeUndefined()
	})

	it('a storage whose getItem and setItem throw still works in memory', () => {
		const throwingStorage = {
			getItem() {
				throw new Error('blocked')
			},
			setItem() {
				throw new Error('blocked')
			},
		}
		const store = createAnswerStore('test', throwingStorage)
		store.add([['key1', 'format1']])
		expect(store.get('key1')).toBe('format1')
	})

	it('MAX_ANSWERS + 1 entries: the first is gone, the last is kept', () => {
		const storage = createFakeStorage()
		const store = createAnswerStore('test', storage)
		const entries = []
		for (let i = 0; i <= MAX_ANSWERS; i++) {
			entries.push(['key' + i, 'format' + i])
		}
		store.add(entries)
		expect(store.get('key0')).toBeUndefined()
		expect(store.get('key' + MAX_ANSWERS)).toBe('format' + MAX_ANSWERS)
	})

	it('storage null works in memory', () => {
		const store = createAnswerStore('test', null)
		store.add([['key1', 'format1']])
		expect(store.get('key1')).toBe('format1')
		expect(store.get('key2')).toBeUndefined()
	})
})
