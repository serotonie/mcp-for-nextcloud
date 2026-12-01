<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Calendar;

use OCA\DAV\CalDAV\CalDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Editing\BatchReceiptStore;
use OCA\Mcp\Modules\Calendar\Integration\DavCalendarStore;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient};
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

final class CalendarBatchHttpTest extends IntegrationTestCase {
	private ?IUser $actor = null;
	private ?string $service = null;

	protected function tearDown(): void {
		if ($this->actor !== null) {
			$qb = $this->official()->getQueryBuilder();
			$qb->delete(BatchReceiptStore::TABLE)
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->actor->getUID())))
				->executeStatement();
			$this->actor->delete();
		}
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY)
				: $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	public function testPreviewAndConfirmFiveEventsThroughTheRealEndpoint(): void {
		if (!AppEnablement::forAnyone(Server::get(IAppManager::class), 'calendar')) {
			$this->markTestSkipped('The Calendar app is not enabled in this cell; see provision.log');
		}
		$uid = 'mcpbatch' . bin2hex(random_bytes(5));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertNotFalse($user);
		$this->actor = $user;
		$config = Server::get(IConfig::class);
		$this->service = $config->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		$policy->setGrant($uid, 'calendar', 'edit', true);

		$backend = Server::get(CalDavBackend::class);
		$id = $backend->createCalendar('principals/users/' . $uid, 'batch', ['{DAV:}displayname' => 'Batch fixture']);
		$store = Server::get(DavCalendarStore::class);
		$updates = [];
		foreach (range(1, 5) as $number) {
			$name = 'batch-' . $number;
			$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP test//EN\r\nBEGIN:VEVENT\r\nUID:$name\r\nDTSTAMP:20300101T000000Z\r\nDTSTART:20310601T090000Z\r\nDTEND:20310601T100000Z\r\nSUMMARY:Before $number\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
			$backend->createCalendarObject($id, $name . '.ics', $ics);
			$row = $store->object($id, $name . '.ics');
			self::assertNotNull($row);
			$updates[] = ['calendar' => '/remote.php/dav/calendars/' . $uid . '/batch/', 'uid' => $name,
				'etag' => $row['etag'], 'summary' => 'After ' . $number];
		}

		$client = new McpClient(LoginFactory::basic($uid));
		$preview = $client->tool('calendar_update_events_batch', ['updates' => $updates]);
		self::assertTrue($preview->ok(), $preview->describe());
		$plan = $preview->structured();
		self::assertTrue($plan['requiresConfirmation']);
		self::assertCount(5, $plan['items']);
		foreach (range(1, 5) as $number) {
			self::assertStringContainsString('SUMMARY:Before ' . $number, $store->object($id, 'batch-' . $number . '.ics')['data']);
		}
		$args = ['updates' => $updates, 'nonce' => $plan['nonce'], 'expires_at' => $plan['expires_at'],
			'plan_state' => $plan['plan_state'], 'confirm' => true];
		$confirmed = $client->tool('calendar_update_events_batch', $args);
		self::assertTrue($confirmed->ok(), $confirmed->describe());
		$receipt = $confirmed->json();
		self::assertSame(array_fill(0, 5, 'applied'), array_column($receipt['items'], 'status'));
		foreach (range(1, 5) as $number) {
			self::assertStringContainsString('SUMMARY:After ' . $number, $store->object($id, 'batch-' . $number . '.ics')['data']);
		}
		$again = $client->tool('calendar_update_events_batch', $args);
		self::assertTrue($again->ok(), $again->describe());
		self::assertSame($receipt, $again->json());
		$status = $client->tool('calendar_batch_status', ['plan_state' => $plan['plan_state']]);
		self::assertTrue($status->ok(), $status->describe());
		self::assertSame($receipt, $status->json());
	}

	public function testReceiptClaimIsUniqueAcrossDatabaseConnections(): void {
		$first = new BatchReceiptStore($this->official());
		$second = new BatchReceiptStore($this->openIndependentConnection());
		$state = bin2hex(random_bytes(32));
		$actor = 'fixture-' . bin2hex(random_bytes(6));
		try {
			self::assertTrue($first->claim($state, $actor, time(), ['items' => [['status' => 'uncertain']]]));
			self::assertFalse($second->claim($state, $actor, time(), ['items' => []]));
			self::assertNull($second->find($state, 'another-user'));
			$first->save($state, $actor, ['items' => [['status' => 'applied']]]);
			self::assertSame('applied', $second->find($state, $actor)['items'][0]['status']);
		} finally {
			$qb = $this->official()->getQueryBuilder();
			$qb->delete(BatchReceiptStore::TABLE)
				->where($qb->expr()->eq('plan_state', $qb->createNamedParameter($state)))
				->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($actor)))
				->executeStatement();
		}
	}
}
