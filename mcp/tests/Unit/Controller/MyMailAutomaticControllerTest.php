<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Controller\MyMailAutomaticController;
use OCA\Mcp\Modules\Mail\Integration\MailGateway;
use OCA\Mcp\Modules\Mail\MailAutomaticPolicy;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class MyMailAutomaticControllerTest extends TestCase {
	public function testOnlySignedInUserCanClearTheirRulesAndCsrfRemainsRequired(): void {
		foreach (['index', 'update'] as $method) {
			$attributes = (new \ReflectionMethod(MyMailAutomaticController::class, $method))->getAttributes();
			self::assertSame([NoAdminRequired::class], array_map(static fn ($attribute) => $attribute->getName(), $attributes));
		}
		$config = new InMemoryConfig();
		$config->user['alice']['mcp']['mail_automatic_rules'] = 'old';
		$config->user['bob']['mcp']['mail_automatic_rules'] = 'old';
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$mail = $this->createMock(MailGateway::class);
		$mail->expects(self::never())->method('accounts');
		$controller = new MyMailAutomaticController('mcp', $this->createStub(IRequest::class), $session,
			new MailAutomaticPolicy($config->mock($this), $mail), new NullLogger());
		self::assertSame(200, $controller->update([])->getStatus());
		self::assertSame('[]', $config->user['alice']['mcp']['mail_automatic_rules']);
		self::assertSame('old', $config->user['bob']['mcp']['mail_automatic_rules']);
	}

	public function testNoSessionCannotReadOrSave(): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn(null);
		$controller = new MyMailAutomaticController('mcp', $this->createStub(IRequest::class), $session,
			new MailAutomaticPolicy((new InMemoryConfig())->mock($this), $this->createStub(MailGateway::class)), new NullLogger());
		self::assertSame(401, $controller->index()->getStatus());
		self::assertSame(401, $controller->update([])->getStatus());
	}
}
