<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Extension;

/** Native resources of the target account, independent of its MCP permissions. */
interface ResourceProvider {
	/** @return list<array{id:string, name:string}> No credentials or resource contents. */
	public function resources(string $userId): array;
}
