<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mail\Exception\ClientException;
use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Modules\Mail\Integration\DelegatedMailFolders;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\Creation\MailDraftAccount;
use OCA\Mcp\Modules\Mail\Creation\MailDraftFolder;
use OCA\Mcp\Modules\Mail\Moving\MailMoveDestination;
use OCA\Mcp\Modules\Mail\Sending\MailSendAccount;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../stubs/OCA/Mail/Exception/ClientException.php';

final class DelegatedMailAccessTest extends TestCase {
	public function testOnlyGrantedFoldersAndMessagesAreVisibleAndRevocationIsImmediate(): void {
		$fixture = new DelegatedAccessFixture();
		$accounts = new MailGateway($fixture->services);
		$messages = new MailMessageGateway($fixture->services);

		$this->assertSame([12], array_column($accounts->accounts('nestor'), 'id'));
		$this->assertSame([42], array_column($accounts->mailboxes('nestor', $fixture->account), 'id'));
		$this->assertSame([42], array_map(static fn ($folder) => $folder->getId(), $messages->mailboxes('nestor', $fixture->account)));
		$this->assertNotNull($messages->mailbox('nestor', 42));
		$this->assertNull($messages->mailbox('nestor', 43));
		$this->assertNotNull($messages->message('nestor', 50));
		$this->assertNull($messages->message('nestor', 51));
		$this->assertSame([50], array_map(static fn ($message) => $message->getId(), $messages->thread('nestor', $fixture->account, 'thread')));

		$fixture->delegatedOwner = 'other-owner';
		$this->assertNull($messages->mailbox('nestor', 42));
		$fixture->delegatedOwner = 'owner';
		$fixture->granted = false;
		$this->assertNull($messages->message('nestor', 50));
		$this->assertNull($accounts->ownedAccount('nestor', 12));
		$fixture->granted = true;
		$fixture->delegated = false;
		$this->assertNull($messages->mailbox('nestor', 42));
		$this->assertSame([], $accounts->accounts('nestor'));
	}

	public function testWriteDestinationsMustAlsoBeGranted(): void {
		$fixture = new DelegatedAccessFixture();
		$accounts = new MailGateway($fixture->services);
		$messages = new MailMessageGateway($fixture->services);
		$send = new MailSendAccount($accounts, $messages);
		$draft = new MailDraftAccount($accounts, new MailDraftFolder($messages));
		$move = new MailMoveDestination($messages);
		$found = ['account' => $fixture->account, 'mailbox' => $messages->mailbox('nestor', 42), 'message' => $messages->message('nestor', 50)];

		foreach ([
			fn () => $send->resolve('nestor', 12),
			fn () => $draft->resolve('nestor', 12),
			fn () => $move->resolve('nestor', $found, 43),
		] as $resolve) {
			try {
				$resolve();
				$this->fail('A disallowed destination was accepted');
			} catch (ToolFailure) {
				$this->addToAssertionCount(1);
			}
		}
		$fixture->allowOtherFolder = true;
		$this->assertSame(43, $send->resolve('nestor', 12)['sent']->getId());
		$this->assertSame(43, $draft->resolve('nestor', 12)[1]->getId());
		$this->assertSame(43, $move->resolve('nestor', $found, 43)['mailbox']->getId());
	}
}

final class DelegatedAccessFixture {
	public bool $granted = true;
	public bool $delegated = true;
	public bool $allowOtherFolder = false;
	public string $delegatedOwner = 'owner';
	public object $account;
	public MailServices $services;

	public function __construct() {
		$this->account = new class {
			public function getId(): int { return 12; }
			public function getUserId(): string { return 'owner'; }
			public function getName(): string { return 'Work'; }
			public function getEmail(): string { return 'owner@example.test'; }
			public function getEMailAddress(): string { return 'owner@example.test'; }
			public function getMailAccount(): object {
				return new class {
					public function getSentMailboxId(): int { return 43; }
					public function getDraftsMailboxId(): int { return 43; }
					public function getTrashMailboxId(): ?int { return null; }
					public function getJunkMailboxId(): ?int { return null; }
					public function getTrashRetentionDays(): ?int { return null; }
				};
			}
		};
		$folders = [
			42 => $this->folder(42, 'INBOX.Nestor'),
			43 => $this->folder(43, 'INBOX'),
		];
		$messages = [50 => $this->message(50, 42), 51 => $this->message(51, 43)];
		$accountService = new class {
			public function findByUserId(string $uid): array { return []; }
			public function find(string $uid, int $id): object { throw new ClientException('missing'); }
		};
		$mapper = new class($folders) {
			public function __construct(private array $folders) {}
			public function findAll(object $account): array { return array_values($this->folders); }
		};
		$manager = new class($folders, $messages) {
			public function __construct(private array $folders, private array $messages) {}
			public function getMailbox(string $uid, int $id): object {
				if (!in_array($uid, ['owner', 'other-owner'], true) || !isset($this->folders[$id])) {
					throw new DoesNotExistException('missing');
				}
				return $this->folders[$id];
			}
			public function getMessage(string $uid, int $id): object {
				if ($uid !== 'owner' || !isset($this->messages[$id])) {
					throw new DoesNotExistException('missing');
				}
				return $this->messages[$id];
			}
			public function getThread(object $account, string $root): array { return array_values($this->messages); }
		};
		$delegation = new class($this) {
			public function __construct(private DelegatedAccessFixture $fixture) {}
			public function resolveMailboxUserId(int $id, string $uid): string { return $this->resolve($uid); }
			public function resolveMessageUserId(int $id, string $uid): string { return $this->resolve($uid); }
			private function resolve(string $uid): string {
				if (!$this->fixture->delegated || $uid !== 'nestor') {
					throw new ClientException('missing');
				}
				return $this->fixture->delegatedOwner;
			}
		};
		$stub = \Closure::bind(static fn (string $type): object => TestCase::createStub($type), null, TestCase::class);
		$permissions = $stub(ResourcePermissions::class);
		$permissions->method('sourceUser')->willReturn('owner');
		$permissions->method('allows')->willReturnCallback(fn ($uid, $module, $id) =>
			$this->granted && ($id === '12:42' || ($id === '12:43' && $this->allowOtherFolder)));
		$this->services = $stub(MailServices::class);
		$this->services->method('accountService')->willReturn($accountService);
		$this->services->method('delegatedAccounts')->willReturnCallback(fn ($uid) => $this->delegated && $uid === 'nestor' ? [$this->account] : []);
		$this->services->method('mailboxMapper')->willReturn($mapper);
		$this->services->method('mailManager')->willReturn($manager);
		$this->services->method('delegationService')->willReturn($delegation);
		$this->services->method('delegatedFolders')->willReturn(new DelegatedMailFolders($this->services, $permissions));
	}

	private function folder(int $id, string $name): object {
		return new class($id, $name) {
			public function __construct(private int $id, private string $name) {}
			public function getId(): int { return $this->id; }
			public function getAccountId(): int { return 12; }
			public function getName(): string { return $this->name; }
			public function getDelimiter(): string { return '.'; }
			public function getSpecialUse(): string { return '[]'; }
			public function getUnseen(): int { return 0; }
			public function getMessages(): int { return 0; }
			public function getSelectable(): bool { return true; }
		};
	}

	private function message(int $id, int $folder): object {
		return new class($id, $folder) {
			public function __construct(private int $id, private int $folder) {}
			public function getId(): int { return $this->id; }
			public function getMailboxId(): int { return $this->folder; }
		};
	}
}
