<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Modules\Calendar\Editing\BatchReceiptStore;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use PHPUnit\Framework\TestCase;

final class CalendarBatchTest extends TestCase {
	private CalendarWritesScene $scene;
	private EffectsGate $gate;
	private BatchReceiptStore $receipts;

	protected function setUp(): void {
		$this->scene = new CalendarWritesScene();
		$this->scene->event(1, 'one', 'First');
		$this->scene->event(1, 'two', 'Second');
		$this->scene->event(3, 'shared', 'Shared');
		$this->receipts = new class extends BatchReceiptStore {
			private array $rows = [];
			public ?\Closure $beforeSave = null;
			public function __construct() {}
			public function claim(string $state, string $userId, int $now, array $receipt): bool {
				if (isset($this->rows[$state])) { return false; }
				$this->rows[$state] = [$userId, $receipt];
				return true;
			}
			public function find(string $state, string $userId): ?array {
				return ($this->rows[$state][0] ?? null) === $userId ? $this->rows[$state][1] : null;
			}
			public function save(string $state, string $userId, array $receipt): void {
				if (($this->rows[$state][0] ?? null) !== $userId) { throw new \RuntimeException('Missing receipt'); }
				if ($this->beforeSave !== null) { ($this->beforeSave)($receipt); }
				$this->rows[$state][1] = $receipt;
			}
			public function prune(int $now): void {}
		};
		$this->gate = new EffectsGate($this);
		$this->gate->data()->system['secret'] = 'test-secret';
		$this->gate->policy()->setGlobalEnabled(true);
		$this->gate->policy()->setEligible(EffectsGate::USER, true);
		$this->gate->policy()->setConnected(EffectsGate::USER, true);
		$users = CalendarWritesScene::users($this);
		$this->gate->serve(fn (): array => [CalendarEffectsWiring::module($this, $this->scene->store, $this->scene->dav, $this->gate->config(), $users, $this->receipts, $this->gate->access(), $this->gate->policy())]);
	}

	public function testPreviewConfirmAndDuplicateSubmission(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		self::assertCount(2, $plan->items);
		self::assertSame([], $this->scene->dav->calls);
		$args = $this->confirmed($updates, $plan);
		$result = $this->receipt($this->gate->call('calendar_update_events_batch', $args)['body']);
		self::assertSame(['applied', 'applied'], array_column($result['items'], 'status'));
		self::assertCount(2, $this->scene->dav->calls);
		$again = $this->receipt($this->gate->call('calendar_update_events_batch', $args)['body']);
		self::assertSame($result, $again);
		self::assertCount(2, $this->scene->dav->calls);
		$status = $this->receipt($this->gate->call('calendar_batch_status', ['plan_state' => $plan->plan_state])['body']);
		self::assertSame($result, $status);
	}

	public function testBatchWriteEffectContract(): void {
		$flow = (new CriticalFlow('update-events-batch', 'calendar_update_events_batch', 'calendar', 'edit',
			fn (): array => ['updates' => [$this->update('one'), $this->update('two')]],
			fn (): array => $this->scene->state()))
			->confirmingWith(static function (object $body, array $arguments): array {
				$plan = $body->result->structuredContent;
				return $arguments + ['confirm' => true, 'nonce' => $plan->nonce,
					'expires_at' => $plan->expires_at, 'plan_state' => $plan->plan_state];
			})
			->withoutPlanChanged('Stale event ETags are refused without writing rather than returning a new plan.')
			->withoutVisibility(CalendarWritesScene::NO_VISIBILITY);
		(new FlowRunner($this, $this->gate, 'calendar'))->run($flow);
		self::assertCount(2, $this->scene->dav->calls);
	}

	public function testTamperingStaleEtagAndDuplicateEventNeverWrite(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		$tampered = $updates;
		$tampered[1]['summary'] = 'Different';
		$body = $this->gate->call('calendar_update_events_batch', $this->confirmed($tampered, $plan))['body'];
		self::assertTrue($body->result->isError ?? false);
		$this->scene->store->objects[1]['two.ics']['etag'] = '"changed"';
		$body = $this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body'];
		self::assertTrue($body->result->isError ?? false);
		$body = $this->gate->call('calendar_update_events_batch', ['updates' => [$updates[0], $updates[0]]])['body'];
		self::assertTrue($body->result->isError ?? false);
		self::assertSame([], $this->scene->dav->calls);
	}

