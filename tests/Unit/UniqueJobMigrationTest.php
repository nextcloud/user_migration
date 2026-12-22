<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMigration\Tests\Unit;

use OCA\UserMigration\BackgroundJob\UserExportJob;
use OCA\UserMigration\BackgroundJob\UserImportJob;
use OCA\UserMigration\Migration\Version00002Date20261222000000;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Schema\ITable;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class UniqueJobMigrationTest extends TestCase {
	private IDBConnection&MockObject $connection;
	private IJobList&MockObject $jobList;
	private Version00002Date20261222000000 $migration;

	/** @var array<string, list<array{id: int|string, status: int|string}>> */
	private array $rows = [];
	/** @var list<array{table: string, ids: list<int>}> */
	private array $deletes = [];
	/** @var array<string, list<mixed>> */
	private array $addedIndexes = [];

	protected function setUp(): void {
		parent::setUp();

		$this->connection = $this->createMock(IDBConnection::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->connection->method('getQueryBuilder')->willReturnCallback(fn () => $this->createQueryBuilder());

		$this->migration = new Version00002Date20261222000000($this->connection, $this->jobList);
	}

	private function createQueryBuilder(): IQueryBuilder&MockObject {
		$qb = $this->createMock(IQueryBuilder::class);
		$expr = $this->createMock(IQueryBuilder::class);
		$table = '';
		$ids = [];

		$qb->method('expr')->willReturn($this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class));
		$qb->method('select')->willReturnSelf();
		$qb->method('orderBy')->willReturnSelf();
		$qb->method('delete')->willReturnCallback(function (string $t) use ($qb, &$table) {
			$table = $t;
			return $qb;
		});
		$qb->method('from')->willReturnCallback(function (string $t) use ($qb, &$table) {
			$table = $t;
			return $qb;
		});
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) use (&$ids) {
			$ids = $value;
			return 'ids';
		});
		$qb->method('where')->willReturnSelf();
		$qb->method('executeQuery')->willReturnCallback(function () use (&$table) {
			$rows = $this->rows[$table] ?? [];
			$result = $this->createMock(\OCP\DB\IResult::class);
			$result->method('fetch')->willReturnCallback(function () use (&$rows) {
				return array_shift($rows) ?? false;
			});
			return $result;
		});
		$qb->method('executeStatement')->willReturnCallback(function () use (&$table, &$ids) {
			$this->deletes[] = ['table' => $table, 'ids' => array_map('intval', $ids)];
			return count($ids);
		});

		return $qb;
	}

	private function runPreSchemaChange(): void {
		$this->migration->preSchemaChange(
			$this->createMock(IOutput::class),
			static fn () => null,
			[],
		);
	}

	/**
	 * @param list<array{0: class-string, 1: int}> $queued [job class, row id] pairs that have a background job entry
	 */
	private function setQueuedJobs(array $queued): void {
		$this->jobList->method('has')->willReturnCallback(
			static fn (string $class, array $argument): bool => in_array([$class, $argument['id']], $queued, true),
		);
	}

	public function testKeepsQueuedRowOverDuplicateWithoutBackgroundJob(): void {
		$this->rows['user_export_jobs'] = [
			['id' => '1', 'source_user' => 'bob', 'status' => '0'],
			['id' => '2', 'source_user' => 'bob', 'status' => '0'],
		];
		$this->setQueuedJobs([[UserExportJob::class, 1]]);
		$this->jobList->expects($this->never())->method('remove');

		$this->runPreSchemaChange();

		$this->assertSame([['table' => 'user_export_jobs', 'ids' => [2]]], $this->deletes);
	}

	public function testKeepsQueuedRowWithHigherId(): void {
		$this->rows['user_export_jobs'] = [
			['id' => '4', 'source_user' => 'alice', 'status' => '0'],
			['id' => '9', 'source_user' => 'alice', 'status' => '0'],
		];
		$this->setQueuedJobs([[UserExportJob::class, 9]]);

		$this->runPreSchemaChange();

		$this->assertSame([['table' => 'user_export_jobs', 'ids' => [4]]], $this->deletes);
	}

	public function testKeepsStartedRowWhenBothHaveBackgroundJobs(): void {
		$this->rows['user_export_jobs'] = [
			['id' => '30', 'source_user' => 'carol', 'status' => '0'],
			['id' => '31', 'source_user' => 'carol', 'status' => '1'],
		];
		$this->setQueuedJobs([[UserExportJob::class, 30], [UserExportJob::class, 31]]);
		$this->jobList->expects($this->once())->method('remove')->with(UserExportJob::class, ['id' => 30]);

		$this->runPreSchemaChange();

		$this->assertSame([['table' => 'user_export_jobs', 'ids' => [30]]], $this->deletes);
	}

	public function testKeepsOldestRowWhenNoDuplicateHasBackgroundJob(): void {
		$this->rows['user_import_jobs'] = [
			['id' => '8', 'target_user' => 'admin', 'status' => '0'],
			['id' => '9', 'target_user' => 'admin', 'status' => '0'],
			['id' => '10', 'target_user' => 'admin', 'status' => '0'],
		];
		$this->setQueuedJobs([]);

		$this->runPreSchemaChange();

		$this->assertSame([['table' => 'user_import_jobs', 'ids' => [9, 10]]], $this->deletes);
	}

	public function testKeepsQueuedImportRowAndLeavesOtherUsersAlone(): void {
		$this->rows['user_import_jobs'] = [
			['id' => '6', 'target_user' => 'dave', 'status' => '0'],
			['id' => '7', 'target_user' => 'dave', 'status' => '0'],
			['id' => '8', 'target_user' => 'erin', 'status' => '0'],
		];
		$this->setQueuedJobs([[UserImportJob::class, 6]]);

		$this->runPreSchemaChange();

		$this->assertSame([['table' => 'user_import_jobs', 'ids' => [7]]], $this->deletes);
	}

	/** Creates a schema with both job tables. */
	private function createSchema(bool $exportHasIndex, bool $importHasIndex): ISchemaWrapper&MockObject {
		$this->addedIndexes = [];
		$tables = [];
		foreach (['user_export_jobs' => $exportHasIndex, 'user_import_jobs' => $importHasIndex] as $name => $hasIndex) {
			$table = $this->createMock(ITable::class);
			$table->method('hasIndex')->willReturn($hasIndex);
			$table->method('addUniqueIndex')->willReturnCallback(function (array $columns, ?string $indexName) use ($table, $name) {
				$this->addedIndexes[$name] = [$columns, $indexName];
				return $table;
			});
			$tables[$name] = $table;
		}
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('getTable')->willReturnCallback(static fn (string $name) => $tables[$name]);
		return $schema;
	}

	public function testAddsUniqueIndexes(): void {
		$schema = $this->createSchema(false, false);

		$result = $this->migration->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertSame([
			'user_export_jobs' => [['source_user'], 'um_export_src_user_uniq'],
			'user_import_jobs' => [['target_user'], 'um_import_tgt_user_uniq'],
		], $this->addedIndexes);
	}

	public function testDoesNotAddExistingIndexes(): void {
		$schema = $this->createSchema(true, true);

		$result = $this->migration->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertNull($result);
		$this->assertSame([], $this->addedIndexes);
	}

	public function testDoesNothingWithoutDuplicates(): void {
		$this->rows['user_export_jobs'] = [
			['id' => '1', 'source_user' => 'bob', 'status' => '0'],
			['id' => '2', 'source_user' => 'alice', 'status' => '0'],
		];
		$this->setQueuedJobs([]);

		$this->runPreSchemaChange();

		$this->assertSame([], $this->deletes);
	}
}
