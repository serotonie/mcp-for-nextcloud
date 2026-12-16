<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files;

use InvalidArgumentException;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;

/** Per-user exceptions to confirmation, restricted to selected folders in personal storage. */
final class FilesAutomaticPolicy {
	public const OPERATIONS = ['create', 'edit', 'move', 'delete'];
	public const TOOL_OPERATIONS = [
		'files_create' => 'create',
		'files_mkdir' => 'create',
		'files_edit' => 'edit',
		'files_replace' => 'edit',
		'files_version_restore' => 'edit',
		'files_office_docx_replace' => 'edit',
		'files_office_pptx_replace' => 'edit',
		'files_office_xlsx_set_cells' => 'edit',
		'files_copy' => 'move',
		'files_move' => 'move',
		'files_delete' => 'delete',
	];
	private const KEY = 'files_automatic_rules';

	public function __construct(private IConfig $config, private IRootFolder $roots, private NodeAccessInfo $access) {}

	/** @return list<array{path:string,folder:int,operations:list<string>}> */
	public function rules(string $userId): array {
		$rules = json_decode($this->config->getUserValue($userId, 'mcp', self::KEY, '[]'), true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($rules) || !array_is_list($rules)) {
			throw new \UnexpectedValueException('Invalid Files automatic-write policy');
		}
		foreach ($rules as $rule) {
			if (!is_array($rule) || !isset($rule['path'], $rule['folder'], $rule['operations'])
				|| !is_string($rule['path']) || !is_int($rule['folder']) || $rule['folder'] < 1
				|| !is_array($rule['operations']) || !array_is_list($rule['operations'])
				|| $rule['operations'] === [] || !$this->validOperations($rule['operations'])) {
				throw new \UnexpectedValueException('Invalid Files automatic-write policy');
			}
			if (PathGuard::normalize($rule['path']) !== $rule['path'] || $rule['path'] === '/') {
				throw new \UnexpectedValueException('Invalid Files automatic-write policy');
			}
		}
		return $rules;
	}

	/** @return list<array{path:string,folder:int,operations:list<string>,active:bool}> */
	public function settings(string $userId): array {
		$rules = [];
		foreach ($this->rules($userId) as $rule) {
			$folder = $this->folder($userId, $rule['path']);
			$rules[] = $rule + ['active' => $folder !== null && (int)$folder->getId() === $rule['folder']];
		}
		return $rules;
	}

	/** Validate and replace all per-user rules. */
	public function save(string $userId, array $requested): void {
		if (!array_is_list($requested) || count($requested) > 200) {
			throw new InvalidArgumentException('Invalid Files automatic-write policy');
		}
		$rules = [];
		$seen = [];
		foreach ($requested as $rule) {
			if (!is_array($rule) || !isset($rule['path'], $rule['operations']) || !is_string($rule['path'])
				|| !is_array($rule['operations']) || !array_is_list($rule['operations'])
				|| $rule['operations'] === [] || !$this->validOperations($rule['operations'])
				|| (isset($rule['folder']) && !is_int($rule['folder']))) {
				throw new InvalidArgumentException('Invalid Files automatic-write rule');
			}
			try {
				$path = PathGuard::normalize($rule['path']);
			} catch (InvalidArgumentException) {
				throw new InvalidArgumentException('Invalid Files folder');
			}
			if ($path === '/' || isset($seen[$path])) {
				throw new InvalidArgumentException('Invalid Files folder');
			}
			$folder = $this->folder($userId, $path);
			if ($folder === null) {
				throw new InvalidArgumentException('Invalid Files folder');
			}
			$id = (int)$folder->getId();
			if (isset($rule['folder']) && $rule['folder'] !== $id) {
				throw new InvalidArgumentException('Files folder changed; remove and add the rule again');
			}
			$seen[$path] = true;
			$rules[] = ['path' => $path, 'folder' => $id, 'operations' => array_values(array_unique($rule['operations']))];
		}
		$this->config->setUserValue($userId, 'mcp', self::KEY, json_encode($rules, JSON_THROW_ON_ERROR));
	}