	public function testSharedCalendarNeedsAcknowledgement(): void {
		$updates = [$this->update('shared', 3, CalendarWritesScene::TEAM)];
		$plan = $this->preview($updates);
		$args = $this->confirmed($updates, $plan);
		$body = $this->gate->call('calendar_update_events_batch', $args)['body'];
		self::assertTrue($body->result->isError ?? false);
		self::assertSame([], $this->scene->dav->calls);
		$args['confirm_shared'] = true;
		$result = $this->receipt($this->gate->call('calendar_update_events_batch', $args)['body']);
		self::assertSame('applied', $result['items'][0]['status']);
	}

	public function testPreviewShowsEachEventAndItsWarnings(): void {
		$first = $this->update('one') + ['start' => '2026-10-01T12:15:00Z', 'end' => '2026-10-01T13:15:00Z'];
		$body = $this->gate->call('calendar_update_events_batch', ['updates' => [$first, $this->update('two')]])['body'];
		self::assertFalse($body->result->isError ?? isset($body->error), json_encode($body));
		$plan = $body->result->structuredContent;
		$text = $body->result->content[0]->text;
		self::assertStringContainsString('Event 1', $text);
		self::assertStringContainsString('Event 2', $text);
		self::assertNotEmpty($plan->items[0]->warnings);
		self::assertStringContainsString('Overlaps Second', $plan->items[0]->warnings[0]->message);
		self::assertStringContainsString('Overlaps Second', $text);
	}

