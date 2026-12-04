/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { test } = require('node:test')
const assert = require('node:assert/strict')
const vm = require('node:vm')
const fs = require('node:fs')
const path = require('node:path')

class Element {
	constructor(tag = '') { this.tag = tag; this.children = []; this.listeners = {}; this.value = ''; this.checked = false; this.hidden = false }
	append(...nodes) { this.children.push(...nodes) }
	replaceChildren(...nodes) { this.children = nodes }
	addEventListener(name, callback) { this.listeners[name] = callback }
	setAttribute() {}
	querySelectorAll() { return this.children.flatMap(child => [child, ...child.querySelectorAll()]) }
}

async function fixture(reply, confirm = () => true) {
	const ids = ['mcp-extension-resources', ...['form', 'user', 'users', 'user-help', 'module', 'status', 'editor', 'save', 'source', 'source-field', 'revoke', 'filter', 'filter-wrap', 'count', 'mail-hint'].map(id => 'mcp-extension-resource-' + id)]
	const nodes = Object.fromEntries(ids.map(id => [id, new Element()]))
	const calls = []
	let timer
	vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../src/admin/extension-resources.js'), 'utf8'), {
		document: { getElementById: id => nodes[id], createElement: tag => new Element(tag) },
		window: { confirm },
		setTimeout: fn => { timer = fn; return 1 },
		clearTimeout: () => { timer = null },
		OC: { generateUrl: url => url, requestToken: 'csrf' },
		t: (_, text, vars = {}) => text.replace(/\{(\w+)\}/g, (match, key) => vars[key] ?? match),
		fetch: async (url, options) => {
			calls.push({ url, options })
			const [data, status = 200] = reply(url, options)
			return { ok: status === 200, json: async () => data }
		},
	})
	await new Promise(resolve => setImmediate(resolve))
	nodes['mcp-extension-resource-user'].value = 'alice'
	nodes['mcp-extension-resource-module'].value = 'acme'
	return { nodes, calls, runTimer: () => timer(), open: () => nodes['mcp-extension-resource-form'].listeners.submit({ preventDefault() {} }) }
}

const modules = { modules: [{ id: 'acme', label: 'Acme', operations: { read: 'Read', check: 'Check' } }] }
const policy = { uid: 'alice', module: 'acme', revision: 'old', rules: { daily: ['read'], weekly: ['check'] }, resources: [{ id: 'daily', name: '<script>Daily</script>' }, { id: 'weekly', name: 'Weekly' }] }

test('independent per-resource choices are safely rendered and saved with CSRF and revision', async () => {
	const { nodes, calls, open } = await fixture((url, options) => [url.endsWith('extension-resources') ? modules : options.method === 'GET' ? policy : { saved: true }])
	await open()
	const fields = nodes['mcp-extension-resource-editor'].querySelectorAll().filter(node => node.tag === 'input')
	assert.deepEqual(fields.map(node => node.checked), [true, false, false, true])
	fields[1].checked = true
	await nodes['mcp-extension-resource-save'].listeners.click()
	const request = calls.at(-1).options
	assert.equal(request.headers.requesttoken, 'csrf')
	assert.equal(request.credentials, 'same-origin')
	assert.deepEqual(JSON.parse(request.body), { revision: 'old', rules: { daily: ['read', 'check'], weekly: ['check'] }, sourceUid: null })
	assert.equal(nodes['mcp-extension-resource-save'].hidden, true)
})

test('conflicts retain the visible draft but forbid blind retries', async () => {
	const { nodes, calls, open } = await fixture((url, options) => url.endsWith('extension-resources') ? [modules] : options.method === 'GET' ? [policy] : [{ error: 'Changed. Reload.' }, 409])
	await open()
	const editor = nodes['mcp-extension-resource-editor']
	await nodes['mcp-extension-resource-save'].listeners.click()
	assert.equal(editor.children.length, 1)
	assert.match(nodes['mcp-extension-resource-status'].textContent, /Reload/)
	const count = calls.length
	await nodes['mcp-extension-resource-save'].listeners.click()
	assert.equal(calls.length, count)
})

test('failed reads never enable an invented empty policy', async () => {
	const { nodes, open } = await fixture(url => url.endsWith('extension-resources') ? [modules] : [{ error: 'Unavailable' }, 503])
	await open()
	assert.equal(nodes['mcp-extension-resource-save'].hidden, true)
	assert.equal(nodes['mcp-extension-resource-editor'].children.length, 0)
	assert.match(nodes['mcp-extension-resource-status'].textContent, /Unavailable/)
})

