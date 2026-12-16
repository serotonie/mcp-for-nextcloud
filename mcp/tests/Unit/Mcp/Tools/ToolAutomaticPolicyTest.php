<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Tools;

use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\PreviewsWrites;
use OCA\Mcp\Mcp\Tools\ToolAutomaticPolicy;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ToolAutomaticPolicyTest extends TestCase {
	public function testOnlyCurrentPerUserToolDefinitionCanRunUnattended(): void {
		$policy = new ToolAutomaticPolicy((new InMemoryConfig())->mock($this));
		$definition = [
			'name' => 'calendar_create_event',
			'module' => 'calendar',
			'operation' => 'create',
			'inputSchema' => ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']]],
		];
		$options = [$definition + [
			'title' => 'Create event',
			'description' => 'Create an event',
			'fingerprint' => ToolAutomaticPolicy::fingerprint($definition),
		]];
		$rule = ['name' => $definition['name'], 'fingerprint' => ToolAutomaticPolicy::fingerprint($definition)];
		$policy->save('alice', [$rule], $options);
		$plan = ['tool' => $definition['name'], 'requiresConfirmation' => true, 'plan_state' => str_repeat('a', 64)];

		self::assertTrue($policy->allows('alice', $definition, $plan));
		self::assertFalse($policy->allows('bob', $definition, $plan));
		self::assertFalse($policy->allows('alice', $definition, []));
		$changed = $definition;
		$changed['inputSchema']['properties']['attendees'] = ['type' => 'array'];
		self::assertFalse($policy->allows('alice', $changed, $plan));
	}

	public function testExplicitPreviewDoesNotBecomeAnAutomaticWrite(): void {
		$policy = new ToolAutomaticPolicy((new InMemoryConfig())->mock($this));
		$definition = [
			'name' => 'tasks_complete_task',
			'module' => 'tasks',
			'operation' => 'edit',
			'inputSchema' => ['type' => 'object', 'properties' => []],
		];
		$options = [$definition + [
			'title' => 'Complete task',
			'description' => 'Complete task',
			'fingerprint' => ToolAutomaticPolicy::fingerprint($definition),
		]];
		$policy->save('alice', [[
			'name' => $definition['name'],
			'fingerprint' => ToolAutomaticPolicy::fingerprint($definition),
		]], $options);
		$module = new class implements ToolModule, PreviewsWrites {
			public function definitions(): array { return []; }
			public function preview(string $name, array $arguments, string $userId): array { return []; }
			public function call(string $name, array $arguments, string $userId): array { return []; }
		};
		$allowedArguments = [];
		self::assertTrue(WriteGate::authorizeAutomatic($module, $definition, $allowedArguments, 'alice',
			['tool' => $definition['name'], 'requiresConfirmation' => true, 'plan_state' => str_repeat('b', 64)], $policy));
		self::assertSame(str_repeat('b', 64), $allowedArguments['plan_state']);
		$arguments = ['confirm' => false];

		self::assertFalse(WriteGate::authorizeAutomatic($module, $definition, $arguments, 'alice',
			['tool' => $definition['name'], 'requiresConfirmation' => true, 'plan_state' => str_repeat('b', 64)], $policy));
		self::assertArrayNotHasKey('plan_state', $arguments);
	}

	public function testSavingRejectsToolsNotCurrentlyOfferedToTheUser(): void {
		$policy = new ToolAutomaticPolicy((new InMemoryConfig())->mock($this));
		$this->expectException(\InvalidArgumentException::class);
		$policy->save('alice', [['name' => 'unknown_tool', 'fingerprint' => str_repeat('c', 64)]], []);
	}

	public function testRegistryOffersEligibleWritesAndExecutesOnlyTheSavedTool(): void {
		$module = new class implements ToolModule, PreviewsWrites {
			public array $calls = [];

			public function definitions(): array {
				$schema = ['type' => 'object', 'properties' => [PlanState::ARGUMENT => PlanState::property()], 'additionalProperties' => false];
				return [
					['name' => 'calendar_create_event', 'description' => 'Create event', 'module' => 'calendar',
						'operation' => 'create', 'inputSchema' => $schema],
					['name' => 'calendar_legacy_write', 'description' => 'Legacy write', 'module' => 'calendar',
						'operation' => 'edit', 'inputSchema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false]],
				];
			}

			public function preview(string $name, array $arguments, string $userId): array {
				return ['action' => $name] + ($name === 'calendar_create_event' ? [PlanState::ARGUMENT => str_repeat('d', 64)] : []);
			}

			public function call(string $name, array $arguments, string $userId): array {
				$this->calls[] = [$name, $arguments, $userId];
				return ['content' => [['type' => 'text', 'text' => 'done']]];
			}
		};
		$config = new InMemoryConfig();
		$automatic = new ToolAutomaticPolicy($config->mock($this));
		$grants = InMemoryConfig::policy($config->mock($this), new InMemoryOAuthStore());
		$grants->setGrant('alice', 'calendar', 'create', true);
		$grants->setGrant('alice', 'calendar', 'edit', true);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$user = $this->createStub(IUser::class);
		$user->method('isEnabled')->willReturn(true);
		$users = $this->createStub(IUserManager::class);
		$users->method('get')->willReturn($user);
		$registry = new ToolRegistry([$module], $grants, $apps, $users, new NullLogger(), automaticPolicy: $automatic);
		$options = $registry->automaticWriteOptions('alice');

		self::assertSame(['calendar_create_event', 'calendar_legacy_write'], array_column($options, 'name'));
		$automatic->save('alice', [[
			'name' => $options[0]['name'],
			'fingerprint' => $options[0]['fingerprint'],
		]], $options);
		$result = $registry->call('calendar_create_event', [], 'alice');

		self::assertSame('done', $result['content'][0]['text']);
		self::assertSame([['calendar_create_event', [PlanState::ARGUMENT => str_repeat('d', 64)], 'alice']], $module->calls);
		self::assertTrue($registry->call('calendar_create_event', ['confirm' => false], 'alice')['structuredContent']['requiresConfirmation']);
		self::assertCount(1, $module->calls);
		self::assertTrue($registry->call('calendar_legacy_write', [], 'alice')['structuredContent']['requiresConfirmation']);
		$automatic->save('alice', array_map(static fn (array $option): array => [
			'name' => $option['name'], 'fingerprint' => $option['fingerprint'],
		], $options), $options);
		self::assertSame('done', $registry->call('calendar_legacy_write', [], 'alice')['content'][0]['text']);
		self::assertSame(['calendar_legacy_write', [], 'alice'], $module->calls[1]);
	}
}
