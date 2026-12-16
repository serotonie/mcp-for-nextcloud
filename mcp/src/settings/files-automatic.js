/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
	'use strict'
	const form = document.getElementById('mcp-files-automatic-form')
	const list = document.getElementById('mcp-files-automatic-list')
	const status = document.getElementById('mcp-files-automatic-status')
	const save = document.getElementById('mcp-files-automatic-save')
	const add = document.getElementById('mcp-files-automatic-add')
	const clear = document.getElementById('mcp-files-automatic-clear')
	if (!form || !list || !status || !save || !add || !clear) return

	const labels = {
		create: t('mcp', 'Create text files and folders'),
		edit: t('mcp', 'Edit or restore files'),
		move: t('mcp', 'Copy or move files'),
		delete: t('mcp', 'Delete files and folders'),
	}
	const url = OC.generateUrl('/apps/mcp/api/my/files-automatic')
	let rows = []
	let loaded = false

	function addRow(rule = {}) {
		const group = document.createElement('fieldset')
		const legend = document.createElement('legend')
		legend.textContent = rule.path || t('mcp', 'New folder rule')
		group.append(legend)
		const pathLabel = document.createElement('label')
		pathLabel.append(document.createTextNode(`${t('mcp', 'Folder path')} `))
		const path = document.createElement('input')
		path.type = 'text'
		path.value = rule.path || ''
		path.placeholder = '/Documents/Projects'
		pathLabel.append(path)
		group.append(pathLabel)
		const inputs = {}
		for (const [operation, labelText] of Object.entries(labels)) {
			const label = document.createElement('label')
			const input = document.createElement('input')
			input.type = 'checkbox'
			input.checked = Boolean(rule.active !== false && rule.operations && rule.operations.includes(operation))
			inputs[operation] = input
			label.append(input, document.createTextNode(` ${labelText} `))
			group.append(label)
		}
		if (rule.active === false) {
			const warning = document.createElement('p')
			warning.textContent = t('mcp', 'This saved folder is missing or has changed. Remove it and add the folder again to enable a new rule.')
			group.append(warning)
		}
		const remove = document.createElement('button')
		remove.type = 'button'
		remove.textContent = t('mcp', 'Remove folder rule')
		remove.addEventListener('click', () => {
			rows = rows.filter((row) => row.group !== group)
			group.remove()
		})
		group.append(remove)
		const row = { group, path, inputs, folder: rule.folder, originalPath: rule.path || '' }
		path.addEventListener('input', () => {
			if (path.value !== row.originalPath) row.folder = undefined
			legend.textContent = path.value || t('mcp', 'New folder rule')
		})
		rows.push(row)
		list.append(group)
	}

	async function load() {
		loaded = false
		save.disabled = true
		add.disabled = true
		clear.disabled = true
		status.textContent = t('mcp', 'Loading…')
		try {
			const response = await fetch(url, { headers: { Accept: 'application/json', requesttoken: OC.requestToken } })
			if (!response.ok) throw new Error(String(response.status))
			const data = await response.json()
			rows = []
			list.replaceChildren()
			for (const rule of data.rules) addRow(rule)
			status.textContent = rows.length ? '' : t('mcp', 'No automatic Files rules are configured.')
			loaded = true
			save.disabled = false
			add.disabled = false
			clear.disabled = false
			return true
		} catch (error) {
			list.replaceChildren()
			rows = []
			status.textContent = t('mcp', 'Files settings cannot be loaded. No changes were made.')
			return false
		}
	}

	async function update(rules) {
		save.disabled = true
		clear.disabled = true
		add.disabled = true
		status.textContent = t('mcp', 'Saving…')
		try {
			const response = await fetch(url, {
				method: 'PUT',
				headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: OC.requestToken },
				body: JSON.stringify({ rules }),
			})
			if (!response.ok) throw new Error(String(response.status))
			if (await load()) status.textContent = t('mcp', 'Files permissions saved.')
			else status.textContent = t('mcp', 'Files permissions saved, but the settings could not be reloaded.')
		} catch (error) {
			status.textContent = t('mcp', 'Files permissions could not be saved. Check the folder paths and reload to verify their current state.')
			save.disabled = !loaded
		} finally {
			clear.disabled = !loaded
			add.disabled = !loaded
		}
	}

	form.addEventListener('submit', (event) => {
		event.preventDefault()
		const rules = rows.map((row) => {
			const rule = {
				path: row.path.value,
				operations: Object.keys(row.inputs).filter((operation) => row.inputs[operation].checked),
			}
			if (Number.isInteger(row.folder) && row.path.value === row.originalPath) rule.folder = row.folder
			return rule
		}).filter((rule) => rule.operations.length)
		update(rules)
	})
	add.addEventListener('click', () => {
		addRow()
		status.textContent = ''
	})
	clear.addEventListener('click', () => {
		if (window.confirm(t('mcp', 'Remove all automatic Files permissions?'))) update([])
	})
	load()
})()
