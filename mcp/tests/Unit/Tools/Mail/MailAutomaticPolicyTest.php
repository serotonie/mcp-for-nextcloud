<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\MailAutomaticPolicy;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Mcp\Tools\UnknownToolException;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageFlaggedEvent.php';
require_once __DIR__ . '/../../../stubs/OCA/Mail/Events/MessageDeletedEvent.php';

final class MailAutomaticPolicyTest extends TestCase {
	private FakeMailMessageApp $app;
	private MailAutomaticPolicy $automatic;
	private InMemoryConfig $config;
	private ToolRegistry $registry;
	private \OCA\Mcp\Access\Grants\GrantPolicy $grants;

	protected function setUp(): void {
		$this->app = (new FakeMailMessageApp())->withAccount(1, 'alice', 'Work', 'alice@example.com')
			->withAccount(2, 'alice', 'Other', 'other@example.com')
			->withFolder(1, ['id' => 5, 'name' => 'INBOX', 'delimiter' => '/'])
			->withFolder(1, ['id' => 6, 'name' => 'INBOX/Child', 'delimiter' => '/'])
			->withFolder(1, ['id' => 7, 'name' => 'INBOX-other', 'delimiter' => '/'])
			->withFolder(1, ['id' => 8, 'name' => 'Drafts', 'delimiter' => '/'])
			->withFolder(2, ['id' => 9, 'name' => 'INBOX', 'delimiter' => '/'])
			->withMessage(6, ['id' => 50]);
		$this->app->accountSettings[1] = ['drafts' => 8];
		$this->app->folderMetadataAvailable = true;
		$this->config = new InMemoryConfig();
		$config = $this->config->mock($this);
		$this->automatic = new MailAutomaticPolicy($config, new MailGateway($this->app));
		$grants = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$this->grants = $grants;
		foreach (['flags', 'move', 'draft', 'send'] as $grant) {
			$grants->setGrant('alice', 'mail', $grant, true);
		}
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturnCallback(static fn (string $app): bool => $app === 'mail');
		$apps->method('getAppVersion')->willReturn('5.12.5');
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($this->createStub(IUser::class));
		$module = MailMessageToolsRegistryTest::module($this, $this->app, '5.12.5', $grants, $this->automatic);
		$this->registry = new ToolRegistry([$module], $grants, $apps, $users, new NullLogger());
	}

