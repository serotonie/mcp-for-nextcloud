/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
'use strict'
const test = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const vm = require('node:vm')

test('the generated personal settings bundle parses', () => {
	const bundle = fs.readFileSync(path.join(__dirname, '../../js/mcp-personal.js'), 'utf8')
	assert.doesNotThrow(() => new vm.Script(bundle))
})

class Node {
	constructor(tag) { this.tag = tag; this.children = []; this.listeners = {}; this.checked = false; this.disabled = false; this.value = '' }
	append(...children) { this.children.push(...children) }
	replaceChildren(...children) { this.children = children }
	addEventListener(name, fn) { this.listeners[name] = fn }
	remove() { this.removed = true }
}
const tick = async () => { for (let i = 0; i < 10; i++) await new Promise(setImmediate) }
const source = fs.readFileSync(path.join(__dirname, '../../src/settings/files-automatic.js'), 'utf8')
function fixture(server) {
	const ids = ['form', 'list', 'status', 'save', 'add', 'clear']
	const nodes = Object.fromEntries(ids.map((id) => [id, new Node(id)]))
	const calls = []
	const context = {
		document: {
			getElementById: (id) => nodes[id.replace('mcp-files-automatic-', '')],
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

test('loads and saves per-folder operations with the existing folder identity', async () => {
	const rule = { path: '/Documents/Projects', folder: 42, operations: ['create'], active: true }
	const f = fixture(() => [200, { rules: [rule] }])
	await tick()
	const group = f.nodes.list.children[0]
	assert.equal(group.children[0].textContent, rule.path)
	group.children[4].children[0].checked = true
	f.nodes.form.listeners.submit({ preventDefault() {} })
	await tick()
	const request = f.calls.find((call) => call.options.method === 'PUT')
	assert.equal(request.options.headers.requesttoken, 'csrf')
	assert.deepEqual(JSON.parse(request.options.body), { rules: [{
		path: rule.path, folder: 42, operations: ['create', 'move'],
	}] })
	assert.equal(f.nodes.status.textContent, 'Files permissions saved.')
})

test('a stale folder rule cannot silently bind to a replacement folder', async () => {
	const rule = { path: '/Documents/Projects', folder: 41, operations: ['delete'], active: false }
	const f = fixture((method) => method === 'GET' ? [200, { rules: [rule] }] : [400, {}])
	await tick()
	const group = f.nodes.list.children[0]
	assert.match(group.children[6].textContent, /missing or has changed/)
	group.children[5].children[0].checked = true
	f.nodes.form.listeners.submit({ preventDefault() {} })
	await tick()
	const request = f.calls.find((call) => call.options.method === 'PUT')
	assert.equal(JSON.parse(request.options.body).rules[0].folder, 41)
	assert.match(f.nodes.status.textContent, /could not be saved/)
})
