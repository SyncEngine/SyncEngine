<?php

namespace SyncEngine\Tests\Runtime;

use Symfony\Component\HttpFoundation\Request;
use SyncEngine\Runtime\Execute;
use SyncEngine\Runtime\ExecuteContext;
use SyncEngine\Task\Set;
use SyncEngine\Task\Trigger;
use SyncEngine\Tests\TestCase\PreviewRuntimeScenarioTestCase;

/**
 * `request.format` must only decode raw request bodies. Structured data (preview, Trigger) is used as-is.
 */
class RequestSourceFormatTest extends PreviewRuntimeScenarioTestCase
{
	private function getRequestSourceConfig(): array
	{
		return [
			'source'  => [ 'request' ],
			'request' => [ 'format' => [ '_class' => 'Json' ], 'param' => 'order' ],
			'actions' => 'tasks',
			'tasks'   => [
				[
					'_class' => Set::_getClassLocator(),
					'_ref'   => 'mark',
					'params' => [ [ 'key' => 'received', 'value' => true ] ],
				],
			],
		];
	}

	public function testRawHttpBodyIsDecoded(): void
	{
		$automation = $this->createAutomationScenario( 'request-format-raw', $this->getRequestSourceConfig() );

		$execute = static::getContainer()->get( Execute::class );
		$context = new ExecuteContext( $execute, $automation );
		$request = Request::create( '/', 'POST', [], [], [], [], json_encode( [ 'order' => [ 'id' => 5 ] ] ) );

		$result = $execute->execute( $automation, $context, $request );

		$this->assertSame( [], $context->getErrors() );
		$this->assertSame( [ 'id' => 5, 'received' => true ], $result->getData()->get() );
	}

	public function testPreviewWithStructuredData(): void
	{
		$result = $this->executePreview( 'automation', [
			'config' => $this->getRequestSourceConfig(),
			'data'   => [ 'order' => [ 'id' => 7 ] ],
		] );

		$this->assertTrue( $result['success'], $this->getLastErrorMessage( $result ) );
		$this->assertSame( [ 'id' => 7, 'received' => true ], $result['data']['Return'] );
	}

	public function testTriggeredAutomationWithPassedData(): void
	{
		$child = $this->createAutomationScenario( 'request-format-child', $this->getRequestSourceConfig() );

		// The parent receives structured data (no format); it passes `payload` to the child, which has a JSON format set.
		$parent = $this->createAutomationScenario( 'request-format-parent', [
			'source'  => [ 'request' ],
			'actions' => 'tasks',
			'tasks'   => [
				[
					'_class'        => Trigger::_getClassLocator(),
					'_ref'          => 'run_child',
					'action'        => 'automation',
					'automation'    => $child->getId(),
					'pass_data'     => true,
					'override_data' => true,
					'key'           => 'payload',
				],
			],
		] );

		$result = $this->executeAutomationScenario( $parent, [ 'payload' => [ 'order' => [ 'id' => 9 ] ] ] );

		$this->assertSame( [], $this->getLastAutomationContext()->getErrors() );
		$this->assertSame( [ 'id' => 9, 'received' => true ], $result->getData()->get()['payload'] );
	}
}