test('delegated source is restored, previewed on change, and saved with the resource grants', async () => {
	const delegated = { modules: [{ ...modules.modules[0], delegation: true }] }
	const { nodes, calls, open } = await fixture((url, options) => [url.endsWith('extension-resources') ? delegated : options.method === 'GET' ? { ...policy, sourceUid: url.includes('sourceUid=other') ? 'other' : 'owner' } : { saved: true }])
	await open()
	const source = nodes['mcp-extension-resource-source']
	assert.equal(source.value, 'owner')
	assert.equal(nodes['mcp-extension-resource-source-field'].hidden, false)
	source.value = 'other'
	source.listeners.input()
	assert.equal(nodes['mcp-extension-resource-save'].hidden, true)
	await open()
	assert.match(calls.at(-1).url, /sourceUid=other/)
	await nodes['mcp-extension-resource-save'].listeners.click()
	assert.equal(JSON.parse(calls.at(-1).options.body).sourceUid, 'other')
})

test('revocation rereads the policy without an external connection and removes all grants and delegation', async () => {
	const { nodes, calls } = await fixture(url => [url.endsWith('extension-resources') ? modules : { ...policy, sourceUid: 'owner' }])
	nodes['mcp-extension-resource-user'].listeners.input()
	await nodes['mcp-extension-resource-revoke'].listeners.click()
	assert.match(calls.at(-2).url, /enumerate=0/)
	assert.deepEqual(JSON.parse(calls.at(-1).options.body), { revision: 'old', rules: {}, sourceUid: null })
})

test('filtering resources preserves permissions on hidden rows and shows unsaved changes', async () => {
	const { nodes, calls, open } = await fixture((url, options) => [url.endsWith('extension-resources') ? modules : options.method === 'GET' ? policy : { saved: true }])
	await open()
	const editor = nodes['mcp-extension-resource-editor']
	const inputs = editor.querySelectorAll().filter(node => node.tag === 'input')
	const filter = nodes['mcp-extension-resource-filter']
	filter.value = 'weekly'
	filter.listeners.input()
	assert.equal(nodes['mcp-extension-resource-count'].textContent, '1 of 2 resources shown.')
	inputs[2].checked = true
	inputs[2].listeners.change()
	assert.match(nodes['mcp-extension-resource-status'].textContent, /not saved/)
	await nodes['mcp-extension-resource-save'].listeners.click()
	assert.deepEqual(JSON.parse(calls.at(-1).options.body).rules, { daily: ['read'], weekly: ['read', 'check'] })
})

test('user search suggests account IDs and reports failures without blocking manual entry', async () => {
	const { nodes, runTimer } = await fixture(url => {
		if (url.endsWith('extension-resources')) return [modules]
		if (url.includes('search=Alice')) return [{ users: [{ uid: 'alice', displayName: 'Alice Example' }] }]
		return [{ error: 'Unavailable' }, 503]
	})
	const user = nodes['mcp-extension-resource-user']
	user.value = 'Alice'
	user.listeners.input()
	await runTimer()
	assert.equal(nodes['mcp-extension-resource-users'].children[0].value, 'alice')
	assert.equal(nodes['mcp-extension-resource-users'].children[0].label, 'Alice Example (alice)')
	user.value = 'missing'
	user.listeners.input()
	await runTimer()
	assert.match(nodes['mcp-extension-resource-user-help'].textContent, /Could not search/)
	assert.equal(user.value, 'missing')
})

test('mail guidance appears only for delegated mail and cancelling revocation makes no request', async () => {
	const mail = { modules: [{ id: 'mail_delegated', label: 'Mail', operations: { access: 'Access' } }] }
	const { nodes, calls, open } = await fixture((url, options) => [url.endsWith('extension-resources') ? mail : options.method === 'GET' ? { ...policy, module: 'mail_delegated' } : { saved: true }], () => false)
	nodes['mcp-extension-resource-module'].value = 'mail_delegated'
	await open()
	assert.equal(nodes['mcp-extension-resource-mail-hint'].hidden, false)
	const before = calls.length
	await nodes['mcp-extension-resource-revoke'].listeners.click()
	assert.equal(calls.length, before)
})

test('switching user or module cannot silently discard unsaved permissions', async () => {
	const { nodes, calls, open } = await fixture((url) => [url.endsWith('extension-resources') ? modules : policy], () => false)
	await open()
	const field = nodes['mcp-extension-resource-editor'].querySelectorAll().find(node => node.tag === 'input')
	field.checked = false
	field.listeners.change()
	nodes['mcp-extension-resource-user'].value = 'bob'
	nodes['mcp-extension-resource-user'].listeners.input()
	assert.equal(nodes['mcp-extension-resource-user'].value, 'alice')
	nodes['mcp-extension-resource-module'].value = 'other'
	nodes['mcp-extension-resource-module'].listeners.change()
	assert.equal(nodes['mcp-extension-resource-module'].value, 'acme')
	const before = calls.length
	await open()
	assert.equal(calls.length, before)
	assert.equal(field.checked, false)
})
