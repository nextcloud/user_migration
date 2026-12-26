<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\UserMigration\Tests\Unit;

use OC\AppFramework\Bootstrap\Coordinator;
use OC\AppFramework\Bootstrap\RegistrationContext;
use OCA\UserMigration\BackgroundJob\UserExportJob;
use OCA\UserMigration\BackgroundJob\UserImportJob;
use OCA\UserMigration\Db\UserExport;
use OCA\UserMigration\Db\UserExportMapper;
use OCA\UserMigration\Db\UserImport;
use OCA\UserMigration\Db\UserImportMapper;
use OCA\UserMigration\Service\UserMigrationService;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use OCP\UserMigration\UserMigrationException;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Container\ContainerInterface;
use Test\TestCase;

class UserMigrationServiceQueueTest extends TestCase {
	private UserExportMapper&MockObject $exportMapper;
	private UserImportMapper&MockObject $importMapper;
	private IJobList&MockObject $jobList;
	private Coordinator&MockObject $coordinator;
	private IUser&MockObject $user;
	private UserMigrationService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->exportMapper = $this->createMock(UserExportMapper::class);
		$this->importMapper = $this->createMock(UserImportMapper::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->coordinator = $this->createMock(Coordinator::class);
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('bob');

		$this->service = new UserMigrationService(
			$this->createMock(IRootFolder::class),
			$this->createMock(IConfig::class),
			$this->createMock(IUserManager::class),
			$this->createMock(ContainerInterface::class),
			$this->coordinator,
			$this->exportMapper,
			$this->importMapper,
			$this->jobList,
			$this->createMock(IAppConfig::class),
			$this->createMock(ISecureRandom::class),
			$this->createMock(IEventDispatcher::class),
		);
	}

	private function dbException(int $reason): Exception&MockObject {
		$e = $this->createMock(Exception::class);
		$e->method('getReason')->willReturn($reason);
		return $e;
	}

	public function testQueueExportJobInsertsRowAndAddsBackgroundJob(): void {
		$this->exportMapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (UserExport $export): UserExport {
				$export->setId(5);
				return $export;
			});
		$this->jobList->expects($this->once())->method('add')->with(UserExportJob::class, ['id' => 5]);

		$this->service->queueExportJob($this->user, ['files']);
	}

	public function testQueueExportJobIgnoresConcurrentDuplicate(): void {
		$this->exportMapper->method('insert')->willThrowException($this->dbException(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION));
		$this->jobList->expects($this->never())->method('add');

		$this->service->queueExportJob($this->user, ['files']);
	}

	public function testQueueExportJobRethrowsOtherDatabaseErrors(): void {
		$this->exportMapper->method('insert')->willThrowException($this->dbException(Exception::REASON_SERVER));
		$this->jobList->expects($this->never())->method('add');

		$this->expectException(UserMigrationException::class);
		$this->expectExceptionMessage('Error queueing export job');
		$this->service->queueExportJob($this->user, ['files']);
	}

	public function testQueueImportJobInsertsRowAndAddsBackgroundJob(): void {
		$this->coordinator->method('getRegistrationContext')->willReturn($this->createMock(RegistrationContext::class));
		$this->importMapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (UserImport $import): UserImport {
				$import->setId(7);
				return $import;
			});
		$this->jobList->expects($this->once())->method('add')->with(UserImportJob::class, ['id' => 7]);

		$this->service->queueImportJob($this->user, $this->user, '/a.export');
	}

	public function testQueueImportJobIgnoresConcurrentDuplicate(): void {
		$this->coordinator->method('getRegistrationContext')->willReturn($this->createMock(RegistrationContext::class));
		$this->importMapper->method('insert')->willThrowException($this->dbException(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION));
		$this->jobList->expects($this->never())->method('add');

		$this->service->queueImportJob($this->user, $this->user, '/a.export');
	}

	public function testQueueImportJobRethrowsOtherDatabaseErrors(): void {
		$this->coordinator->method('getRegistrationContext')->willReturn($this->createMock(RegistrationContext::class));
		$this->importMapper->method('insert')->willThrowException($this->dbException(Exception::REASON_SERVER));
		$this->jobList->expects($this->never())->method('add');

		$this->expectException(UserMigrationException::class);
		$this->expectExceptionMessage('Error queueing import job');
		$this->service->queueImportJob($this->user, $this->user, '/a.export');
	}
}
