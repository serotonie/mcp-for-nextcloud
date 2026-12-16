<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Extension;

use OCA\Mcp\Mcp\Guide\ToolGuideNotes;
use OCA\Mcp\Mcp\Tools\AutomaticWrites;
use OCA\Mcp\Mcp\Tools\PreviewsWrites;
use OCA\Mcp\Mcp\Tools\RendersPlans;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\RestrictedModule;

/** Freeze validated definitions while preserving optional, explicitly implemented module capabilities. */
final class RegisteredModule implements ToolModule, ToolGuideNotes, RestrictedModule, PreviewsWrites, RendersPlans, AutomaticWrites {
	public function __construct(private readonly ToolModule $delegate, private readonly array $definitions) {
	}

	public function definitions(): array {
		return $this->definitions;
	}

	public function call(string $name, array $arguments, string $userId): array {
		return $this->delegate->call($name, $arguments, $userId);
	}

	public function guideNotes(): array {
		return $this->delegate instanceof ToolGuideNotes ? $this->delegate->guideNotes() : [];
	}

	public function preview(string $name, array $arguments, string $userId): array {
		if ($this->delegate instanceof AutomaticWrites && $this->delegate instanceof PreviewsWrites) {
			return $this->delegate->preview($name, $arguments, $userId);
		}
		unset($arguments['confirm']);
		return [
			'action' => $name,
			'arguments' => $arguments,
			'message' => \OCA\Mcp\Platform\FileAccess\CommonMessages::planNothingChanged(),
		];
	}

	public function renderPlan(string $tool, array $plan): ?string {
		return $this->delegate instanceof AutomaticWrites && $this->delegate instanceof RendersPlans
			? $this->delegate->renderPlan($tool, $plan)
			: null;
	}

	public function permitsAutomaticWrite(string $name, array $arguments, string $userId, array $plan): bool {
		return $this->delegate instanceof AutomaticWrites
			&& $this->delegate->permitsAutomaticWrite($name, $arguments, $userId, $plan);
	}

	public function permits(string $userId): bool {
		return !$this->delegate instanceof RestrictedModule || $this->delegate->permits($userId);
	}

	public function audit(string $tool, string $userId, string $outcome, array $arguments): void {
		if ($this->delegate instanceof RestrictedModule) {
			$this->delegate->audit($tool, $userId, $outcome, $arguments);
		}
	}
}
