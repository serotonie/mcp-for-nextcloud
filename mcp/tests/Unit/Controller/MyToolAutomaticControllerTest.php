<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Controller\MyToolAutomaticController;
use OCA\Mcp\Mcp\Tools\ToolAutomaticPolicy;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MyToolAutomaticControllerTest extends TestCase {
	public function testSettingsAreBoundToTheSignedInUser(): void {
		foreach (['index', 'update'] as $method) {
			$attributes = (new \ReflectionMethod(MyToolAutomaticController::class, $method))->getAttributes();
			self::assertSame([NoAdminRequired::class], array_map(static fn ($attribute) => $attribute->getName(), $attributes));
		}
		$config = new InMemoryConfig();
		$policy = new ToolAutomaticPolicy($config->mock($this));
		$definition = [
			'name' => 'tasks_complete_task', 'module' => 'tasks', 'operation' => 'edit',
			'title' => 'Complete task', 'description' => 'Complete a task',
			'inputSchema' => ['type' => 'object', 'properties' => []],
		];
		$option = $definition + ['fingerprint' => ToolAutomaticPolicy::fingerprint($definition)];
		$registry = $this->createStub(ToolRegistry::class);
		$registry->method('automaticWriteOptions')->willReturn([$option]);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$controller = new MyToolAutomaticController('mcp', $this->createStub(IRequest::class), $session,
			$policy, $registry, new NullLogger());
		$rule = ['name' => $option['name'], 'fingerprint' => $option['fingerprint']];

		self::assertSame(200, $controller->update([$rule])->getStatus());
		self::assertSame([$rule], $policy->settings('alice', [$option]));
		self::assertSame([], $policy->settings('bob', [$option]));
	}

	public function testNoSessionCannotReadOrSave(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$registry = $this->createStub(ToolRegistry::class);
		$controller = new MyToolAutomaticController('mcp', $this->createStub(IRequest::class), $session,
			new ToolAutomaticPolicy((new InMemoryConfig())->mock($this)), $registry, new NullLogger());

		self::assertSame(401, $controller->index()->getStatus());
		self::assertSame(401, $controller->update([])->getStatus());
	}
}
