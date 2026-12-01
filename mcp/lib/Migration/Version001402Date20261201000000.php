<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use Closure;
use OCA\Mcp\Modules\Calendar\Editing\BatchReceiptStore;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version001402Date20261201000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable(BatchReceiptStore::TABLE)) {
			return null;
		}
		$table = $schema->createTable(BatchReceiptStore::TABLE);
		$table->addColumn('plan_state', Types::STRING, ['length' => 64, 'notnull' => true]);
		$table->addColumn('user_id', Types::STRING, ['length' => 64, 'notnull' => true]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('receipt', Types::TEXT, ['notnull' => true]);
		$table->setPrimaryKey(['plan_state']);
		$table->addIndex(['created_at'], 'mcp_cal_batch_created');
		return $schema;
	}
}
