<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Extension\ResourceProvider;
use OCA\Mcp\Extension\ExtensionRegistry;

/** Additional per-folder restriction on the Mail app's native account delegations. */
final class DelegatedMailFolders implements ResourceProvider {
	public const MODULE = ExtensionRegistry::MAIL_DELEGATED_MODULE;
	public const OPERATIONS = ['access'];

	public function __construct(
		private MailServices $services,
		private ResourcePermissions $permissions,
	) {
	}

	/** @return list<object> Accounts currently delegated to the actor by Mail. */
	public function accounts(string $userId): array {
		return array_values(array_filter(
			$this->services->delegatedAccounts($userId),
			static fn (object $account): bool => (string)$account->getUserId() !== $userId,
		));
	}

	/** @return list<array{id:string,name:string}> */
	public function resources(string $userId): array {
		$resources = [];
		foreach ($this->accounts($userId) as $account) {
			foreach ($this->services->mailboxMapper($userId)->findAll($account) as $mailbox) {
				$resources[] = [
					'id' => self::id((int)$account->getId(), (int)$mailbox->getId()),
					'name' => (string)$account->getEmail() . ' - ' . (string)$mailbox->getName(),
				];
			}
		}
		return $resources;
	}

	public function allows(string $userId, object $account, object $mailbox): bool {
		if ((int)$mailbox->getAccountId() !== (int)$account->getId()) {
			return false;
		}
		if ((string)$account->getUserId() === $userId) {
			return true;
		}
		foreach ($this->accounts($userId) as $delegated) {
			if ((int)$delegated->getId() === (int)$account->getId()
				&& (string)$delegated->getUserId() === (string)$account->getUserId()) {
				if (!$this->permissions->allows($userId, self::MODULE,
					self::id((int)$account->getId(), (int)$mailbox->getId()), 'access', self::OPERATIONS)) {
					return false;
				}
				$this->permissions->sourceUser($userId, (string)$account->getUserId(), MailServices::APP_ID);
				return true;
			}
		}
		return false;
	}

	private static function id(int $accountId, int $mailboxId): string {
		return $accountId . ':' . $mailboxId;
	}
}
