<?php

namespace SyncEngine\Messenger\Handler;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use SyncEngine\Controller\DefaultController;
use SyncEngine\Messenger\Message\AutomationBatch;
use SyncEngine\Model\AutomationModel;
use SyncEngine\Model\Enum\TraceStatus;
use SyncEngine\Model\TraceModel;
use SyncEngine\Runtime\Execute;
use SyncEngine\Runtime\ExecuteContext;

#[AsMessageHandler]
class AutomationBatchHandler
{
	public function __construct(
		// @phpstan-ignore-next-line property.onlyWritten (Required to trigger DI container initialization)
		private readonly DefaultController $controller,
		private readonly Execute           $executeService
	) {}

	public function __invoke( AutomationBatch $message ): void
	{
		// @todo Verify if we want do reset automatically.
		//DefaultController::getEntityManager()->clear();

		$model = AutomationModel::get( $message->getAutomationId() );

		// @todo Provide context about previous loop?
		$context = new ExecuteContext( $this->executeService, $model );

		$traceId = $message->getTraceId();
		if ( ! $traceId ) {
			throw new \LogicException( 'Trace ID is required for execution.' );
		}

		$trace = TraceModel::load( $model, $traceId );
		if ( ! $trace ) {
			throw new \LogicException( 'Could not find a registered trace.' );
		}

		// The message is only the trigger of a run. When a run takes longer than the transport's redeliver timeout
		// (one hour by default) the message is delivered again, while the first run is still busy.
		// A running trace with a fresh heartbeat (updatedAt) means that run is alive, so there is nothing to trigger:
		// return without an exception. The transport then sees a successful delivery and drops the message.
		$heartbeat = $trace->getEntity()?->getUpdatedAt();
		if (
			$trace->isStatus( TraceStatus::RUNNING )
			&& $heartbeat
			&& $heartbeat->getTimestamp() > time() - $model->getRunningTimeout()
		) {
			return;
		}

		$context->registerTrace( $trace );

		// Message payload can carry iterator-updated request state; queued trace payload is fallback.
		$query   = $message->getRequestQuery();
		$request = $message->getRequestParams();

		if ( empty( $query ) && empty( $request ) ) {
			// Fallback.
			$queuedRequest = $trace->getRequest();
			$query   = (array) ( $queuedRequest['query'] ?? [] );
			$request = (array) ( $queuedRequest['params'] ?? [] );
		}

		if ( $query || $request ) {
			$context->registerRequest( new Request( $query, $request ) );
		}

		$this->executeService->execute( $model, $context );
	}
}
