<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\MailUnavailableException;
use UnexpectedValueException;

/**
 * Read-only boundary to own accounts and native Mail delegations with at least one explicitly authorized folder.
 * Folder lists use the Mail cache and never synchronize IMAP.
 */
class MailGateway {
	/**
	 * Receives the resolver of the Mail services.
	 *
	 * @param MailServices $services the Mail classes, resolved by name after the per-user enablement check
	 * @return void
	 */
	public function __construct(
		private MailServices $services,
	) {
	}

	/**
	 * The user's own and accessible delegated mail accounts.
	 *
	 * @param string $userId authenticated user UID
	 * @return list<array{id:int, name:string, email:string}> one row per owned account, in the order of the Mail app
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function accounts(string $userId): array {
		$rows = [];
		foreach ($this->services->accountService($userId)->findByUserId($userId) as $account) {
			if ((string)$account->getUserId() !== $userId) {
				continue;
			}
			$rows[] = $this->accountRow($account);
		}
		foreach ($this->services->delegatedAccounts($userId) as $account) {
			if ((string)$account->getUserId() !== $userId && $this->hasDelegatedFolder($userId, $account)) {
				$rows[] = $this->accountRow($account);
			}
		}
		return $rows;
	}

	/**
	 * One accessible account, by id.
	 *
	 * @param string $userId authenticated user UID
	 * @param int $accountId Mail account id
	 * @return object|null the OCA\Mail\Account; null if unavailable or not authorized
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function ownedAccount(string $userId, int $accountId): ?object {
		$exception = MailServices::CLIENT_EXCEPTION_CLASS;
		try {
			$account = $this->services->accountService($userId)->find($userId, $accountId);
		} catch (\Exception $e) {
			if ($e instanceof $exception) {
				foreach ($this->services->delegatedAccounts($userId) as $delegated) {
					if ((int)$delegated->getId() === $accountId
						&& (string)$delegated->getUserId() !== $userId
						&& $this->hasDelegatedFolder($userId, $delegated)) {
						return $delegated;
					}
				}
				return null;
			}
			throw $e;
		}
		return (string)$account->getUserId() === $userId ? $account : null;
	}

	/**
	 * The folders of an account, from the cache of the Mail app; empty when Mail has not synchronized them yet.
	 *
	 * @param string $userId authenticated user UID, for the enablement check
	 * @param object $account the OCA\Mail\Account returned by {@see self::ownedAccount()}
	 * @return list<array{id:int, name:string, delimiter:string|null, specialUse:string, unread:int|null, total:int|null, selectable:bool|null}> one row per cached folder
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function mailboxes(string $userId, object $account): array {
		$rows = [];
		foreach ($this->services->mailboxMapper($userId)->findAll($account) as $mailbox) {
			if ((int)$mailbox->getAccountId() !== (int)$account->getId()) {
				throw new UnexpectedValueException('Inconsistent native Mail folder parent');
			}
			if ((string)$account->getUserId() !== $userId
				&& !$this->services->delegatedFolders($userId)->allows($userId, $account, $mailbox)) {
				continue;
			}
			$rows[] = [
				'id' => (int)$mailbox->getId(),
				'name' => (string)$mailbox->getName(),
				'delimiter' => $mailbox->getDelimiter() === null ? null : (string)$mailbox->getDelimiter(),
				'specialUse' => (string)($mailbox->getSpecialUse() ?? '[]'),
				'unread' => $mailbox->getUnseen() === null ? null : (int)$mailbox->getUnseen(),
				'total' => $mailbox->getMessages() === null ? null : (int)$mailbox->getMessages(),
				'selectable' => $mailbox->getSelectable() === null ? null : (bool)$mailbox->getSelectable(),
			];
		}
		return $rows;
	}

	private function hasDelegatedFolder(string $userId, object $account): bool {
		foreach ($this->services->mailboxMapper($userId)->findAll($account) as $mailbox) {
			if ((int)$mailbox->getAccountId() !== (int)$account->getId()) {
				throw new UnexpectedValueException('Inconsistent native Mail folder parent');
			}
			if ($this->services->delegatedFolders($userId)->allows($userId, $account, $mailbox)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The fields of an account that identify it to the user: never a password, a token, a server or a port.
	 *
	 * @param object $account OCA\Mail\Account
	 * @return array{id:int, name:string, email:string} the row of the account
	 */
	public function accountRow(object $account): array {
		return [
			'id' => (int)$account->getId(),
			'name' => (string)$account->getName(),
			'email' => (string)$account->getEmail(),
		];
	}
}
