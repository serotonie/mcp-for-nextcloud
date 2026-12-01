<?php
/*
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Migration\Version001402Date20261201000000;
use OCA\Mcp\Modules\Calendar\Editing\BatchReceiptStore;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use PHPUnit\Framework\TestCase;

final class BatchReceiptStoreTest extends TestCase {
	public function testClaimIsUniqueAndReceiptsAreScopedAndPersisted(): void {
		$db = new SqliteDatabase($this, [new Version001402Date20261201000000()]);
		$store = new BatchReceiptStore($db->connection());
		$state = str_repeat('a', 64);
		self::assertTrue($store->claim($state, 'alice', 100, ['items' => [['status' => 'uncertain']]]));
		self::assertFalse($store->claim($state, 'alice', 100, ['items' => []]));
		self::assertNull($store->find($state, 'bob'));
		self::assertSame('uncertain', $store->find($state, 'alice')['items'][0]['status']);
		$store->save($state, 'alice', ['items' => [['status' => 'applied']]]);
		self::assertSame('applied', $store->find($state, 'alice')['items'][0]['status']);
		$store->prune(100 + 2592001);
		self::assertNull($store->find($state, 'alice'));
	}
}
