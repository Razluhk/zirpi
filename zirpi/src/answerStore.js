/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** How long an answer is used without asking the server again. */
export const ANSWER_TTL_MS = 3600000

/** More than anyone scrolls past; keeps the entry in the storage small. */
export const MAX_ANSWERS = 1000

/**
 * Returns the session storage of the current tab, or null when it is not
 * available (reading it can throw when storage is blocked).
 *
 * @return {Storage|null}
 */
function tabStorage() {
	try {
		return globalThis.window?.sessionStorage ?? null
	} catch {
		return null
	}
}

/**
 * Remembers what the server said about files for as long as the tab is open,
 * so that loading the page again does not ask about the same files. A server
 * without a memory cache would look into every one of them again.
 *
 * The storage is a convenience only: when it is blocked, full or holds
 * something else, the answers live in memory until the page is left.
 *
 * @param {string} name the storage key
 * @param {Storage|null} storage the storage to use, or null for memory only
 * @return {{get: function(string): (string|undefined), add: function(Array): void}}
 */
export function createAnswerStore(name, storage = tabStorage()) {
	/** @type {Map<string, [string, number]>} */
	const map = new Map()
	/** @type {boolean} */
	let loaded = false

	/**
	 * Loads the answers from storage into the map, once.
	 *
	 * @return {void}
	 */
	function load() {
		if (loaded) {
			return
		}
		loaded = true
		if (storage === null) {
			return
		}
		try {
			const raw = storage.getItem(name)
			if (raw === null) {
				return
			}
			const parsed = JSON.parse(raw)
			if (!Array.isArray(parsed)) {
				return
			}
			for (const entry of parsed) {
				if (
					Array.isArray(entry)
					&& entry.length === 3
					&& typeof entry[0] === 'string'
					&& typeof entry[1] === 'string'
					&& Number.isFinite(entry[2])
				) {
					map.set(entry[0], [entry[1], entry[2]])
				}
			}
		} catch {
			// Blocked or not ours: start empty.
		}
	}

	/**
	 * Gets the format for the given key, or undefined when unknown,
	 * expired, or in the future.
	 *
	 * @param {string} key the answer key
	 * @return {string|undefined} the format
	 */
	function get(key) {
		load()
		const entry = map.get(key)
		if (entry === undefined) {
			return undefined
		}
		const now = Date.now()
		if (now - entry[1] >= ANSWER_TTL_MS || entry[1] > now) {
			return undefined
		}
		return entry[0]
	}

	/**
	 * Adds entries to the store, dropping expired and oldest ones.
	 *
	 * @param {Array<[string, string]>} entries the entries to add
	 * @return {void}
	 */
	function add(entries) {
		load()
		if (entries.length === 0) {
			return
		}
		const now = Date.now()
		for (const [key, format] of entries) {
			map.delete(key)
			map.set(key, [format, now])
		}
		// Drop expired entries
		for (const [key, entry] of map) {
			if (now - entry[1] >= ANSWER_TTL_MS || entry[1] > now) {
				map.delete(key)
			}
		}
		// The map is in the order of adding: the oldest come first.
		for (const key of [...map.keys()].slice(0, Math.max(0, map.size - MAX_ANSWERS))) {
			map.delete(key)
		}
		// Persist
		if (storage !== null) {
			try {
				const data = []
				for (const [key, entry] of map) {
					data.push([key, entry[0], entry[1]])
				}
				storage.setItem(name, JSON.stringify(data))
			} catch {
				// Blocked or full: kept in memory only.
			}
		}
	}

	return { get, add }
}
