<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Controller\MyFilesAutomaticController;
use OCA\Mcp\Modules\Files\FilesAutomaticPolicy;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MyFilesAutomaticControllerTest extends TestCase {
	public function testSettingsAreBoundToTheSignedInUserAndRequireCsrfProtection(): void {
		foreach (['index', 'update'] as $method) {
			$attributes = (new \ReflectionMethod(MyFilesAutomaticController::class, $method))->getAttributes();
			self::assertSame([NoAdminRequired::class], array_map(static fn ($attribute) => $attribute->getName(), $attributes));
		}
		$config = new InMemoryConfig();
		$config->user['alice']['mcp']['files_automatic_rules'] = 'old';
		$config->user['bob']['mcp']['files_automatic_rules'] = 'old';
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$policy = new FilesAutomaticPolicy($config->mock($this), $this->createStub(IRootFolder::class), $this->createStub(NodeAccessInfo::class));
		$controller = new MyFilesAutomaticController('mcp', $this->createStub(IRequest::class), $session, $policy, new NullLogger());
		self::assertSame(200, $controller->update([])->getStatus());
		self::assertSame('[]', $config->user['alice']['mcp']['files_automatic_rules']);
		self::assertSame('old', $config->user['bob']['mcp']['files_automatic_rules']);
	}

	public function testNoSessionCannotReadOrSave(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$controller = new MyFilesAutomaticController('mcp', $this->createStub(IRequest::class), $session,
			new FilesAutomaticPolicy((new InMemoryConfig())->mock($this), $this->createStub(IRootFolder::class), $this->createStub(NodeAccessInfo::class)),
			new NullLogger());
		self::assertSame(401, $controller->index()->getStatus());
		self::assertSame(401, $controller->update([])->getStatus());
	}
}
