/*!
 * SPDX-FileCopyrightText: 2026 Chris Funk
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The one answer of the server that the transfer, the copy button and the
 * export button share.
 */

import { generateUrl } from '@nextcloud/router'
import { fetchAnswer } from '../copy.js'
import { summaryPath } from '../paths.js'

/**
 * The summary of the open invoice. Once it has arrived it is kept for this
 * version of the file, so it is there already when a button is pressed. An
 * answer for a file whose version is not known is not kept.
 *
 * @param {object} view the viewer component
 * @return {Promise<{text: string, transfers: (Array|undefined), table: (string|undefined)}>} see fetchAnswer()
 */
export async function summaryAnswer(view) {
	const path = summaryPath(view.fileid, view.etag)
	if (view.summary?.path === path) {
		return view.summary.answer
	}
	const answer = await fetchAnswer(generateUrl(path))
	if (view.etag) {
		view.summary = { path, answer }
	}
	return answer
}
