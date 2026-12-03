<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Extension;

use OCA\Mcp\Extension\ResourcePermissions;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ResourcePermissionsTest extends TestCase {
	private array $values = [];
	private bool $locked = false;

	private function permissions(): ResourcePermissions {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($uid, $app, $key, $default) => $this->values[$uid][$key] ?? $default);
		$config->method('setUserValue')->willReturnCallback(function ($uid, $app, $key, $value): void {
			$this->assertTrue($this->locked);
			$this->values[$uid][$key] = $value;
		});
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (): void {
			$this->assertFalse($this->locked);
			$this->locked = true;
		});
		$locks->method('releaseLock')->willReturnCallback(function (): void { $this->locked = false; });
		return new ResourcePermissions($config, $locks, new NullLogger());
	}

	public function testDefaultDenialIndependentListsAccountsAndImmediateRevocation(): void {
		$permissions = $this->permissions();
		$ops = ['read', 'add', 'check'];
		$initial = $permissions->read('alice', 'acme', $ops);
		$this->assertFalse($permissions->allows('alice', 'acme', 'daily', 'read', $ops));
		$this->assertTrue($permissions->save('admin', 'alice', 'acme', $ops, $initial['revision'], [
			'daily' => ['add', 'check'], 'weekly' => ['read'],
		]));
		$this->assertTrue($permissions->allows('alice', 'acme', 'daily', 'add', $ops));
		$this->assertFalse($permissions->allows('alice', 'acme', 'daily', 'read', $ops));
		$this->assertTrue($permissions->allows('alice', 'acme', 'weekly', 'read', $ops));
		$this->assertFalse($permissions->allows('alice', 'acme', 'weekly', 'check', $ops));
		$this->assertFalse($permissions->allows('bob', 'acme', 'weekly', 'read', $ops));
		$this->assertFalse($permissions->save('admin', 'alice', 'acme', $ops, $initial['revision'], []));
		$this->assertFalse($this->locked);
		$current = $permissions->read('alice', 'acme', $ops);
		$this->assertTrue($permissions->save('admin', 'alice', 'acme', $ops, $current['revision'], []));
		$this->assertFalse($permissions->allows('alice', 'acme', 'weekly', 'read', $ops));
	}

	public function testInvalidStoredPolicyNeverBecomesAnEmptyOrPermissivePolicy(): void {
		$permissions = $this->permissions();
		foreach (['[]', '{', '{"x":["admin"]}', '{"x":["read","read"]}'] as $raw) {
			$this->values['alice']['resource_grants_acme'] = $raw;
			try {
				$permissions->read('alice', 'acme', ['read']);
				$this->fail('Invalid permissions accepted');
			} catch (PolicyUnavailable) {
				$this->assertFalse($this->locked);
			}
		}
	}

	public function testInvalidSaveDoesNotWriteOrLeaveALock(): void {
		$permissions = $this->permissions();
		$initial = $permissions->read('alice', 'acme', ['read']);
		foreach ([['x' => ['other']], ['x' => ['read', 'read']], ['x' => 'read'], ["" => ['read']]] as $rules) {
			try {
				$permissions->save('admin', 'alice', 'acme', ['read'], $initial['revision'], $rules);
				$this->fail('Invalid permissions accepted');
			} catch (\InvalidArgumentException) {
				$this->assertSame([], $this->values);
				$this->assertFalse($this->locked);
			}
		}
	}
}
