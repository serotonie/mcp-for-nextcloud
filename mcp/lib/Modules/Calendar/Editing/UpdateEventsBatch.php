<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Tools\UpdateEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/** Executes a bounded, non-atomic sequence of existing event updates. */
final class UpdateEventsBatch {
	public const NAME = 'calendar_update_events_batch';

	public function __construct(
		private UpdateEventsBatchPreview $plans,
		private UpdateEventHandler $updates,
		private BatchReceiptStore $receipts,
		private ToolAccess $access,
		private GrantPolicy $policy,
		private ITimeFactory $clock,
		private LoggerInterface $logger,
	) {}

	/** @param array<string, mixed> $arguments @return array<string, mixed> */
	public function execute(array $arguments, string $userId): array {
		PlanState::require($arguments);
		$nonce = $arguments['nonce'] ?? '';
		$expires = $arguments['expires_at'] ?? 0;
		if (!is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/D', $nonce) || !is_int($expires)
			|| !hash_equals($this->plans->state($userId, $arguments['updates'], $nonce, $expires), $arguments['plan_state'])) {
			throw CalendarException::blocked(Translator::t('The batch does not match the reviewed plan.'));
		}
		$state = $arguments['plan_state'];
		$existing = $this->receipts->find($state, $userId);
		if ($existing !== null) {
			return ToolResult::json($existing);
		}
		$now = $this->clock->getTime();
		if ($expires <= $now || $expires > $now + UpdateEventsBatchPreview::PLAN_LIFETIME) {
			throw CalendarException::blocked(Translator::t('The batch plan expired; request a new preview.'));
		}
		$this->plans->preflight($arguments['updates'], $userId, true, ($arguments['confirm_shared'] ?? false) === true);
		$now = $this->clock->getTime();
		if ($expires <= $now) {
			throw CalendarException::blocked(Translator::t('The batch plan expired; request a new preview.'));
		}
		$receipt = [
			'plan_state' => $state,
			'status' => 'running_or_interrupted',
			'message' => Translator::t('The batch may still be running or may have been interrupted. Do not retry automatically; inspect uncertain events.'),
			'items' => array_map(static fn (): array => ['status' => 'not_attempted'], $arguments['updates']),
		];
		$this->receipts->prune($now);
		if (!$this->receipts->claim($state, $userId, $now, $receipt)) {
			$existing = $this->receipts->find($state, $userId);
			if ($existing === null) {
				throw new \RuntimeException('Calendar batch claim could not be read');
			}
			return ToolResult::json($existing);
		}
		foreach ($arguments['updates'] as $index => $update) {
			try {
				$this->policy->refresh($userId);
				if (!$this->policy->canConnect($userId) || !$this->access->allowed(UpdateEvent::definition()->toArray(), $userId)) {
					throw CalendarException::blocked(Translator::t('Calendar edit permission is no longer available.'));
				}
				$this->plans->preflight([$update], $userId, true, ($arguments['confirm_shared'] ?? false) === true);
			} catch (CalendarException|\InvalidArgumentException|PolicyUnavailable $e) {
				$receipt['items'][$index] = [
					'status' => 'failed',
					'message' => $e instanceof CalendarException ? $e->getMessage() : Translator::t('The event could not be validated or permission could not be checked.'),
				];
				$this->receipts->save($state, $userId, $receipt);
				break;
			}
			$receipt['items'][$index] = ['status' => 'uncertain'];
			$this->receipts->save($state, $userId, $receipt);
			$pending = $receipt['items'][$index];
			try {
				$result = $this->updates->handle($userId, $update + ['confirm_shared' => ($arguments['confirm_shared'] ?? false) === true]);
				$data = json_decode($result['content'][0]['text'] ?? '', true, 512, JSON_THROW_ON_ERROR);
				$observed = is_array($data) && ($data['uid'] ?? null) === $update['uid'] && is_string($data['etag'] ?? null);
				$status = !$observed || ($result['isError'] ?? false) ? 'uncertain' : ($data['alarmReceipt']['status'] ?? 'applied');
				if (!in_array($status, ['applied', 'partial', 'uncertain'], true)) {
					$status = 'uncertain';
				}
				$receipt['items'][$index] = ['status' => $status] + (isset($data['etag']) && is_string($data['etag']) ? ['etag' => $data['etag']] : []);
			} catch (\Throwable $e) {
				$this->logger->warning('MCP calendar batch step failed: {exception_detail}', ['app' => 'mcp', 'exception_detail' => ToolRegistry::loggable($e)]);
				$status = 'uncertain';
			}
			if ($receipt['items'][$index] !== $pending) {
				$this->receipts->save($state, $userId, $receipt);
			}
			if ($status !== 'applied') {
				break;
			}
		}
		$receipt['status'] = 'finished';
		$receipt['message'] = Translator::t('Review every item. The batch is not atomic; do not retry partial or uncertain items automatically.');
		$this->receipts->save($state, $userId, $receipt);
		return ToolResult::json($receipt);
	}

	/** @return array<string, mixed> */
	public function status(string $state, string $userId): array {
		$receipt = $this->receipts->find($state, $userId);
		if ($receipt === null) {
			throw CalendarException::notFound();
		}
		return ToolResult::json($receipt);
	}

}
