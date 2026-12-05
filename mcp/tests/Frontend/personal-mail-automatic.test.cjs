/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'
const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

class Node {
	constructor(tag) { this.tag = tag; this.children = []; this.listeners = {}; this.checked = false; this.disabled = false }
	append(...children) { this.children.push(...children) }
	replaceChildren(...children) { this.children = children }
	addEventListener(name, fn) { this.listeners[name] = fn }
}
const tick = async () => { for (let i = 0; i < 10; i++) await new Promise(setImmediate) }
const source = fs.readFileSync(path.join(__dirname, '../../src/settings/mail-automatic.js'), 'utf8')
const data = {
	accounts: [{ id: 1, name: 'Work', email: 'a@example.com', owner: 'alice', folders: [{ id: 5, name: 'INBOX', delimiter: '/' }] }],
	rules: [],
}
function fixture(server) {
	const ids = ['form', 'list', 'status', 'save', 'clear']
	const nodes = Object.fromEntries(ids.map((id) => [id, new Node(id)]))
	const calls = []
	const context = {
		document: {
			getElementById: (id) => nodes[id.replace('mcp-mail-automatic-', '')],
			createElement: (tag) => new Node(tag),
			createTextNode: (text) => ({ textContent: text }),
		},
		t: (_, text) => text,
		OC: { generateUrl: (url) => url, requestToken: 'csrf' },
		window: { confirm: () => true },
		fetch: async (url, options) => {
			calls.push({ url, options })
			const [status, response] = server(options.method || 'GET', options)
			return { ok: status < 400, status, json: async () => response }
		},
	}
	vm.runInNewContext(source, context)
	return { nodes, calls }
}

test('saves selected operations with the displayed account and folder identity', async () => {
	const f = fixture(() => [200, data])
	await tick()
	const group = f.nodes.list.children[1]
	group.children[1].children[0].checked = true
	group.children[3].children[0].checked = true
	f.nodes.form.listeners.submit({ preventDefault() {} })
	await tick()
	const request = f.calls.find((call) => call.options.method === 'PUT')
	assert.equal(request.options.headers.requesttoken, 'csrf')
	assert.deepEqual(JSON.parse(request.options.body), { rules: [{ account: 1, folder: 5, email: 'a@example.com',
		owner: 'alice', name: 'INBOX', delimiter: '/', operations: ['seen', 'move'] }] })
	assert.equal(f.nodes.status.textContent, 'Mail permissions saved.')
})

test('failed loading never enables save, but permits revoking all rules', async () => {
	const f = fixture((method) => method === 'GET' ? [503, {}] : [200, {}])
	await tick()
	assert.equal(f.nodes.save.disabled, true)
	f.nodes.clear.listeners.click()
	await tick()
	assert.deepEqual(JSON.parse(f.calls[1].options.body), { rules: [] })
	assert.match(f.nodes.status.textContent, /saved, but the settings could not be reloaded/)
	assert.equal(f.nodes.save.disabled, true)
})

test('failed save does not claim success or clear selected values', async () => {
	const f = fixture((method) => method === 'GET' ? [200, data] : [400, {}])
	await tick()
	const input = f.nodes.list.children[1].children[1].children[0]
	input.checked = true
	f.nodes.form.listeners.submit({ preventDefault() {} })
	await tick()
	assert.match(f.nodes.status.textContent, /could not be saved/)
	assert.equal(input.checked, true)
})
