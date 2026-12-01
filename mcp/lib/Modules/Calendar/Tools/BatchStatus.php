<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Tool;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Modules\Calendar\Editing\UpdateEventsBatch;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarSchema;

final class BatchStatus implements Tool {
	public function __construct(private UpdateEventsBatch $batch) {}

	public static function definition(): ToolDefinition {
		return CalendarSchema::definition('calendar_batch_status', 'read',
			'Read the receipt of a previously submitted calendar batch by its plan_state. Never starts or retries writes. An uncertain item may have been written; inspect it before any new operation.',
			['plan_state' => PlanState::property()], ['plan_state'], grantAnyOf: ['edit']);
	}

	public function execute(array $arguments, ToolContext $context): array {
		return $this->batch->status($arguments['plan_state'], $context->userId);
	}
}
