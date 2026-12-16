/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
	'use strict'
	const form = document.getElementById('mcp-tool-automatic-form')
	const list = document.getElementById('mcp-tool-automatic-list')
	const status = document.getElementById('mcp-tool-automatic-status')
	const save = document.getElementById('mcp-tool-automatic-save')
	const clear = document.getElementById('mcp-tool-automatic-clear')
	if (!form || !list || !status || !save || !clear) return

	const url = OC.generateUrl('/apps/mcp/api/my/tool-automatic')
	let options = []
	let selected = new Set()
	let loaded = false

	function key(option) {
		return `${option.name}:${option.fingerprint}`
	}

	function render() {
		list.replaceChildren()
		const groups = new Map()
		for (const option of options) {
			if (!groups.has(option.module)) groups.set(option.module, [])
			groups.get(option.module).push(option)
		}
		for (const [module, tools] of groups) {
			const section = document.createElement('fieldset')
			const legend = document.createElement('legend')
			legend.textContent = module
			section.append(legend)
			for (const option of tools) {
				const label = document.createElement('label')
				const input = document.createElement('input')
				input.type = 'checkbox'
				input.checked = selected.has(key(option))
				input.addEventListener('change', () => {
					if (input.checked) selected.add(key(option))
					else selected.delete(key(option))
				})
				label.append(input, document.createTextNode(` ${option.title} `))
				section.append(label)
				if (option.description) {
					const description = document.createElement('p')
					description.textContent = option.description
					section.append(description)
				}
			}
			list.append(section)
		}
	}

	async function load() {
		loaded = false
		save.disabled = true
		clear.disabled = true
		status.textContent = t('mcp', 'Loading…')
		try {
			const response = await fetch(url, { headers: { Accept: 'application/json', requesttoken: OC.requestToken } })
			if (!response.ok) throw new Error(String(response.status))
			const data = await response.json()
			options = data.options
			selected = new Set(data.rules.map(key))
			render()
			status.textContent = options.length ? '' : t('mcp', 'No other actions are currently eligible for unattended execution.')
			loaded = true
			save.disabled = false
			clear.disabled = false
		} catch (error) {
			options = []
			selected.clear()
			list.replaceChildren()
			status.textContent = t('mcp', 'Unattended-action settings could not be loaded. No changes were made.')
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
			await load()
			status.textContent = t('mcp', 'Unattended actions saved.')
		} catch (error) {
			status.textContent = t('mcp', 'Unattended actions could not be saved. Reload to check their current state.')
			save.disabled = !loaded
			clear.disabled = !loaded
		}
	}

	form.addEventListener('submit', (event) => {
		event.preventDefault()
		update(options.filter((option) => selected.has(key(option)))
			.map(({ name, fingerprint }) => ({ name, fingerprint })))
	})
	clear.addEventListener('click', () => {
		if (window.confirm(t('mcp', 'Remove all unattended actions?'))) update([])
	})
	load()
})()
