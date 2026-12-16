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

const source = fs.readFileSync(path.join(__dirname, '../../src/settings/tool-automatic.js'), 'utf8')

class Node {
	constructor(tag) { this.tag = tag; this.children = []; this.listeners = {}; this.checked = false; this.disabled = false }
	append(...children) { this.children.push(...children) }
	replaceChildren(...children) { this.children = children }
	addEventListener(name, fn) { this.listeners[name] = fn }
}

const tick = async () => { for (let i = 0; i < 10; i++) await new Promise(setImmediate) }

test('saves only individually selected tools and their current schema fingerprints', async () => {
	const options = [
		{ name: 'calendar_create_event', module: 'calendar', title: 'Create event', description: 'Create one', fingerprint: 'a'.repeat(64) },
		{ name: 'tasks_complete_task', module: 'tasks', title: 'Complete task', description: 'Complete one', fingerprint: 'b'.repeat(64) },
	]
	const calls = []
	const ids = ['form', 'list', 'status', 'save', 'clear']
	const nodes = Object.fromEntries(ids.map((id) => [id, new Node(id)]))
	const context = {
		document: {
			getElementById: (id) => nodes[id.replace('mcp-tool-automatic-', '')],
			createElement: (tag) => new Node(tag),
			createTextNode: (text) => ({ textContent: text }),
		},
		t: (_, text) => text,
		OC: { generateUrl: (url) => url, requestToken: 'csrf' },
		window: { confirm: () => true },
		fetch: async (url, request = {}) => {
			calls.push({ url, request })
			const response = request.method === 'PUT'
				? { options, rules: JSON.parse(request.body).rules }
				: { options, rules: [{ name: options[0].name, fingerprint: options[0].fingerprint }] }
			return { ok: true, status: 200, json: async () => response }
		},
	}
	vm.runInNewContext(source, context)
	await tick()

	const taskGroup = nodes.list.children[1]
	const taskCheckbox = taskGroup.children[1].children[0]
	taskCheckbox.checked = true
	taskCheckbox.listeners.change()
	nodes.form.listeners.submit({ preventDefault() {} })
	await tick()

	const request = calls.find(({ request }) => request.method === 'PUT').request
	assert.equal(request.headers.requesttoken, 'csrf')
	assert.deepEqual(JSON.parse(request.body), { rules: [
		{ name: options[0].name, fingerprint: options[0].fingerprint },
		{ name: options[1].name, fingerprint: options[1].fingerprint },
	] })
	assert.equal(nodes.status.textContent, 'Unattended actions saved.')
})
