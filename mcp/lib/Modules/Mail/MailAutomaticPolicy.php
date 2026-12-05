<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail;

use InvalidArgumentException;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCP\IConfig;

/** Per-user exceptions to confirmation, restricted to currently accessible Mail folders. */
final class MailAutomaticPolicy {
	public const OPERATIONS = ['seen', 'flagged', 'move', 'draft'];
	private const KEY = 'mail_automatic_rules';

	public function __construct(private IConfig $config, private MailGateway $mail) {}

	/** @return list<array{id:int,name:string,email:string,folders:list<array<string,mixed>>}> */
	public function accounts(string $userId): array {
		$accounts = [];
		foreach ($this->mail->accounts($userId) as $row) {
			$account = $this->mail->ownedAccount($userId, $row['id']);
			if ($account === null) {
				continue;
			}
			$row['owner'] = (string)$account->getUserId();
			$row['folders'] = $this->mail->mailboxes($userId, $account);
			$accounts[] = $row;
		}
		return $accounts;
	}

	/** @return list<array<string,mixed>> */
	public function rules(string $userId): array {
		$raw = $this->config->getUserValue($userId, 'mcp', self::KEY, '[]');
		$rules = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($rules) || !array_is_list($rules)) {
			throw new \UnexpectedValueException('Invalid mail confirmation policy');
		}
		foreach ($rules as $rule) {
			if (!is_array($rule) || !isset($rule['account'], $rule['email'], $rule['owner'], $rule['folder'], $rule['name'], $rule['operations'])
				|| !is_int($rule['account']) || !is_string($rule['email']) || !is_int($rule['folder'])
				|| !is_string($rule['owner']) || !is_string($rule['name']) || !array_key_exists('delimiter', $rule)
				|| ($rule['delimiter'] !== null && !is_string($rule['delimiter']))
				|| !is_array($rule['operations']) || !array_is_list($rule['operations'])
				|| !$this->validOperations($rule['operations'])) {
				throw new \UnexpectedValueException('Invalid mail confirmation policy');
			}
		}
		return $rules;
	}

	/** Replace rules, resolving identifiers and folder paths server-side. */
	public function save(string $userId, array $requested): void {
		if (!array_is_list($requested) || count($requested) > 500) {
			throw new InvalidArgumentException('Invalid mail confirmation policy');
		}
		if ($requested === []) {
			$this->config->setUserValue($userId, 'mcp', self::KEY, '[]');
			return;
		}
		$folders = [];
		foreach ($this->accounts($userId) as $account) {
			foreach ($account['folders'] as $folder) {
				$folders[$account['id'] . ':' . $folder['id']] = [$account, $folder];
			}
		}
		$rules = [];
		$seen = [];
		foreach ($requested as $rule) {
			if (!is_array($rule) || !isset($rule['account'], $rule['folder'], $rule['operations'], $rule['email'], $rule['owner'], $rule['name'])
				|| !is_int($rule['account']) || !is_int($rule['folder'])
				|| !is_string($rule['email']) || !is_string($rule['owner']) || !is_string($rule['name'])
				|| !array_key_exists('delimiter', $rule) || ($rule['delimiter'] !== null && !is_string($rule['delimiter']))
				|| !is_array($rule['operations']) || !array_is_list($rule['operations'])
				|| $rule['operations'] === [] || !$this->validOperations($rule['operations'])) {
				throw new InvalidArgumentException('Invalid mail confirmation rule');
			}
			$key = $rule['account'] . ':' . $rule['folder'];
			if (!isset($folders[$key]) || isset($seen[$key])) {
				throw new InvalidArgumentException('Invalid mail folder');
			}
			$seen[$key] = true;
			[$account, $folder] = $folders[$key];
			if ($folder['name'] === '' || $rule['email'] !== $account['email'] || $rule['owner'] !== $account['owner']
				|| $rule['name'] !== $folder['name'] || $rule['delimiter'] !== $folder['delimiter']) {
				throw new InvalidArgumentException('Invalid mail folder');
			}
			$rules[] = [
				'account' => $account['id'], 'email' => $account['email'], 'owner' => $account['owner'],
				'folder' => $folder['id'], 'name' => $folder['name'], 'delimiter' => $folder['delimiter'],
				'operations' => array_values(array_unique($rule['operations'])),
			];
		}
		$this->config->setUserValue($userId, 'mcp', self::KEY, json_encode($rules, JSON_THROW_ON_ERROR));
	}

	/** The plan was made by the server, not supplied by the MCP client. */
	public function allows(string $userId, string $tool, array $arguments, array $plan): bool {
		$operations = match ($tool) {
			'mail_set_flags' => array_values(array_intersect(['seen', 'flagged'], array_keys($arguments))),
			'mail_move_message' => ['move'],
			'mail_create_draft' => ['draft'],
			default => [],
		};
		if ($operations === []) {
			return false;
		}
		$accountId = $plan['target']['accountId'] ?? null;
		$folderIds = match ($tool) {
			'mail_set_flags' => [$plan['target']['mailboxId'] ?? null],
			'mail_move_message' => [$plan['from']['mailboxId'] ?? null, $plan['to']['mailboxId'] ?? null],
			'mail_create_draft' => [$plan['target']['draftsMailboxId'] ?? null],
		};
		if (!is_int($accountId) || array_filter($folderIds, static fn ($id): bool => !is_int($id)) !== []) {
			return false;
		}
		$rules = $this->rules($userId);
		if ($rules === []) {
			return false;
		}
		foreach ($this->accounts($userId) as $account) {
			if ($account['id'] !== $accountId) {
				continue;
			}
			$folders = array_column($account['folders'], null, 'id');
			foreach ($folderIds as $folderId) {
				$folder = $folders[$folderId] ?? null;
				if ($folder === null) {
					return false;
				}
				foreach ($operations as $operation) {
					$allowed = false;
					foreach ($rules as $rule) {
						$root = $folders[$rule['folder']] ?? null;
						if ($rule['account'] !== $accountId || $rule['email'] !== $account['email'] || $rule['owner'] !== $account['owner']
							|| $root === null || $root['name'] !== $rule['name'] || $root['delimiter'] !== $rule['delimiter']
							|| !in_array($operation, $rule['operations'], true)) {
							continue;
						}
						$delimiter = $rule['delimiter'];
						if ($folderId === $rule['folder']
							|| (is_string($delimiter) && $delimiter !== '' && $folder['delimiter'] === $delimiter
								&& str_starts_with($folder['name'], $rule['name'] . $delimiter))) {
							$allowed = true;
							break;
						}
					}
					if (!$allowed) {
						return false;
					}

				}
			}
			return true;
		}
		return false;
	}

	private function validOperations(array $operations): bool {
		foreach ($operations as $operation) {
			if (!is_string($operation) || !in_array($operation, self::OPERATIONS, true)) {
				return false;
			}
		}
		return true;
	}
}
