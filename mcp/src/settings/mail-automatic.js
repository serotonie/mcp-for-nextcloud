/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
	'use strict'
	const form = document.getElementById('mcp-mail-automatic-form')
	const list = document.getElementById('mcp-mail-automatic-list')
	const status = document.getElementById('mcp-mail-automatic-status')
	const save = document.getElementById('mcp-mail-automatic-save')
	const clear = document.getElementById('mcp-mail-automatic-clear')
	if (!form || !list || !status || !save || !clear) return

	const labels = {
		seen: t('mcp', 'Mark read or unread'),
		flagged: t('mcp', 'Set or remove the flag'),
		move: t('mcp', 'Move messages'),
		draft: t('mcp', 'Create drafts'),
	}
	const url = OC.generateUrl('/apps/mcp/api/my/mail-automatic')
	let rows = []

	async function load() {
		save.disabled = true
		status.textContent = t('mcp', 'Loading…')
		try {
			const response = await fetch(url, { headers: { Accept: 'application/json', requesttoken: OC.requestToken } })
			if (!response.ok) throw new Error(String(response.status))
			const data = await response.json()
			const remaining = new Set(data.rules.map((rule) => `${rule.account}:${rule.folder}`))
			rows = []
			list.replaceChildren()
			for (const account of data.accounts) {
				const heading = document.createElement('h3')
				heading.textContent = `${account.name} (${account.email})`
				list.append(heading)
				for (const folder of account.folders) {
					const key = `${account.id}:${folder.id}`
					const rule = data.rules.find((item) => item.account === account.id && item.folder === folder.id
						&& item.name === folder.name && item.delimiter === folder.delimiter
						&& item.email === account.email && item.owner === account.owner)
					if (rule) remaining.delete(key)
					const group = document.createElement('fieldset')
					const legend = document.createElement('legend')
					legend.textContent = folder.name
					group.append(legend)
					const inputs = {}
					for (const [operation, labelText] of Object.entries(labels)) {
						const label = document.createElement('label')
						const input = document.createElement('input')
						input.type = 'checkbox'
						input.checked = Boolean(rule && rule.operations.includes(operation))
						inputs[operation] = input
						label.append(input, document.createTextNode(` ${labelText} `))
						group.append(label)
					}
					list.append(group)
					rows.push({ account: account.id, folder: folder.id, email: account.email, owner: account.owner,
						name: folder.name, delimiter: folder.delimiter, inputs })
				}
			}
			status.textContent = remaining.size
				? t('mcp', 'Some saved folders are missing or changed. Their rules are inactive and will be removed when you save.')
				: (rows.length ? '' : t('mcp', 'No accessible Mail folders.'))
			save.disabled = false
			return true
		} catch (error) {
			list.replaceChildren()
			status.textContent = t('mcp', 'Mail settings cannot be loaded. No changes were made.')
			return false
		}
	}

	async function update(rules) {
		save.disabled = true
		clear.disabled = true
		status.textContent = t('mcp', 'Saving…')
		try {
			const response = await fetch(url, {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: OC.requestToken },
				body: JSON.stringify({ rules }),
			})
			if (!response.ok) throw new Error(String(response.status))
			if (await load()) status.textContent = t('mcp', 'Mail permissions saved.')
			else status.textContent = t('mcp', 'Mail permissions saved, but the settings could not be reloaded.')
		} catch (error) {
			status.textContent = t('mcp', 'Mail permissions could not be saved. Reload the page to check their current state.')
			save.disabled = false
		} finally {
			clear.disabled = false
		}
	}
	form.addEventListener('submit', (event) => {
		event.preventDefault()
		const rules = rows.map((row) => ({
			account: row.account, folder: row.folder, email: row.email, owner: row.owner, name: row.name,
			delimiter: row.delimiter,
			operations: Object.keys(row.inputs).filter((operation) => row.inputs[operation].checked),
		})).filter((row) => row.operations.length)
		update(rules)
	})
	clear.addEventListener('click', () => {
		if (window.confirm(t('mcp', 'Remove all Mail automatic permissions?'))) update([])
	})
	load()
})()
