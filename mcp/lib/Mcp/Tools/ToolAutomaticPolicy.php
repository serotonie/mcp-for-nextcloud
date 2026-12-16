<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\GrantUnknown;
use OCA\Mcp\Mcp\Apps\ToolUi;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCP\IConfig;

/** Per-user opt-ins for built-in writes that have no more specific automatic policy. */
final class ToolAutomaticPolicy {
	private const KEY = 'automatic_write_tools';

	public function __construct(private IConfig $config) {
	}

	/** @return list<array{name:string,fingerprint:string}> */
	public function rules(string $userId): array {
		$rules = json_decode($this->config->getUserValue($userId, 'mcp', self::KEY, '[]'), true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($rules) || !array_is_list($rules)) {
			throw new \UnexpectedValueException('Invalid automatic-write policy');
		}
		foreach ($rules as $rule) {
			if (!is_array($rule) || count($rule) !== 2 || !is_string($rule['name'] ?? null)
				|| !is_string($rule['fingerprint'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $rule['fingerprint'])) {
				throw new \UnexpectedValueException('Invalid automatic-write policy');
			}
		}
		return $rules;
	}

	/**
	 * @param list<array{name:string,module:string,operation:string,title:string,description:string,fingerprint:string}> $options
	 * @return list<array{name:string,fingerprint:string}> saved active opt-ins
	 */
	public function settings(string $userId, array $options): array {
		$available = [];
		foreach ($options as $option) {
			$available[$option['name'] . ':' . $option['fingerprint']] = true;
		}
		return array_values(array_filter($this->rules($userId), static fn (array $rule): bool =>
			isset($available[$rule['name'] . ':' . $rule['fingerprint']])));
	}

	/**
	 * @param list<ToolModule> $modules registered modules
	 * @param callable(ToolModule):bool $permits module-level restrictions
	 * @return list<array{name:string,module:string,operation:string,title:string,description:string,fingerprint:string}>
	 */
	public function options(array $modules, string $userId, ToolAccess $access, callable $permits): array {
		$options = [];
		foreach ($modules as $module) {
			if ($module instanceof AutomaticWrites || !$permits($module) || !($module instanceof PreviewsWrites)) {
				continue;
			}
			foreach (ToolUi::definitions($module) as $definition) {
				if (!WriteGate::isWrite($definition) || !ToolUi::available($definition, false)) {
					continue;
				}
				try {
					if (!$access->allowed($definition, $userId)) {
						continue;
					}
				} catch (GrantUnknown) {
					continue;
				}
				$options[] = [
					'name' => $definition['name'],
					'module' => $definition['module'],
					'operation' => $definition['operation'],
					'title' => ToolPresentation::title($definition['name']),
					'description' => $definition['description'],
					'fingerprint' => self::fingerprint($definition),
				];
			}
		}
		return $options;
	}

	/**
	 * @param list<array{name:string,fingerprint:string}> $requested selected opt-ins
	 * @param list<array{name:string,module:string,operation:string,title:string,description:string,fingerprint:string}> $options current eligible tools
	 */
	public function save(string $userId, array $requested, array $options): void {
		if (!array_is_list($requested) || count($requested) > 500) {
			throw new InvalidArgumentException('Invalid automatic-write policy');
		}
		$available = [];
		foreach ($options as $option) {
			$available[$option['name'] . ':' . $option['fingerprint']] = true;
		}
		$rules = [];
		$seen = [];
		foreach ($requested as $rule) {
			if (!is_array($rule) || count($rule) !== 2 || !is_string($rule['name'] ?? null)
				|| !is_string($rule['fingerprint'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $rule['fingerprint'])) {
				throw new InvalidArgumentException('Invalid automatic-write rule');
			}
			$key = $rule['name'] . ':' . $rule['fingerprint'];
			if (!isset($available[$key]) || isset($seen[$key])) {
				throw new InvalidArgumentException('Invalid automatic-write tool');
			}
			$seen[$key] = true;
			$rules[] = ['name' => $rule['name'], 'fingerprint' => $rule['fingerprint']];
		}
		$this->config->setUserValue($userId, 'mcp', self::KEY, json_encode($rules, JSON_THROW_ON_ERROR));
	}

	/** Permit only the exact current tool definition after the module produced its current side-effect-free plan. */
	public function allows(string $userId, array $definition, array $plan): bool {
		if (!isset($definition['name'], $definition['module'], $definition['operation'], $definition['inputSchema'])
			|| ($plan['tool'] ?? null) !== $definition['name'] || ($plan['requiresConfirmation'] ?? null) !== true) {
			return false;
		}
		$fingerprint = self::fingerprint($definition);
		foreach ($this->rules($userId) as $rule) {
			if ($rule['name'] === $definition['name'] && hash_equals($rule['fingerprint'], $fingerprint)) {
				return true;
			}
		}
		return false;
	}

	/** A schema change invalidates old opt-ins rather than silently extending them. */
	public static function fingerprint(array $definition): string {
		return hash('sha256', json_encode([
			$definition['name'] ?? null,
			$definition['module'] ?? null,
			$definition['operation'] ?? null,
			$definition['inputSchema'] ?? null,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}
}
