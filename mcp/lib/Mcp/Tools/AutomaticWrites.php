<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

/** Optional server-side permission to execute a specific preview without a conversational confirmation. */
interface AutomaticWrites {
	public function permitsAutomaticWrite(string $name, array $arguments, string $userId, array $plan): bool;
}
