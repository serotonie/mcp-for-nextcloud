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
	const users = document.getElementById('mcp-extension-resource-users')
	const userHelp = document.getElementById('mcp-extension-resource-user-help')
	const filter = document.getElementById('mcp-extension-resource-filter')
	const filterWrap = document.getElementById('mcp-extension-resource-filter-wrap')
	const count = document.getElementById('mcp-extension-resource-count')
	const mailHint = document.getElementById('mcp-extension-resource-mail-hint')
	let modules = []
	let state = null
	let fields = []
	let rows = []
	let busy = false
	let sourceChanged = false
	let userSearchTimer
	let userSearchSequence = 0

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
		rows = []
		editor.replaceChildren()
		filter.value = ''
		filterWrap.hidden = true
		mailHint.hidden = true
		save.hidden = true
		revoke.hidden = true
	}

	function setBusy(value) {
		busy = value
		for (const control of panel.querySelectorAll('input, select, button')) control.disabled = value
	}

	function hasChanges() {
		return fields.some(({ input, initial }) => input.checked !== initial)
	}

	function discardChanges() {
		return !state || !hasChanges() || window.confirm(t('mcp', 'Discard unsaved resource permission changes?'))
	}

	function changeAccount() {
		reset()
		source.value = ''
		sourceChanged = false
		sourceField.hidden = !modules.find(item => item.id === module.value)?.delegation
		revoke.hidden = user.value.trim() === '' || module.value === ''
		status.textContent = ''
	}
	user.addEventListener('input', () => {
		if (!discardChanges()) {
			user.value = state.uid
			return
		}
		changeAccount()
		clearTimeout(userSearchTimer)
		const sequence = ++userSearchSequence
		const search = user.value.trim()
		users.replaceChildren()
		userHelp.textContent = t('mcp', 'Search by name or enter the user ID.')
		if (search.length < 2) return
		userSearchTimer = setTimeout(async () => {
			try {
				const response = await fetch(OC.generateUrl('/apps/mcp/api/grants?search=' + encodeURIComponent(search) + '&page=1'), {
					credentials: 'same-origin',
					headers: { requesttoken: OC.requestToken },
				})
				if (!response.ok) throw new Error(t('mcp', 'Could not search users. Enter the user ID instead.'))
				const data = await response.json()
				if (sequence !== userSearchSequence) return
				for (const person of data.users) {
					const option = element('option')
					option.value = person.uid
					option.label = person.displayName + ' (' + person.uid + ')'
					users.append(option)
				}
				userHelp.textContent = data.users.length === 0
					? t('mcp', 'No users found. Enter the user ID or refine your search.')
					: t('mcp', 'Select a suggestion or enter the user ID. Refine the search to see other users.')
			} catch (error) {
				if (sequence === userSearchSequence) userHelp.textContent = t('mcp', 'Could not search users. Enter the user ID instead.')
			}
		}, 300)
	})
	module.addEventListener('change', () => {
		if (!discardChanges()) {
			module.value = state.module
			return
		}
		changeAccount()
	})
	source.addEventListener('input', () => {
		if (!discardChanges()) {
			source.value = state.sourceUid || ''
			return
		}
		reset()
		sourceChanged = true
		status.textContent = t('mcp', 'Show resources again to review this connection.')
	})
	function updateFilter() {
		const query = filter.value.trim().toLocaleLowerCase()
		let visible = 0
		for (const item of rows) {
			item.row.hidden = !item.name.toLocaleLowerCase().includes(query)
			if (!item.row.hidden) visible++
		}
		count.textContent = t('mcp', '{visible} of {total} resources shown.', { visible, total: rows.length })
	}
	filter.addEventListener('input', updateFilter)
	form.addEventListener('submit', async (event) => {
		event.preventDefault()
		if (busy || !discardChanges()) return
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
			mailHint.hidden = state.module !== 'mail_delegated'
			const operations = modules.find((item) => item.id === state.module).operations
			const table = element('table')
			table.className = 'mcp-matrix'
			const head = element('tr')
			head.append(element('th', t('mcp', 'Resource')))
			for (const description of Object.values(operations)) head.append(element('th', t('mcp', description)))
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
				rows.push({ row, name })
				const title = element('th', name)
				title.scope = 'row'
				row.append(title)
				for (const [operation, description] of Object.entries(operations)) {
					const cell = element('td')
					const input = element('input')
					input.type = 'checkbox'
					input.checked = (state.rules[id] || []).includes(operation)
					input.setAttribute('aria-label', name + ': ' + t('mcp', description))
					input.addEventListener('change', () => {
						status.textContent = hasChanges() ? t('mcp', 'Changes are not saved yet.') : ''
					})
					fields.push({ id, operation, input, initial: input.checked })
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
			filterWrap.hidden = resources.size === 0
			updateFilter()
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
		if (clear && !window.confirm(t('mcp', 'Remove all resource permissions and any connection delegation for this user and resource type? This applies to every MCP client.'))) return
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
			status.textContent = clear
				? t('mcp', 'Resource permissions and connection delegation removed. Applies from the next MCP call.')
				: t('mcp', 'Resource permissions saved. Applies from the next MCP call. Show resources to edit again.')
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
			const option = element('option', t('mcp', item.label))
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
