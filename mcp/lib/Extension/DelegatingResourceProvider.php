<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Extension;

/** Opt-in account delegation, configured only by administrators, without copying credentials. */
interface DelegatingResourceProvider extends ResourceProvider {
	/** @return list<array{id:string,name:string}> */
	public function resourcesFor(string $userId, ?string $sourceUid): array;
}
