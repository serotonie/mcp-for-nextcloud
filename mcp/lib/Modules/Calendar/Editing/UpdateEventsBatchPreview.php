<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCP\AppFramework\Utility\ITimeFactory;

final class UpdateEventsBatchPreview {
	public const PLAN_LIFETIME = 1800;

	public function __construct(private UpdateEventPreview $preview, private PlanState $plans, private ITimeFactory $clock) {}

	/** @param array<string, mixed> $arguments @return array<string, mixed> */
	public function preview(array $arguments, string $userId): array {
		$items = $this->preflight($arguments['updates'], $userId, false, false);
		$nonce = bin2hex(random_bytes(16));
		$expires = $this->clock->getTime() + self::PLAN_LIFETIME;
		return [
			'action' => UpdateEventsBatch::NAME,
			'items' => $items,
			'nonce' => $nonce,
			'expires_at' => $expires,
			'plan_state' => $this->state($userId, $arguments['updates'], $nonce, $expires),
			'message' => Translator::t('Review every event and ask for explicit approval. To execute, repeat the same updates with nonce=%s, expires_at=%s, the plan_state below and confirm=true. A shared calendar also needs confirm_shared=true. After a timeout, call calendar_batch_status with plan_state; never submit a new batch automatically.', [$nonce, $expires]),
		];
	}

	/** @param list<array<string, mixed>> $updates @return list<array<string, mixed>> */
	public function preflight(array $updates, string $userId, bool $confirmed, bool $shared): array {
		$items = [];
		$seen = [];
		foreach ($updates as $update) {
			$plan = $this->preview->plan($userId, $update);
			$key = json_encode([$plan['calendar']['id'], $plan['uid']], JSON_THROW_ON_ERROR);
			if (isset($seen[$key])) {
				throw CalendarException::blocked(Translator::t('The same event occurs more than once in the batch.'));
			}
			$seen[$key] = true;
			if ($confirmed && !$shared && ($plan['shared'] ?? []) !== []) {
				throw CalendarException::blocked(Translator::t('A shared calendar requires confirm_shared=true.'));
			}
			$items[] = $plan;
		}
		return $items;
	}

	/** @param list<array<string, mixed>> $updates */
	public function state(string $userId, array $updates, string $nonce, int $expires): string {
		return $this->plans->of(UpdateEventsBatch::NAME, $userId, ['updates' => $updates, 'nonce' => $nonce, 'expires_at' => $expires]);
	}
}
