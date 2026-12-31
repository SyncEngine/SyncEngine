<?php

namespace SyncEngine\Tests\Messenger;

use SyncEngine\Controller\DefaultController;
use SyncEngine\Messenger\Handler\AutomationBatchHandler;
use SyncEngine\Messenger\Message\AutomationBatch;
use SyncEngine\Model\AutomationModel;
use SyncEngine\Model\Enum\TraceStatus;
use SyncEngine\Model\TraceModel;
use SyncEngine\Runtime\Execute;
use SyncEngine\Runtime\ExecuteResult;
use SyncEngine\Tests\TestCase\BaseTestCase;

class AutomationBatchHandlerTest extends BaseTestCase
{
	public function tearDown(): void
	{
		DefaultController::getEntityManager()->clear();
		parent::tearDown();
	}

	public function testRedeliveredMessageDoesNotStartASecondRun(): void
	{
		// A run that is busy: running, with a fresh heartbeat. The transport delivers the same message again.
		$message = $this->createMessage( TraceStatus::RUNNING );

		$execute = $this->createMock( Execute::class );
		$execute->expects( $this->never() )->method( 'execute' );

		( $this->createHandler( $execute ) )( $message );
	}

	public function testRunWithoutHeartbeatIsTakenOver(): void
	{
		$message = $this->createMessage( TraceStatus::RUNNING, new \DateTimeImmutable( '-1 hour' ) );

		$execute = $this->createMock( Execute::class );
		$execute->expects( $this->once() )->method( 'execute' )->willReturn( ExecuteResult::success( 'Done' ) );

		( $this->createHandler( $execute ) )( $message );
	}

	private function createHandler( Execute $execute ): AutomationBatchHandler
	{
		return new AutomationBatchHandler( static::getContainer()->get( DefaultController::class ), $execute );
	}

	private function createMessage( TraceStatus $status, ?\DateTimeImmutable $updatedAt = null ): AutomationBatch
	{
		$automation = AutomationModel::create();
		$automation->setName( 'Handler test ' . uniqid() );
		$automation->setEndpoint( 'handler-test-' . uniqid() );
		$automation->save( true );

		$trace = TraceModel::create();
		$trace->setStatus( $status );
		$trace->register( $automation );
		$automation->save( true );

		if ( $updatedAt ) {
			// Written directly: save() always sets the heartbeat to now.
			DefaultController::getEntityManager()->createQueryBuilder()
			                 ->update( $trace->getEntity()::class, 't' )
			                 ->set( 't.updatedAt', ':updatedAt' )
			                 ->where( 't.id = :id' )
			                 ->setParameter( 'updatedAt', $updatedAt )
			                 ->setParameter( 'id', $trace->getId() )
			                 ->getQuery()
			                 ->execute();
			DefaultController::getEntityManager()->clear();
		}

		return new AutomationBatch( $automation->getId(), $trace->getId() );
	}
}
