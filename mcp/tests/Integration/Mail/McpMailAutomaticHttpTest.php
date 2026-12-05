<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\MailAutomaticPolicy;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCP\Server;

final class McpMailAutomaticHttpTest extends ExclusionTestCase {
	use MailCellRows;

	protected function tearDown(): void {
		if (getenv('MCP_IT_WITH_MAIL') === '1') {
			Server::get(MailAutomaticPolicy::class)->save(self::ALICE, []);
			Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', 'flags', false);
		}
		parent::tearDown();
	}

	public function testFolderRuleAllowsFlagsThroughAuthenticatedEndpoint(): void {
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Opt-in disposable Mail cell only');
		}
		$accountId = $this->account(self::ALICE);
		$folderId = $this->mailbox($accountId, 'Flags');
		$message = $this->subjects($folderId)['Flag target HTTP'];
		$uid = (int)$this->select('mail_messages', 'id', $message, 'id')[0]['uid'];
		$automatic = Server::get(MailAutomaticPolicy::class);
		$accounts = array_column($automatic->accounts(self::ALICE), null, 'id');
		$account = $accounts[$accountId];
		$folder = array_column($account['folders'], null, 'id')[$folderId];
		$automatic->save(self::ALICE, [[
			'account' => $accountId, 'folder' => $folderId,
			'email' => $account['email'], 'owner' => $account['owner'],
			'name' => $folder['name'], 'delimiter' => $folder['delimiter'],
			'operations' => ['seen'],
		]]);
		Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'mail', 'flags', true);
		$imap = $this->imap();
		foreach (['basic' => true, 'bearer' => false] as $kind => $seen) {
			$result = $this->mcp(self::ALICE, $kind)->tool('mail_set_flags', ['message_id' => $message, 'seen' => $seen]);
			self::assertTrue($result->ok(), $result->describe());
			self::assertFalse($result->isError(), $result->describe());
			$flags = $imap->state()['Flags']['flags'][$uid];
			self::assertSame($seen, in_array('\\Seen', $flags, true));
		}
		$preview = $this->mcp(self::ALICE, 'basic')->tool('mail_set_flags', ['message_id' => $message, 'seen' => true, 'confirm' => false]);
		self::assertTrue($preview->structured()['requiresConfirmation']);
		self::assertNotContains('\\Seen', $imap->state()['Flags']['flags'][$uid]);
		$imap->close();
	}
}
