<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Controller\ExtensionResourcesController;
use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Integration\DelegatedMailFolders;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

#[Group('mail')]
final class McpMailDelegatedTest extends IntegrationTestCase {
	use MailCellRows;

	public function testNativeDelegationAndFolderGrantAreBothRequired(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1' || version_compare((string)getenv('MCP_IT_MAIL_VERSION'), '5.13.0', '<')) {
			$this->markTestSkipped('Mail 5.13 delegation cell only');
		}
		Server::get(IAppManager::class)->loadApp('mail');
		$alice = MailActor::ALICE;
		$bob = MailActor::BOB;
		$accountId = $this->account($alice);
		$allowed = $this->mailbox($accountId, 'Reading');
		$denied = $this->mailbox($accountId, 'INBOX');
		$allowedMessage = $this->messageIds($allowed)[0];
		$deniedMessage = $this->messageIds($denied)[0];
		$account = Server::get('OCA\\Mail\\Service\\AccountService')->find($alice, $accountId);
		$delegation = Server::get('OCA\\Mail\\Service\\DelegationService');
		$permissions = Server::get(ResourcePermissions::class);
		$grants = Server::get(GrantPolicy::class);
		$grants->setGrant($bob, 'mail', 'read', true);
		foreach (['messages', 'flags', 'move', 'draft', 'send'] as $operation) {
			$grants->setGrant($bob, 'mail', $operation, true);
		}
		$delegation->delegate($account, $bob, $alice);
		try {
			$container = (new Application())->getContainer();
			$controller = $container->get(ExtensionResourcesController::class);
			$this->assertContains(DelegatedMailFolders::MODULE, array_column($controller->index()->getData()['modules'], 'id'));
			$view = $controller->show($bob, DelegatedMailFolders::MODULE);
			$this->assertSame(200, $view->getStatus());
			$this->assertContains($accountId . ':' . $allowed, array_column($view->getData()['resources'], 'id'));
			$before = $this->calls($bob, [['mail_list_accounts', []]]);
			$this->assertNotContains($accountId, array_column($this->decoded($before[0])['accounts'], 'id'));
			$state = $permissions->read($bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS);
			$request = $this->createMock(IRequest::class);
			$request->method('getParam')->willReturnCallback(static fn (string $name, mixed $default = null): mixed => match ($name) {
				'revision' => $state['revision'],
				'rules' => [$accountId . ':' . $allowed => ['access']],
				default => $default,
			});
			$session = Server::get(IUserSession::class);
			$previous = $session->getUser();
			$session->setUser(Server::get(IUserManager::class)->get($alice));
			try {
				$editor = new ExtensionResourcesController('mcp', $request, $permissions, Server::get(IUserManager::class),
					$session, Server::get(IAppManager::class), Server::get(LoggerInterface::class), $container);
				$this->assertSame(200, $editor->update($bob, DelegatedMailFolders::MODULE)->getStatus());
				$this->assertSame(409, $editor->update($bob, DelegatedMailFolders::MODULE)->getStatus());
			} finally {
				$session->setUser($previous);
			}

			$results = $this->calls($bob, [
				['mail_list_accounts', []],
				['mail_list_mailboxes', ['account_id' => $accountId]],
				['mail_list_messages', ['mailbox_id' => $allowed]],
				['mail_list_messages', ['mailbox_id' => $denied]],
				['mail_read_message', ['message_id' => $allowedMessage]],
				['mail_read_message', ['message_id' => $deniedMessage]],
				['mail_search_messages', ['account_id' => $accountId]],
			]);
			$this->assertContains($accountId, array_column($this->decoded($results[0])['accounts'], 'id'));
			$this->assertSame([$allowed], array_column($this->decoded($results[1])['mailboxes'], 'id'));
			$this->assertContains($allowedMessage, array_column($this->decoded($results[2])['messages'], 'id'));
			$this->assertTrue($results[3]['isError'] ?? false);
			$this->assertFalse($results[4]['isError'] ?? false);
			$this->assertTrue($results[5]['isError'] ?? false);
			$this->assertSame([$allowed], array_column($this->decoded($results[6])['folders'], 'mailboxId'));

			$flags = $this->mailbox($accountId, 'Flags');
			$move = $this->mailbox($accountId, 'Move');
			$moveTarget = $this->mailbox($accountId, 'Move target');
			$drafts = $this->mailbox($accountId, 'Drafts');
			$sent = $this->mailbox($accountId, 'Sent');
			$flagMessage = $this->subjects($flags)['Flag delegated'];
			$moveMessage = $this->subjects($move)['Move delegated'];
			$draftArgs = ['account_id' => $accountId, 'to' => ['ok@example.com'], 'subject' => 'Draft test', 'body' => 'Test'];
			$sendArgs = ['account_id' => $accountId, 'to' => ['ok@example.com'], 'subject' => 'Send test', 'body' => 'Test'];
			$refused = $this->calls($bob, [
				['mail_set_flags', ['message_id' => $flagMessage, 'seen' => true]],
				['mail_move_message', ['message_id' => $allowedMessage, 'mailbox_id' => $moveTarget]],
				['mail_create_draft', $draftArgs],
				['mail_send_message', $sendArgs],
			]);
			foreach ($refused as $result) {
				$this->assertTrue($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
			}
			$state = $permissions->read($bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS);
			$rules = [];
			foreach ([$allowed, $flags, $move, $moveTarget, $drafts, $sent] as $folder) {
				$rules[$accountId . ':' . $folder] = ['access'];
			}
			$this->assertTrue($permissions->save($alice, $bob, DelegatedMailFolders::MODULE,
				DelegatedMailFolders::OPERATIONS, $state['revision'], $rules));
			$flag = $this->confirm($bob, 'mail_set_flags', ['message_id' => $flagMessage, 'seen' => true]);
			$this->assertTrue($this->decoded($flag)['flags']['seen']);
			$moved = $this->confirm($bob, 'mail_move_message', ['message_id' => $moveMessage, 'mailbox_id' => $moveTarget]);
			$this->assertTrue($this->decoded($moved)['moved']);
			$draft = $this->confirm($bob, 'mail_create_draft', $draftArgs);
			$this->assertTrue($this->decoded($draft)['created']);
			$sentResult = $this->confirm($bob, 'mail_send_message', $sendArgs);
			$this->assertTrue($this->decoded($sentResult)['sent']);

			$state = $permissions->read($bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS);
			$this->assertTrue($permissions->save($alice, $bob, DelegatedMailFolders::MODULE,
				DelegatedMailFolders::OPERATIONS, $state['revision'], []));
			$revoked = $this->calls($bob, [['mail_read_message', ['message_id' => $allowedMessage]]]);
			$this->assertTrue($revoked[0]['isError'] ?? false);
			$state = $permissions->read($bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS);
			$this->assertTrue($permissions->save($alice, $bob, DelegatedMailFolders::MODULE,
				DelegatedMailFolders::OPERATIONS, $state['revision'], [$accountId . ':' . $allowed => ['access']]));
			$delegation->unDelegate($account, $bob, $alice);
			$revoked = $this->calls($bob, [['mail_read_message', ['message_id' => $allowedMessage]]]);
			$this->assertTrue($revoked[0]['isError'] ?? false);
		} finally {
			$delegation->unDelegate($account, $bob, $alice);
			$state = $permissions->read($bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS);
			$permissions->save($alice, $bob, DelegatedMailFolders::MODULE, DelegatedMailFolders::OPERATIONS, $state['revision'], []);
			foreach (['messages', 'flags', 'move', 'draft', 'send'] as $operation) {
				$grants->setGrant($bob, 'mail', $operation, false);
			}
		}
	}

	private function calls(string $user, array $calls): array {
		return array_column(MailActor::run($user, 'calls', ['calls' => $calls]), 'result');
	}

	private function confirm(string $user, string $tool, array $arguments): array {
		$plan = $this->calls($user, [[$tool, $arguments]])[0];
		$this->assertTrue($plan['structuredContent']['requiresConfirmation'] ?? false, json_encode($plan, JSON_THROW_ON_ERROR));
		$result = $this->calls($user, [[$tool, $arguments + [
			'confirm' => true, PlanState::ARGUMENT => $plan['structuredContent'][PlanState::ARGUMENT],
		]]])[0];
		$this->assertFalse($result['isError'] ?? false, json_encode($result, JSON_THROW_ON_ERROR));
		return $result;
	}
}
