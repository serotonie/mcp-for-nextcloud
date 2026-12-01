<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Tools;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\ToolDefinition;
use OCA\Mcp\Mcp\Tools\WriteTool;
use OCA\Mcp\Modules\Calendar\Editing\UpdateEventsBatch as Batch;
use OCA\Mcp\Modules\Calendar\Editing\UpdateEventsBatchPreview;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarSchema;

final class UpdateEventsBatch implements WriteTool {
	public function __construct(private Batch $batch, private UpdateEventsBatchPreview $plans) {}

	public static function definition(): ToolDefinition {
		$single = UpdateEvent::definition()->inputSchema;
		$properties = (array)$single['properties'];
		unset($properties['confirm_shared'], $properties['attendees'], $properties['send_invitations']);
		return CalendarSchema::definition(Batch::NAME, 'edit',
			'Preview or update up to five existing events. Each update requires the current etag. Show every plan and ask for approval; repeat the identical updates with nonce, expires_at, plan_state and confirm=true. Shared calendars also require confirm_shared=true. No invitation changes or sending. The batch is not atomic; it stops after a partial or uncertain result. On timeout use calendar_batch_status with plan_state, never retry a new batch automatically.',
			[
				'updates' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => [
					'type' => 'object', 'properties' => (object)$properties,
					'required' => ['calendar', 'uid', 'etag'], 'additionalProperties' => false,
				]],
				'nonce' => ['type' => 'string', 'minLength' => 32, 'maxLength' => 32],
				'expires_at' => ['type' => 'integer', 'minimum' => 1],
				'plan_state' => PlanState::property(),
				'confirm_shared' => CalendarSchema::confirmShared(),
			], ['updates'], true);
	}

	public function preview(array $arguments, ToolContext $context): array {
		return $this->plans->preview($arguments, $context->userId);
	}

	public function execute(array $arguments, ToolContext $context): array {
		return $this->batch->execute($arguments, $context->userId);
	}
}