	/** Authorize only a server-planned operation whose paths remain inside current, personal folder grants. */
	public function allows(string $userId, string $tool, array $arguments, array $plan): bool {
		if (array_key_exists('confirm', $arguments)) {
			return false;
		}
		[$operation, $paths] = $this->operation($tool, $arguments);
		if ($operation === null || $paths === [] || ($plan['action'] ?? null) !== $tool
			|| !$this->matchesPlan($tool, $paths, $plan) || !$this->isPersonalPlan($userId, $tool, $paths, $plan)) {
			return false;
		}
		$targetFolders = [];
		foreach ($paths as $path) {
			$targetFolders[] = $this->parent($path);
		}
		foreach ($targetFolders as $target) {
			$allowed = false;
			foreach ($this->rules($userId) as $rule) {
				if (!in_array($operation, $rule['operations'], true) || !$this->contains($rule['path'], $target)) {
					continue;
				}
				$folder = $this->folder($userId, $rule['path']);
				if ($folder !== null && (int)$folder->getId() === $rule['folder']) {
					$allowed = true;
					break;
				}
			}
			if (!$allowed) {
				return false;
			}
		}
		return true;
	}

	private function folder(string $userId, string $path): ?Folder {
		$node = $this->personalNode($userId, $path);
		return $node instanceof Folder ? $node : null;
	}

	private function personalNode(string $userId, string $path): ?Node {
		try {
			$root = $this->roots->getUserFolder($userId);
			$node = $root->get(ltrim($path, '/'));
			$info = $this->access->describe($node, $userId);
			$relative = $root->getRelativePath($node->getPath());
			return $info['scope'] === NodeAccessInfo::PERSONAL && $info['owner'] === $userId
				&& is_string($relative) && PathGuard::normalize($relative) === $path ? $node : null;
		} catch (\OCP\Files\NotFoundException) {
			return null;
		}
	}

	/** @return array{0:string|null,1:list<string>} */
	private function operation(string $tool, array $arguments): array {
		$operation = self::TOOL_OPERATIONS[$tool] ?? null;
		if ($operation === null) {
			return [null, []];
		}
		$keys = in_array($tool, ['files_copy', 'files_move'], true) ? ['from', 'to'] : ['path'];
		$paths = [];
		try {
			foreach ($keys as $key) {
				if (!isset($arguments[$key]) || !is_string($arguments[$key])) {
					return [null, []];
				}
				$paths[] = PathGuard::normalize($arguments[$key], $key);
			}
		} catch (InvalidArgumentException) {
			return [null, []];
		}
		return [$operation, $paths];
	}

	private function matchesPlan(string $tool, array $paths, array $plan): bool {
		try {
			$keys = in_array($tool, ['files_copy', 'files_move'], true) ? ['from', 'to'] : ['path'];
			foreach ($keys as $index => $key) {
				if (!isset($plan[$key]) || !is_string($plan[$key])
					|| PathGuard::normalize($plan[$key], $key) !== $paths[$index]) {
					return false;
				}
			}
		} catch (InvalidArgumentException) {
			return false;
		}
		return true;
	}

	private function isPersonalPlan(string $userId, string $tool, array $paths, array $plan): bool {
		if (($plan['requiresSharedConfirmation'] ?? false) !== false) {
			return false;
		}
		if (isset($plan['access']) && (($plan['access']['scope'] ?? null) !== NodeAccessInfo::PERSONAL)) {
			return false;
		}
		$shared = $plan['shared'] ?? null;
		if ($shared !== false && $shared !== []) {
			return false;
		}
		return $tool !== 'files_delete' || $this->personalNode($userId, $paths[0]) !== null;
	}

	private function parent(string $path): string {
		$parent = dirname($path);
		return $parent === '.' ? '/' : $parent;
	}

	private function contains(string $root, string $path): bool {
		return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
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
