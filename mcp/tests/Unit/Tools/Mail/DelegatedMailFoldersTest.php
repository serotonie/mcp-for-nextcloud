<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Modules\Mail\Integration\DelegatedMailFolders;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use PHPUnit\Framework\TestCase;

final class DelegatedMailFoldersTest extends TestCase {
	public function testAccessRequiresCurrentDelegationAndFolderGrant(): void {
		$account = $this->account(12, 'owner');
		$folder = $this->folder(42, 12, 'INBOX.Nestor');
		$otherFolder = $this->folder(43, 12, 'INBOX');
		$delegated = [$account];
		$service = new class($delegated) {
			public function __construct(public array &$delegated) {}
			public function findDelegatedAccounts(string $uid): array { return $this->delegated; }
		};
		$mail = $this->createMock(MailServices::class);
		$mail->method('delegatedAccounts')->willReturnCallback(fn (string $uid): array => $service->findDelegatedAccounts($uid));
		$permissions = $this->createMock(ResourcePermissions::class);
		$permissions->method('allows')->willReturnCallback(
			static fn (string $uid, string $module, string $id, string $op, array $ops): bool =>
				$uid === 'nestor' && $module === 'mail_delegated' && $id === '12:42' && $op === 'access' && $ops === ['access']
		);
		$policy = new DelegatedMailFolders($mail, $permissions);

		$this->assertTrue($policy->allows('nestor', $account, $folder));
		$this->assertFalse($policy->allows('nestor', $account, $otherFolder));
		$this->assertFalse($policy->allows('nestor', $account, $this->folder(42, 99, 'wrong account')));
		$delegated = [];
		$this->assertFalse($policy->allows('nestor', $account, $folder));
	}

	public function testResourcesOnlyEnumerateDelegatedFolders(): void {
		$account = $this->account(12, 'owner');
		$service = new class($account) {
			public function __construct(private object $account) {}
			public function findDelegatedAccounts(string $uid): array { return [$this->account]; }
		};
		$folder = $this->folder(42, 12, 'INBOX.Nestor');
		$mapper = new class($folder) {
			public function __construct(private object $folder) {}
			public function findAll(object $account): array { return [$this->folder]; }
		};
		$mail = $this->createMock(MailServices::class);
		$mail->method('delegatedAccounts')->willReturnCallback(fn (string $uid): array => $service->findDelegatedAccounts($uid));
		$mail->method('mailboxMapper')->willReturn($mapper);
		$policy = new DelegatedMailFolders($mail, $this->createMock(ResourcePermissions::class));

		$this->assertSame([['id' => '12:42', 'name' => 'owner@example.test - INBOX.Nestor']], $policy->resources('nestor'));
	}

	public function testOlderMailWithoutDelegationReturnsNoAccounts(): void {
		$mail = new class extends FakeMailApp {
			public function accountService(string $userId): object { return new \stdClass(); }
		};
		$this->assertSame([], $mail->delegatedAccounts('nestor'));
	}

	private function account(int $id, string $owner): object {
		return new class($id, $owner) {
			public function __construct(private int $id, private string $owner) {}
			public function getId(): int { return $this->id; }
			public function getUserId(): string { return $this->owner; }
			public function getEmail(): string { return $this->owner . '@example.test'; }
		};
	}

	private function folder(int $id, int $account, string $name): object {
		return new class($id, $account, $name) {
			public function __construct(private int $id, private int $account, private string $name) {}
			public function getId(): int { return $this->id; }
			public function getAccountId(): int { return $this->account; }
			public function getName(): string { return $this->name; }
		};
	}
}
