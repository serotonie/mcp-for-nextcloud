<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Extension;

use OCA\Mcp\Controller\ExtensionResourcesController;
use OCA\Mcp\Extension\{Extension, ExtensionRegistry, ResourcePermissions, ResourceProvider};
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCP\{IRequest, IUser, IUserManager, IUserSession};
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ExtensionResourcesControllerTest extends TestCase {
	private function controller(array $body = [], bool $saved = true): ExtensionResourcesController {
		$resources = new class implements ResourceProvider {
			public function resources(string $userId): array { return [['id' => 'daily', 'name' => 'Daily']]; }
		};
		$tools = new class implements ToolModule {
			public function definitions(): array { return []; }
			public function call(string $name, array $arguments, string $userId): array { return []; }
		};
		ExtensionRegistry::configure(static fn ($event) => $event->register(new Extension(1, 'acme', 'acme', 'Acme', ['read' => 'Read'], $tools, $resources)));
		$policy = $this->createMock(ResourcePermissions::class);
		$policy->method('read')->willReturn(['revision' => str_repeat('a', 64), 'rules' => []]);
		$policy->method('validate')->willReturnArgument(0);
		$policy->method('save')->willReturn($saved);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn ($key) => $body[$key] ?? null);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(static fn ($uid) => $uid === 'alice' ? $user : null);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		return new ExtensionResourcesController('mcp', $request, $policy, $users, $session, $apps, new NullLogger());
	}

	public function testReadUsesTheNativeCandidatesAndRefusesAnUnknownAccount(): void {
		$controller = $this->controller();
		$this->assertSame(200, $controller->show('alice', 'acme')->getStatus());
		$this->assertSame([['id' => 'daily', 'name' => 'Daily']], $controller->show('alice', 'acme')->getData()['resources']);
		$this->assertSame(400, $controller->show('bob', 'acme')->getStatus());
	}

	public function testSaveRefusesResourcesNotReachableByTheTargetAccount(): void {
		$controller = $this->controller(['revision' => str_repeat('a', 64), 'rules' => ['foreign' => ['read']]]);
		$this->assertSame(400, $controller->update('alice', 'acme')->getStatus());
	}

	public function testAStaleSaveIsAConflictAndNotASuccess(): void {
		$controller = $this->controller(['revision' => str_repeat('a', 64), 'rules' => ['daily' => ['read']]], false);
		$this->assertSame(409, $controller->update('alice', 'acme')->getStatus());
	}

	public function testRoutesKeepDefaultAdminAndCsrfProtection(): void {
		foreach (['index', 'show', 'update'] as $name) {
			$method = new \ReflectionMethod(ExtensionResourcesController::class, $name);
			$this->assertSame([], $method->getAttributes(\OCP\AppFramework\Http\Attribute\NoAdminRequired::class));
			$this->assertSame([], $method->getAttributes(\OCP\AppFramework\Http\Attribute\NoCSRFRequired::class));
			$this->assertStringNotContainsString('@NoAdminRequired', $method->getDocComment() ?: '');
			$this->assertStringNotContainsString('@NoCSRFRequired', $method->getDocComment() ?: '');
		}
	}
}
