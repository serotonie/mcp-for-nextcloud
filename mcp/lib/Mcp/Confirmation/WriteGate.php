<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Mcp\Tools\AutomaticWrites;
use OCA\Mcp\Mcp\Tools\PreviewsWrites;
use OCA\Mcp\Mcp\Tools\ToolAutomaticPolicy;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolPresentation;

/**
 * The one place where "this tool changes something" is decided.
 *
 * A definition whose operation is not `read` is a write, whatever the module says: the registry adds
 * the `confirm` property to the published schema and normally refuses to run without it. An explicit
 * module policy or a per-tool opt-in can authorize a server-generated plan; otherwise the result carries a plan to approve.
 *
 * `confirm` is deliberately never required and never `const: true`. A module may implement {@see PreviewsWrites} to answer
 * with a plan of its own; without it the caller gets the generic plan, which still says what the tool
 * is and which arguments it was called with.
 */
final class WriteGate {
	/** Argument every writing tool accepts for explicit confirmation. */
	public const CONFIRM = 'confirm';
	/** The one operation that does not change anything. */
	private const READ_OPERATION = 'read';

	private function __construct() {
	}

	/**
	 * @param array{operation?:string} $definition tool definition
	 * @return bool whether this tool may change data
	 */
	public static function isWrite(array $definition): bool {
		return ($definition['operation'] ?? self::READ_OPERATION) !== self::READ_OPERATION;
	}

	/**
	 * The `confirm` property every writing tool is published with.
	 *
	 * @return array{type: string, description: string}
	 */
	public static function confirmProperty(): array {
		return ['type' => 'boolean', 'description' => CommonMessages::confirmParameter()];
	}

	/**
	 * Publishes a definition: a write always carries `confirm`, and never demands it.
	 *
	 * @param array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} $definition
	 * @return array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} the definition as the client sees it
	 */
	public static function publish(array $definition): array {
		if (!self::isWrite($definition)) {
			return $definition;
		}
		$schema = $definition['inputSchema'];
		$properties = (array)($schema['properties'] ?? []);
		// The property is set, never merged: one wording for every module is what tells the model the rule once.
		$properties[self::CONFIRM] = self::confirmProperty();
		if (in_array($definition['name'], ['mail_set_flags', 'mail_move_message', 'mail_create_draft'], true)) {
			$properties[self::CONFIRM]['description'] = 'Omit to let the server execute only if the user has enabled this action for the relevant Mail folders; otherwise it returns a plan. Send false to request a plan without writing. Send true only after showing the plan and obtaining explicit approval.';
		}
		if (in_array($definition['name'], ['files_create', 'files_mkdir', 'files_edit', 'files_replace', 'files_version_restore', 'files_office_docx_replace', 'files_office_pptx_replace', 'files_office_xlsx_set_cells', 'files_copy', 'files_move', 'files_delete'], true)) {
			$properties[self::CONFIRM]['description'] = 'Omit to let the server execute only if the user has enabled this action for the relevant personal Files folders; otherwise it returns a plan. Send false to request a plan without writing. Send true only after showing the plan and obtaining explicit approval.';
		}
		$schema['properties'] = $properties === [] ? new \stdClass() : $properties;
		if (isset($schema['required'])) {
			$required = array_values(array_diff((array)$schema['required'], [self::CONFIRM]));
			if ($required === []) {
				unset($schema['required']);
			} else {
				$schema['required'] = $required;
			}
		}
		$definition['inputSchema'] = $schema;
		return $definition;
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @return bool whether the caller confirmed the write
	 */
	public static function confirmed(array $arguments): bool {
		return ($arguments[self::CONFIRM] ?? false) === true;
	}

	/** Attach the server-generated state only when the module authorizes automatic execution. */
	public static function authorizeAutomatic(ToolModule $module, array $definition, array &$arguments, string $userId, array $plan, ?ToolAutomaticPolicy $policy = null): bool {
		if (array_key_exists(self::CONFIRM, $arguments)) {
			return false;
		}
		if ($module instanceof AutomaticWrites) {
			$state = $plan[PlanState::ARGUMENT] ?? null;
			if (!is_string($state) || $state === ''
				|| !$module->permitsAutomaticWrite($definition['name'], $arguments, $userId, $plan)) {
				return false;
			}
			$arguments[PlanState::ARGUMENT] = $state;
			return true;
		}
		if (!$module instanceof PreviewsWrites || $policy === null || !$policy->allows($userId, $definition, $plan)) {
			return false;
		}
		$state = $plan[PlanState::ARGUMENT] ?? null;
		if (is_string($state) && $state !== '') {
			$arguments[PlanState::ARGUMENT] = $state;
		}
		return true;
	}

	/**
	 * The plan a call without `confirm: true` answers with.
	 *
	 * The envelope is written here, so a module's own plan cannot answer without saying that nothing
	 * was changed; `+` keeps the module's keys, `requiresConfirmation` first so it is never the one lost.
	 *
	 * @param ToolModule $module module that serves the tool
	 * @param array{name:string, description:string, inputSchema:array<string, mixed>, module:string, operation:string} $definition
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user
	 * @return array<string, mixed> the structured content of a non-error result
	 */
	public static function plan(ToolModule $module, array $definition, array $arguments, string $userId): array {
		$plan = $module instanceof PreviewsWrites
			? $module->preview($definition['name'], $arguments, $userId)
			: self::generic($definition, $arguments);
		return self::envelope($definition, $plan);
	}

	/**
	 * The envelope of every plan, the one a call without `confirm` gets and the one a confirmed call whose state
	 * changed gets ({@see PlanChanged}): `requiresConfirmation` first and always true, whatever the module put there.
	 *
	 * @param array{name:string} $definition tool definition
	 * @param array<string, mixed> $plan the module's plan
	 * @return array<string, mixed> the structured content of a non-error result
	 */
	public static function envelope(array $definition, array $plan): array {
		return [
			'requiresConfirmation' => true,
			'tool' => $definition['name'],
			'title' => ToolPresentation::title($definition['name']),
		] + $plan;
	}

	/**
	 * The plan of a module that does not describe its own writes: the tool, its arguments and the
	 * instruction to show them to the user. Enough for the model to ask; the confirmed call then runs.
	 *
	 * @param array{name:string} $definition
	 * @param array<string, mixed> $arguments
	 * @return array<string, mixed>
	 */
	private static function generic(array $definition, array $arguments): array {
		unset($arguments[self::CONFIRM]);
		return [
			'action' => $definition['name'],
			'arguments' => $arguments,
			'message' => CommonMessages::planNothingChanged(),
		];
	}
}