	public function testFlagsNeedEachOperationAndStayWithinAccountAndFolderHierarchy(): void {
		$args = ['message_id' => 50, 'seen' => true];
		self::assertTrue($this->registry->call('mail_set_flags', $args, 'alice')['structuredContent']['requiresConfirmation']);
		$this->save([['account' => 1, 'folder' => 5, 'operations' => ['seen']]]);
		$preview = $this->registry->call('mail_set_flags', $args + ['confirm' => false], 'alice');
		self::assertTrue($preview['structuredContent']['requiresConfirmation']);
		self::assertSame([], $this->app->messages[50]['serverFlags']);
		$result = $this->registry->call('mail_set_flags', $args + ['plan_state' => 'forged'], 'alice');
		self::assertArrayNotHasKey('isError', $result);
		self::assertSame(['\\seen'], $this->app->messages[50]['serverFlags']);
		$result = $this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => false], 'alice');
		self::assertArrayNotHasKey('isError', $result);
		self::assertSame([], $this->app->messages[50]['serverFlags']);
		$both = $this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => true, 'flagged' => true], 'alice');
		self::assertTrue($both['structuredContent']['requiresConfirmation']);
		self::assertSame([], $this->app->messages[50]['serverFlags']);
		$this->app->withMessage(7, ['id' => 51])->withMessage(9, ['id' => 52]);
		foreach ([51, 52] as $id) {
			self::assertTrue($this->registry->call('mail_set_flags', ['message_id' => $id, 'seen' => true], 'alice')['structuredContent']['requiresConfirmation']);
		}
		self::assertSame([], $this->automatic->rules('bob'));
	}

	public function testMoveNeedsBothFoldersAndDraftNeedsItsOwnRule(): void {
		$this->save([['account' => 1, 'folder' => 5, 'operations' => ['move']]]);
		$move = ['message_id' => 50, 'mailbox_id' => 7];
		self::assertTrue($this->registry->call('mail_move_message', $move, 'alice')['structuredContent']['requiresConfirmation']);
		self::assertSame([], $this->app->moved);
		$draft = ['account_id' => 1, 'subject' => 'Hello'];
		self::assertTrue($this->registry->call('mail_create_draft', $draft, 'alice')['structuredContent']['requiresConfirmation']);
		$this->save([
			['account' => 1, 'folder' => 5, 'operations' => ['move']],
			['account' => 1, 'folder' => 7, 'operations' => ['move']],
			['account' => 1, 'folder' => 8, 'operations' => ['draft']],
		]);
		self::assertArrayNotHasKey('isError', $this->registry->call('mail_move_message', $move, 'alice'));
		self::assertCount(1, $this->app->moved);
		self::assertArrayNotHasKey('isError', $this->registry->call('mail_create_draft', $draft, 'alice'));
		self::assertCount(1, $this->app->drafts);
	}

	public function testRenamedRootAndRevokedRulesFailClosed(): void {
		$this->save([['account' => 1, 'folder' => 5, 'operations' => ['seen']]]);
		$this->app->folders[5]['name'] = 'Renamed';
		self::assertTrue($this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => true], 'alice')['structuredContent']['requiresConfirmation']);
		$this->app->folders[5]['name'] = 'INBOX';
		$this->automatic->save('alice', []);
		self::assertTrue($this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => true], 'alice')['structuredContent']['requiresConfirmation']);
	}

	public function testCannotConfigureUnknownFoldersOrOperations(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->save([['account' => 1, 'folder' => 5, 'operations' => ['send']]]);
	}

	public function testRevokedAdministratorGrantStillBlocksAutomaticWrites(): void {
		$this->save([['account' => 1, 'folder' => 5, 'operations' => ['seen']]]);
		$this->grants->setGrant('alice', 'mail', 'flags', false);
		$this->expectException(UnknownToolException::class);
		$this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => true], 'alice');
	}

	public function testCorruptedPolicyDoesNotAllowWrites(): void {
		$this->config->user['alice']['mcp']['mail_automatic_rules'] = '{"broken": true}';
		$result = $this->registry->call('mail_set_flags', ['message_id' => 50, 'seen' => true], 'alice');
		self::assertTrue($result['isError'] ?? false);
		self::assertSame([], $this->app->messages[50]['serverFlags']);
	}

	public function testSendNeverUsesAutomaticRules(): void {
		$this->app->withFolder(1, ['id' => 10, 'name' => 'Sent']);
		$this->app->accountSettings[1]['sent'] = 10;
		$this->save([['account' => 1, 'folder' => 8, 'operations' => ['draft']]]);
		$result = $this->registry->call('mail_send_message', ['account_id' => 1, 'to' => ['bob@example.com'], 'subject' => 'Hi'], 'alice');
		self::assertTrue($result['structuredContent']['requiresConfirmation']);
		self::assertSame([], $this->app->outbox);
	}

	public function testSavingRejectsFolderRenamedSinceItWasDisplayed(): void {
		$account = $this->automatic->accounts('alice')[0];
		$folder = $account['folders'][0];
		$this->app->folders[5]['name'] = 'Renamed';
		$this->expectException(\InvalidArgumentException::class);
		$this->automatic->save('alice', [[
			'account' => $account['id'], 'email' => $account['email'], 'owner' => $account['owner'],
			'folder' => $folder['id'], 'name' => $folder['name'], 'delimiter' => $folder['delimiter'],
			'operations' => ['seen'],
		]]);
	}

	private function save(array $rules): void {
		$accounts = array_column($this->automatic->accounts('alice'), null, 'id');
		foreach ($rules as &$rule) {
			$account = $accounts[$rule['account']];
			$folder = array_column($account['folders'], null, 'id')[$rule['folder']];
			$rule += ['email' => $account['email'], 'owner' => $account['owner'],
				'name' => $folder['name'], 'delimiter' => $folder['delimiter']];
		}
		$this->automatic->save('alice', $rules);
	}
}
