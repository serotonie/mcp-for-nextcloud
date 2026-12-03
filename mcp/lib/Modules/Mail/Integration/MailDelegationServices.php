<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\MailUnavailableException;

trait MailDelegationServices {
	private const DELEGATION_SERVICE_CLASS = 'OCA\\Mail\\Service\\DelegationService';

	/** @return list<object> Accounts currently delegated by the Mail app, if it supports delegation. */
	public function delegatedAccounts(string $userId): array {
		$service = $this->accountService($userId);
		return method_exists($service, 'findDelegatedAccounts') ? $service->findDelegatedAccounts($userId) : [];
	}

	public function delegatedFolders(string $userId): DelegatedMailFolders {
		if (!$this->isEnabledFor($userId)) {
			throw new MailUnavailableException();
		}
		$policy = $this->container->get(DelegatedMailFolders::class);
		if (!$policy instanceof DelegatedMailFolders) {
			throw new \LogicException('Mail folder policy unavailable');
		}
		return $policy;
	}

	public function delegationService(string $userId): ?object {
		if (!class_exists(self::DELEGATION_SERVICE_CLASS)) {
			return null;
		}
		return $this->resolve(self::DELEGATION_SERVICE_CLASS, $userId);
	}
}
