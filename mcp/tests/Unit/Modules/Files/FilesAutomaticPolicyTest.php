<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP extension fork contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\FilesAutomaticPolicy;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use PHPUnit\Framework\TestCase;

final class FilesAutomaticPolicyTest extends TestCase {
	public function testOnlySelectedOperationsInsideTheFolderAndItsDescendantsRunAutomatically(): void {
		[$policy] = $this->policy();
		$policy->save('alice', [['path' => '/Documents/Projects', 'operations' => ['create', 'edit']]]);
		$plan = ['action' => 'files_create', 'path' => '/Documents/Projects/new.txt', 'shared' => [],
			'requiresSharedConfirmation' => false, 'access' => ['scope' => NodeAccessInfo::PERSONAL]];
		self::assertTrue($policy->allows('alice', 'files_create', ['path' => '/Documents/Projects/new.txt'], $plan));
		self::assertTrue($policy->allows('alice', 'files_edit', ['path' => '/Documents/Projects/2026/notes.txt'],
			['action' => 'files_edit', 'path' => '/Documents/Projects/2026/notes.txt', 'shared' => [],
				'requiresSharedConfirmation' => false, 'access' => ['scope' => NodeAccessInfo::PERSONAL]]));
		self::assertFalse($policy->allows('alice', 'files_create', ['path' => '/Documents/Project-summary/new.txt'],
			['action' => 'files_create', 'path' => '/Documents/Project-summary/new.txt', 'shared' => [],
				'requiresSharedConfirmation' => false, 'access' => ['scope' => NodeAccessInfo::PERSONAL]]));
		self::assertFalse($policy->allows('alice', 'files_delete', ['path' => '/Documents/Projects/notes.txt'],
			['action' => 'files_delete', 'path' => '/Documents/Projects/notes.txt', 'shared' => false,
				'requiresSharedConfirmation' => false]));
	}

	public function testCopyAndMoveRequireBothPathsToBeInsideAuthorizedFoldersAndMatchThePlan(): void {
		[$policy] = $this->policy();
		$policy->save('alice', [['path' => '/Documents/Projects', 'operations' => ['move']]]);
		$arguments = ['from' => '/Documents/Projects/a.txt', 'to' => '/Documents/Projects/b.txt'];
		$plan = ['action' => 'files_move', 'from' => 'Documents/Projects/a.txt', 'to' => 'Documents/Projects/b.txt',
			'shared' => [], 'access' => ['scope' => NodeAccessInfo::PERSONAL]];
		self::assertTrue($policy->allows('alice', 'files_move', $arguments, $plan));
		self::assertFalse($policy->allows('alice', 'files_move', $arguments + ['confirm' => false], $plan));
		self::assertFalse($policy->allows('alice', 'files_copy', $arguments, $plan));
		self::assertFalse($policy->allows('alice', 'files_move', $arguments,
			array_replace($plan, ['to' => 'Documents/Other/b.txt'])));
	}

	public function testSharedFoldersAndWritesWithSharedConfirmationRemainManual(): void {
		[$policy] = $this->policy();
		$policy->save('alice', [['path' => '/Documents/Projects', 'operations' => ['edit']]]);
		$arguments = ['path' => '/Documents/Projects/a.txt'];
		self::assertFalse($policy->allows('alice', 'files_edit', $arguments,
			['action' => 'files_edit', 'path' => $arguments['path'], 'shared' => [],
				'requiresSharedConfirmation' => true, 'access' => ['scope' => NodeAccessInfo::PERSONAL]]));
		self::assertFalse($policy->allows('alice', 'files_edit', $arguments,
			['action' => 'files_edit', 'path' => $arguments['path'], 'shared' => ['shared'], 'access' => ['scope' => 'shared']]));
		self::assertFalse($policy->allows('alice', 'files_upload', ['path' => '/Documents/Projects/a.pdf'],
			['action' => 'files_upload', 'path' => '/Documents/Projects/a.pdf', 'shared' => []]));
	}

	public function testDeleteRulesCannotCoverExternalStorageNodes(): void {
		[$policy] = $this->policy(targetScope: NodeAccessInfo::EXTERNAL);
		$policy->save('alice', [['path' => '/Documents/Projects', 'operations' => ['delete']]]);
		self::assertFalse($policy->allows('alice', 'files_delete', ['path' => '/Documents/Projects/a.txt'],
			['action' => 'files_delete', 'path' => 'Documents/Projects/a.txt', 'shared' => false,
				'requiresSharedConfirmation' => false]));
	}

	public function testRulesCannotBeReboundToAReplacementFolderOrConfiguredForSharedStorage(): void {
		[$policy, $config] = $this->policy();
		$config->user['alice']['mcp']['files_automatic_rules'] = json_encode([[
			'path' => '/Documents/Projects', 'folder' => 41, 'operations' => ['edit'],
		]], JSON_THROW_ON_ERROR);
		self::assertFalse($policy->settings('alice')[0]['active']);
		self::assertFalse($policy->allows('alice', 'files_edit', ['path' => '/Documents/Projects/a.txt'],
			['action' => 'files_edit', 'path' => '/Documents/Projects/a.txt', 'shared' => [],
				'requiresSharedConfirmation' => false, 'access' => ['scope' => NodeAccessInfo::PERSONAL]]));
		[$shared] = $this->policy(NodeAccessInfo::SHARED);
		$this->expectException(\InvalidArgumentException::class);
		$shared->save('alice', [['path' => '/Documents/Projects', 'operations' => ['edit']]]);
	}

	public function testRootFolderAndInvalidOperationsCannotBeConfigured(): void {
		[$policy] = $this->policy();
		try {
			$policy->save('alice', [['path' => '/', 'operations' => ['delete']]]);
			self::fail('The user root must not be a rule target');
		} catch (\InvalidArgumentException) {
			self::assertSame([], $policy->rules('alice'));
		}
		$this->expectException(\InvalidArgumentException::class);
		$policy->save('alice', [['path' => '/Documents/Projects', 'operations' => ['share']]]);
	}

	/**
	 * @return array{FilesAutomaticPolicy,InMemoryConfig}
	 */
	private function policy(string $scope = NodeAccessInfo::PERSONAL, string $targetScope = NodeAccessInfo::PERSONAL): array {
		$config = new InMemoryConfig();
		$folder = $this->createMock(Folder::class);
		$folder->method('getId')->willReturn(42);
		$folder->method('getPath')->willReturn('/alice/files/Documents/Projects');
		$file = $this->createMock(Node::class);
		$file->method('getPath')->willReturn('/alice/files/Documents/Projects/a.txt');
		$root = $this->createMock(Folder::class);
		$root->method('get')->willReturnCallback(static function (string $path) use ($folder, $file): Node {
			return match ($path) {
				'Documents/Projects' => $folder,
				'Documents/Projects/a.txt' => $file,
				default => throw new \OCP\Files\NotFoundException(),
			};
		});
		$root->method('getRelativePath')->willReturnCallback(static fn (string $path): string => $path === $folder->getPath()
			? 'Documents/Projects' : 'Documents/Projects/a.txt');
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->with('alice')->willReturn($root);
		$access = $this->createMock(NodeAccessInfo::class);
		$access->method('describe')->willReturnCallback(static fn (Node $node, string $userId): array => [
			'scope' => $node === $folder ? $scope : $targetScope,
			'owner' => $userId,
		]);
		return [new FilesAutomaticPolicy($config->mock($this), $roots, $access), $config];
	}
}
