<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Extension;

use OCA\Mcp\Controller\ExtensionResourcesController;
use OCA\Mcp\Extension\{DelegatingResourceProvider, Extension, ExtensionRegistry, ResourcePermissions, ResourceProvider};
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCP\{IRequest, IUser, IUserManager, IUserSession};
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ExtensionResourcesControllerTest extends TestCase {
	private array $saved = [];

	private function controller(array $body = [], bool $saved = true, bool $delegation = false): ExtensionResourcesController {
		$resources = new class implements ResourceProvider {
			public function resources(string $userId): array { return [['id' => 'daily', 'name' => 'Daily']]; }
		};
		if ($delegation) {
			$resources = new class implements DelegatingResourceProvider {
				public function resources(string $userId): array { throw new \LogicException('Unresolved connection source'); }
				public function resourcesFor(string $userId, ?string $sourceUid): array {
					if ($sourceUid === null) {
						throw new \RuntimeException('No native connection');
					}
					return [['id' => 'shared', 'name' => 'Shared']];
				}
			};
		}
		$tools = new class implements ToolModule {
			public function definitions(): array { return []; }
			public function call(string $name, array $arguments, string $userId): array { return []; }
		};
		ExtensionRegistry::configure(static fn ($event) => $event->register(new Extension(1, 'acme', 'acme', 'Acme', ['read' => 'Read'], $tools, $resources)));
		$policy = $this->createMock(ResourcePermissions::class);
		$policy->method('read')->willReturn(['revision' => str_repeat('a', 64), 'rules' => [], 'sourceUid' => null]);
		$policy->method('validate')->willReturnArgument(0);
		$policy->method('sourceUser')->willReturnCallback(static fn ($uid, $source) => $source ?? $uid);
		$policy->method('save')->willReturnCallback(function (...$args) use ($saved): bool {
			$this->saved = $args;
			return $saved;
		});
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn ($key, $default = null) => $body[$key] ?? $default);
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

	public function testDelegationPreviewAndSaveUseTheSelectedConnectionWithoutCopyingCredentials(): void {
		$controller = $this->controller(['sourceUid' => 'owner', 'revision' => str_repeat('a', 64),
			'rules' => ['shared' => ['read']]], true, true);
		$this->assertTrue($controller->index()->getData()['modules'][0]['delegation']);
		$this->assertSame('owner', $controller->show('alice', 'acme')->getData()['sourceUid']);
		$this->assertSame([['id' => 'shared', 'name' => 'Shared']], $controller->show('alice', 'acme')->getData()['resources']);
		$this->assertSame(200, $controller->update('alice', 'acme')->getStatus());
		$this->assertSame('owner', $this->saved[6]);
	}

	public function testExtensionsMustExplicitlySupportDelegation(): void {
		$controller = $this->controller(['sourceUid' => 'owner', 'revision' => str_repeat('a', 64), 'rules' => []]);
		$this->assertSame(400, $controller->update('alice', 'acme')->getStatus());
		$this->assertSame([], $this->saved);
	}

	public function testRevocationDoesNotRequireAnyWorkingConnection(): void {
		$controller = $this->controller(['revision' => str_repeat('a', 64), 'rules' => []], true, true);
		$this->assertSame(200, $controller->show('alice', 'acme', false)->getStatus());
		$this->assertSame(200, $controller->update('alice', 'acme')->getStatus());
		$this->assertSame([], $this->saved[5]);
		$this->assertNull($this->saved[6]);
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
