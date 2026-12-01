<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Editing;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Durable, user-scoped receipts; a unique plan state admits at most one executor. */
class BatchReceiptStore {
	public const TABLE = 'mcp_calendar_batches';

	public function __construct(private IDBConnection $db) {}

	/** @param array<string, mixed> $receipt */
	public function claim(string $state, string $userId, int $now, array $receipt): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)
			->setValue('plan_state', $qb->createNamedParameter($state))
			->setValue('user_id', $qb->createNamedParameter($userId))
			->setValue('created_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->setValue('receipt', $qb->createNamedParameter(json_encode($receipt, JSON_THROW_ON_ERROR)));
		try {
			$qb->executeStatement();
			return true;
		} catch (Exception $e) {
			if (!in_array($e->getReason(), [Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, Exception::REASON_CONSTRAINT_VIOLATION], true)
				|| $this->find($state, $userId) === null) {
				throw $e;
			}
			return false;
		}
	}

	/** @return array<string, mixed>|null */
	public function find(string $state, string $userId): ?array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('receipt')->from(self::TABLE)
			->where($qb->expr()->eq('plan_state', $qb->createNamedParameter($state)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return is_array($row) ? json_decode($row['receipt'], true, 512, JSON_THROW_ON_ERROR) : null;
	}

	/** @param array<string, mixed> $receipt */
	public function save(string $state, string $userId, array $receipt): void {
		$qb = $this->db->getQueryBuilder();
		$count = $qb->update(self::TABLE)
			->set('receipt', $qb->createNamedParameter(json_encode($receipt, JSON_THROW_ON_ERROR)))
			->where($qb->expr()->eq('plan_state', $qb->createNamedParameter($state)))
			->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->executeStatement();
		if ($count !== 1) {
			throw new \RuntimeException('Calendar batch receipt could not be saved');
		}
	}

	/** Expired confirmations cannot execute, so their old receipts can be removed. */
	public function prune(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($now - 2592000, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
