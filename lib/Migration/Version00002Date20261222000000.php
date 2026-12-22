<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMigration\Migration;

use Closure;
use OCA\UserMigration\BackgroundJob\UserExportJob;
use OCA\UserMigration\BackgroundJob\UserImportJob;
use OCA\UserMigration\Db\UserExportMapper;
use OCA\UserMigration\Db\UserImportMapper;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version00002Date20261222000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $connection,
		private IJobList $jobList,
	) {
	}

	/**
	 * Removes duplicate job rows so the unique indexes can be added.
	 *
	 * Keeps the row that is backed by a background job entry, so the queued
	 * operation still runs. If several or none of the duplicates have one, a
	 * started row is kept over a waiting one, then the oldest row.
	 */
	#[\Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->removeDuplicates(UserExportMapper::TABLE_NAME, 'source_user', UserExportJob::class);
		$this->removeDuplicates(UserImportMapper::TABLE_NAME, 'target_user', UserImportJob::class);
	}

	/**
	 * @param Closure $schemaClosure The `Closure` returns a `ISchemaWrapper`
	 * @return null|ISchemaWrapper
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		$exportTable = $schema->getTable(UserExportMapper::TABLE_NAME);
		if (!$exportTable->hasIndex('um_export_src_user_uniq')) {
			$exportTable->addUniqueIndex(['source_user'], 'um_export_src_user_uniq');
			$changed = true;
		}

		$importTable = $schema->getTable(UserImportMapper::TABLE_NAME);
		if (!$importTable->hasIndex('um_import_tgt_user_uniq')) {
			$importTable->addUniqueIndex(['target_user'], 'um_import_tgt_user_uniq');
			$changed = true;
		}

		return $changed ? $schema : null;
	}

	/**
	 * @param class-string $jobClass
	 */
	private function removeDuplicates(string $tableName, string $column, string $jobClass): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('id', $column, 'status')
			->from($tableName)
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();

		/** @var array<string, list<array{id: int, status: int, queued: bool}>> $rowsByUser */
		$rowsByUser = [];
		while ($row = $result->fetch()) {
			$id = (int)$row['id'];
			$rowsByUser[(string)$row[$column]][] = [
				'id' => $id,
				'status' => (int)$row['status'],
				'queued' => $this->jobList->has($jobClass, ['id' => $id]),
			];
		}
		$result->closeCursor();

		$deleteIds = [];
		foreach ($rowsByUser as $rows) {
			if (count($rows) < 2) {
				continue;
			}
			usort($rows, static fn (array $a, array $b): int => [$b['queued'], $b['status'], $a['id']] <=> [$a['queued'], $a['status'], $b['id']]);
			array_shift($rows);
			foreach ($rows as $row) {
				$deleteIds[] = $row['id'];
				if ($row['queued']) {
					$this->jobList->remove($jobClass, ['id' => $row['id']]);
				}
			}
		}

		if ($deleteIds === []) {
			return;
		}

		$delete = $this->connection->getQueryBuilder();
		$delete->delete($tableName)
			->where($delete->expr()->in('id', $delete->createNamedParameter($deleteIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$delete->executeStatement();
	}
}
