<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Extension;

use OCP\IConfig;
use OCP\IUserManager;
use OCP\App\IAppManager;
use OCP\Lock\ILockingProvider;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use Psr\Log\LoggerInterface;

/** Additional per-account, per-resource gate; an omitted resource or operation is denied. */
class ResourcePermissions {
	public const MAX_RESOURCES = 200;

	public function __construct(
		private IConfig $config,
		private ILockingProvider $locks,
		private LoggerInterface $logger,
		private IUserManager $users,
		private IAppManager $apps,
	) {}

	/** @return array{revision:string, rules:array<string,list<string>>, sourceUid:?string} */
	public function read(string $uid, string $module, array $operations): array {
		try {
			$raw = $this->config->getUserValue($uid, 'mcp', $this->key($module), '{}');
			$rules = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
			if (!$rules instanceof \stdClass) {
				throw new \UnexpectedValueException('Invalid resource permissions');
			}
			$source = null;
			if (property_exists($rules, 'version')) {
				if ($rules->version !== 1 || !property_exists($rules, 'sourceUid')
					|| !($rules->rules ?? null) instanceof \stdClass) {
					throw new \UnexpectedValueException('Invalid delegated resource permissions');
				}
				$source = $rules->sourceUid;
				if ($source !== null && !is_string($source)) {
					throw new \UnexpectedValueException('Invalid delegation source');
				}
				$this->validateSource($source);
				$rules = $rules->rules;
			}
			return ['revision' => hash('sha256', $raw), 'rules' => $this->validate(get_object_vars($rules), $operations),
				'sourceUid' => $source];
		} catch (\JsonException | \UnexpectedValueException | \InvalidArgumentException $error) {
			throw new PolicyUnavailable('Invalid extension resource permissions', previous: $error);
		}
	}

	/** Resolve only the source of a policy already read, keeping its grants and connection in one snapshot. */
	public function sourceUser(string $uid, ?string $sourceUid, string $app): string {
		if ($sourceUid === null || $sourceUid === $uid) {
			return $uid;
		}
		$this->validateSource($sourceUid);
		$source = $this->users->get($sourceUid);
		if ($source === null || !$source->isEnabled() || !$this->apps->isEnabledForUser($app, $source)) {
			throw new \InvalidArgumentException('Delegated connection is no longer available.');
		}
		return $sourceUid;
	}

	public function allows(string $uid, string $module, string $resource, string $operation, array $operations): bool {
		if (!in_array($operation, $operations, true)) {
			throw new \InvalidArgumentException('Unknown extension resource operation');
		}
		return in_array($operation, $this->read($uid, $module, $operations)['rules'][$resource] ?? [], true);
	}

	/** @return array<string,list<string>> */
	public function validate(array $rules, array $operations): array {
		if (count($rules) > self::MAX_RESOURCES) {
			throw new \InvalidArgumentException('Too many resources');
		}
		$clean = [];
		foreach ($rules as $id => $grants) {
			if ((string)$id === '' || strlen((string)$id) > 200 || preg_match('/[\x00-\x1f]/', (string)$id)
				|| !is_array($grants) || !array_is_list($grants)) {
				throw new \InvalidArgumentException('Invalid resource permissions');
			}
			foreach ($grants as $grant) {
				if (!is_string($grant) || !in_array($grant, $operations, true)) {
					throw new \InvalidArgumentException('Invalid resource operation');
				}
			}
			if (count(array_unique($grants)) !== count($grants)) {
				throw new \InvalidArgumentException('Duplicate resource operation');
			}
			$clean[(string)$id] = $grants;
		}
		ksort($clean, SORT_STRING);
		return $clean;
	}

	/** A false result means a stale editor; no write has taken place. */
	public function save(string $actor, string $uid, string $module, array $operations, string $expected, array $rules, ?string $sourceUid = null): bool {
		$rules = $this->validate($rules, $operations);
		$this->validateSource($sourceUid);
		$sourceUid = $sourceUid === $uid ? null : $sourceUid;
		$lock = 'mcp:extension-resources:' . hash('sha256', $uid . "\0" . $module);
		$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			$current = $this->read($uid, $module, $operations);
			if (!hash_equals($current['revision'], $expected)) {
				return false;
			}
			$this->config->setUserValue($uid, 'mcp', $this->key($module), json_encode([
				'version' => 1, 'sourceUid' => $sourceUid, 'rules' => (object)$rules,
			], JSON_THROW_ON_ERROR));
			$this->logger->info('MCP extension resource permissions saved', [
				'app' => 'mcp', 'actor' => $actor, 'target' => $uid, 'module' => $module, 'count' => count($rules),
				'source' => $sourceUid,
			]);
			return true;
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	private function validateSource(?string $sourceUid): void {
		if ($sourceUid !== null && ($sourceUid === '' || strlen($sourceUid) > 64 || preg_match('/[\x00-\x1f]/', $sourceUid))) {
			throw new \InvalidArgumentException('Invalid delegation source');
		}
	}

	private function key(string $module): string {
		if (!preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $module)) {
			throw new \InvalidArgumentException('Invalid extension module');
		}
		return 'resource_grants_' . $module;
	}
}
