/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
(function () {
	'use strict'

	const panel = document.getElementById('mcp-extension-resources')
	if (!panel) return
	const form = document.getElementById('mcp-extension-resource-form')
	const user = document.getElementById('mcp-extension-resource-user')
	const module = document.getElementById('mcp-extension-resource-module')
	const status = document.getElementById('mcp-extension-resource-status')
	const editor = document.getElementById('mcp-extension-resource-editor')
	const save = document.getElementById('mcp-extension-resource-save')
	const revoke = document.getElementById('mcp-extension-resource-revoke')
	const source = document.getElementById('mcp-extension-resource-source')
	const sourceField = document.getElementById('mcp-extension-resource-source-field')
	let modules = []
	let state = null
	let fields = []
	let busy = false
	let sourceChanged = false

	async function api(method, path, body) {
		const response = await fetch(OC.generateUrl('/apps/mcp/api/extension-resources' + path), {
			method,
			credentials: 'same-origin',
			headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		const data = await response.json()
		if (!response.ok) throw new Error(data.error || t('mcp', 'Request failed'))
		return data
	}

	function element(tag, text) {
		const node = document.createElement(tag)
		if (text !== undefined) node.textContent = text
		return node
	}

	function reset() {
		state = null
		fields = []
		editor.replaceChildren()
		save.hidden = true
		revoke.hidden = true
	}

	function setBusy(value) {
		busy = value
		for (const control of panel.querySelectorAll('input, select, button')) control.disabled = value
	}

	function changeAccount() {
		reset()
		source.value = ''
		sourceChanged = false
		sourceField.hidden = !modules.find(item => item.id === module.value)?.delegation
		revoke.hidden = user.value.trim() === '' || module.value === ''
	}
	user.addEventListener('input', changeAccount)
	module.addEventListener('change', changeAccount)
	source.addEventListener('input', () => {
		reset()
		sourceChanged = true
	})
	form.addEventListener('submit', async (event) => {
		event.preventDefault()
		if (busy) return
		reset()
		setBusy(true)
		status.textContent = t('mcp', 'Loading…')
		try {
			let query = '?uid=' + encodeURIComponent(user.value.trim()) + '&module=' + encodeURIComponent(module.value)
			if (sourceChanged) query += '&sourceUid=' + encodeURIComponent(source.value.trim())
			state = await api('GET', '/detail' + query)
			source.value = state.sourceUid || ''
			sourceChanged = false
			revoke.hidden = false
			const operations = modules.find((item) => item.id === state.module).operations
			const table = element('table')
			table.className = 'mcp-matrix'
			const head = element('tr')
			head.append(element('th', t('mcp', 'Resource')))
			for (const description of Object.values(operations)) head.append(element('th', description))
			const thead = element('thead')
			thead.append(head)
			table.append(thead)
			const body = element('tbody')
			const resources = new Map(state.resources.map((item) => [item.id, item.name]))
			for (const id of Object.keys(state.rules)) {
				if (!resources.has(id)) resources.set(id, t('mcp', 'Unavailable resource') + ': ' + id)
			}
			for (const [id, name] of resources) {
				const row = element('tr')
				const title = element('th', name)
				title.scope = 'row'
				row.append(title)
				for (const [operation, description] of Object.entries(operations)) {
					const cell = element('td')
					const input = element('input')
					input.type = 'checkbox'
					input.checked = (state.rules[id] || []).includes(operation)
					input.setAttribute('aria-label', name + ': ' + description)
					fields.push({ id, operation, input })
					cell.append(input)
					row.append(cell)
				}
				body.append(row)
			}
			table.append(body)
			const wrap = element('div')
			wrap.className = 'mcp-matrix-wrap'
			wrap.append(table)
			editor.append(wrap)
			save.hidden = resources.size === 0
			status.textContent = resources.size === 0 ? t('mcp', 'No accessible resources.') : ''
		} catch (error) {
			state = null
			save.hidden = true
			revoke.hidden = user.value.trim() === '' || module.value === ''
			status.textContent = error.message
		} finally {
			setBusy(false)
		}
	})
	async function persist(clear) {
		if (busy || (!clear && !state)) return
		const rules = Object.create(null)
		for (const { id, operation, input } of clear ? [] : fields) {
			if (input.checked) (rules[id] ||= []).push(operation)
		}
		setBusy(true)
		try {
			if (clear) {
				const query = '?uid=' + encodeURIComponent(user.value.trim()) + '&module=' + encodeURIComponent(module.value)
				state = await api('GET', '/detail' + query + '&enumerate=0')
			}
			const query = '?uid=' + encodeURIComponent(state.uid) + '&module=' + encodeURIComponent(state.module)
			await api('PUT', '/detail' + query, { revision: state.revision, rules, sourceUid: clear ? null : state.sourceUid || null })
			reset()
			if (clear) source.value = ''
			status.textContent = t('mcp', 'Saved. Applies from the next MCP call. Reopen to edit again.')
		} catch (error) {
			state = null
			save.hidden = true
			revoke.hidden = true
			status.textContent = error.message
		} finally {
			setBusy(false)
		}
	}
	save.addEventListener('click', () => persist(false))
	revoke.addEventListener('click', () => persist(true))
	api('GET', '').then((data) => {
		modules = data.modules
		for (const item of modules) {
			const option = element('option', item.label)
			option.value = item.id
			module.append(option)
		}
		panel.hidden = modules.length === 0
		sourceField.hidden = !modules[0]?.delegation
	}).catch((error) => {
		panel.hidden = false
		status.textContent = error.message
	})
})()