	public function testUncertainStepStopsAndStatusDoesNotRetry(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		$pendingSaves = 0;
		$this->receipts->beforeSave = static function (array $receipt) use (&$pendingSaves): void {
			if ($receipt['status'] === 'running_or_interrupted' && $receipt['items'][0]['status'] === 'uncertain' && ++$pendingSaves > 1) {
				throw new \RuntimeException('Unchanged receipt update matched no changed rows');
			}
		};
		$this->scene->dav->failureFor['update'] = new \RuntimeException('simulated interruption');
		$result = $this->receipt($this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body']);
		self::assertSame(['uncertain', 'not_attempted'], array_column($result['items'], 'status'));
		self::assertCount(1, $this->scene->dav->calls);
		self::assertSame($result, $this->receipt($this->gate->call('calendar_batch_status', ['plan_state' => $plan->plan_state])['body']));
		self::assertCount(1, $this->scene->dav->calls);
	}

	public function testCrashAfterWriteLeavesDurableUncertainReceipt(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		$this->receipts->beforeSave = static function (array $receipt): void {
			if ($receipt['items'][0]['status'] === 'applied') {
				throw new \RuntimeException('simulated lost receipt');
			}
		};
		$body = $this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body'];
		self::assertTrue($body->result->isError ?? false);
		self::assertCount(1, $this->scene->dav->calls);
		$result = $this->receipt($this->gate->call('calendar_batch_status', ['plan_state' => $plan->plan_state])['body']);
		self::assertSame('running_or_interrupted', $result['status']);
		self::assertSame(['uncertain', 'not_attempted'], array_column($result['items'], 'status'));
	}

	public function testConflictAfterFirstWriteStopsBeforeSecond(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		$this->receipts->beforeSave = function (array $receipt): void {
			if ($receipt['items'][0]['status'] === 'applied') {
				$this->scene->store->objects[1]['two.ics']['etag'] = '"changed"';
			}
		};
		$result = $this->receipt($this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body']);
		self::assertSame(['applied', 'failed'], array_column($result['items'], 'status'));
		self::assertCount(1, $this->scene->dav->calls);
	}

	public function testRevokedGrantStopsBeforeTheNextEvent(): void {
		$updates = [$this->update('one'), $this->update('two')];
		$plan = $this->preview($updates);
		$otherRequest = InMemoryConfig::policy($this->gate->config(), new InMemoryOAuthStore());
		$this->receipts->beforeSave = static function (array $receipt) use ($otherRequest): void {
			if ($receipt['items'][0]['status'] === 'applied') {
				$otherRequest->setGrant(EffectsGate::USER, 'calendar', 'edit', false);
			}
		};
		$result = $this->receipt($this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body']);
		self::assertSame(['applied', 'failed'], array_column($result['items'], 'status'));
		self::assertCount(1, $this->scene->dav->calls);
	}

	public function testExpiredConfirmationCannotClaimOrWrite(): void {
		$update = $this->update('one');
		$updates = [['calendar' => $update['calendar'], 'uid' => $update['uid'], 'summary' => $update['summary'], 'etag' => $update['etag']]];
		$nonce = str_repeat('a', 32);
		$expires = strtotime(CalendarEffectsWiring::NOW);
		$state = (new PlanState($this->gate->config()))->of('calendar_update_events_batch', EffectsGate::USER,
			['updates' => $updates, 'nonce' => $nonce, 'expires_at' => $expires]);
		$body = $this->gate->call('calendar_update_events_batch', [
			'updates' => $updates, 'nonce' => $nonce, 'expires_at' => $expires, 'plan_state' => $state, 'confirm' => true,
		])['body'];
		self::assertTrue($body->result->isError ?? false);
		self::assertStringContainsString('expired', $body->result->content[0]->text);
		self::assertNull($this->receipts->find($state, EffectsGate::USER));
		self::assertSame([], $this->scene->dav->calls);
	}

	public function testInvitationChangesAndOversizedBatchesAreRejected(): void {
		$update = $this->update('one');
		foreach ([
			[$update + ['attendees' => ['bob']]],
			[$update + ['send_invitations' => true]],
			array_fill(0, 6, $update),
		] as $updates) {
			$body = $this->gate->call('calendar_update_events_batch', ['updates' => $updates])['body'];
			self::assertTrue(isset($body->error) || ($body->result->isError ?? false));
		}
		self::assertSame([], $this->scene->dav->calls);
	}

	public function testBatchAndStatusNeverExposeEventAttachments(): void {
		$row = $this->scene->store->objects[1]['one.ics'];
		$ics = str_replace('END:VEVENT', "ATTACH:https://cloud.example.invalid/secret-document.pdf\r\nEND:VEVENT", $row['data']);
		$this->scene->store->addObject(1, 'one.ics', $ics);
		$updates = [$this->update('one')];
		$plan = $this->preview($updates);
		self::assertStringNotContainsString('secret-document.pdf', json_encode($plan));
		$body = $this->gate->call('calendar_update_events_batch', $this->confirmed($updates, $plan))['body'];
		self::assertStringNotContainsString('secret-document.pdf', json_encode($body));
		$status = $this->gate->call('calendar_batch_status', ['plan_state' => $plan->plan_state])['body'];
		self::assertStringNotContainsString('secret-document.pdf', json_encode($status));
		self::assertStringContainsString('secret-document.pdf', $this->scene->store->objects[1]['one.ics']['data']);
	}

	private function update(string $uid, int $calendar = 1, string $path = CalendarWritesScene::PERSONAL): array {
		return ['calendar' => $path, 'uid' => $uid, 'etag' => $this->scene->store->objects[$calendar][$uid . '.ics']['etag'], 'summary' => 'Updated'];
	}

	private function preview(array $updates): object {
		$body = $this->gate->call('calendar_update_events_batch', ['updates' => $updates])['body'];
		self::assertFalse($body->result->isError ?? isset($body->error), json_encode($body));
		return $body->result->structuredContent;
	}

	private function confirmed(array $updates, object $plan): array {
		return ['updates' => $updates, 'nonce' => $plan->nonce, 'expires_at' => $plan->expires_at, 'plan_state' => $plan->plan_state, 'confirm' => true];
	}

	private function receipt(object $body): array {
		self::assertFalse($body->result->isError ?? isset($body->error), json_encode($body));
		return json_decode($body->result->content[0]->text, true, 512, JSON_THROW_ON_ERROR);
	}
}
