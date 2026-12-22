<?php

namespace SyncEngine\Tests\Runtime;

use SyncEngine\Runtime\Execute;
use SyncEngine\Runtime\ExecuteContext;
use SyncEngine\Runtime\ExecuteData;
use SyncEngine\Structure\Data\ConfigData;
use SyncEngine\Task\Set;
use SyncEngine\Task\Trigger;
use SyncEngine\Tests\TestCase\RuntimeScenarioTestCase;

/**
 * "Configured" is decided on the raw config (ConfigData::isConfiguredValue()):
 * configured values override context variables with their parsed value (even null), unconfigured keys inherit.
 */
class ConfiguredVariablesTest extends RuntimeScenarioTestCase
{
	private const CONTEXT = [ 'tag' => 'ctx', 'empty' => 'ctx', 'zero' => 'ctx', 'false' => 'ctx', 'struct' => 'ctx', 'kept' => 'ctx' ];

	/** Raw variable config as stored by schema-driven forms. */
	private const VARIABLES = [
		'tag'    => '{{ variables.does_not_exist }}', // Configured: overrides with null.
		'empty'  => '',                                // Not configured: inherits.
		'zero'   => 0,                                 // Configured.
		'false'  => false,                             // Configured.
		'struct' => [ '$filter' => '' ],               // Empty structure: not configured, inherits.
	];

	public function testIsConfiguredValue(): void
	{
		foreach ( [ 'a', '{{ x }}', 0, '0', 0.0, false, true, [ 'a' ], [ 'x' => [ 'y' => 0 ] ] ] as $value ) {
			$this->assertTrue( ConfigData::isConfiguredValue( $value ), json_encode( $value ) );
		}
		foreach ( [ null, '', [], [ 'x' => '' ], [ 'x' => [ 'y' => null ] ] ] as $value ) {
			$this->assertFalse( ConfigData::isConfiguredValue( $value ), json_encode( $value ) );
		}

		$this->assertSame(
			[ 'tag', 'zero', 'false' ],
			array_keys( ConfigData::create( self::VARIABLES )->filterConfigured()->getArrayCopy() )
		);
	}

	private function createVariableEchoRoutine(): int
	{
		$params = [];
		foreach ( array_keys( self::CONTEXT ) as $key ) {
			$params[] = [ 'key' => $key, 'value' => '{{ variables.' . $key . ' ?? "NULL" }}' ];
		}

		return $this->createRoutineScenario( 'echo-variables', [
			[ '_class' => Set::_getClassLocator(), '_ref' => 'echo', 'force' => true, 'params' => $params ],
		] )->getId();
	}

	private function assertVariableRules( array $result ): void
	{
		$this->assertSame( 'NULL', $result['tag'], 'Configured tag overrides, even when unresolved' );
		$this->assertSame( 'ctx', $result['empty'], 'Empty string is not configured' );
		$this->assertSame( 0, $result['zero'], '0 is configured' );
		$this->assertSame( false, $result['false'], 'false is configured' );
		$this->assertSame( 'ctx', $result['struct'], 'Empty structure is not configured' );
		$this->assertSame( 'ctx', $result['kept'], 'Absent key inherits' );
	}

	private function createVariablesContext(): ExecuteContext
	{
		return new ExecuteContext( static::getContainer()->get( Execute::class ), variables: self::CONTEXT );
	}

	public function testTriggerRoutineVariables(): void
	{
		$execute = static::getContainer()->get( Execute::class );

		$data = $execute->executeTask( [
			'_class'        => Trigger::_getClassLocator(),
			'_ref'          => 'call_routine',
			'action'        => 'routine',
			'override_data' => true,
			'routine'       => [ 'id' => $this->createVariableEchoRoutine(), 'variables' => self::VARIABLES ],
		], $this->createVariablesContext(), new ExecuteData( [] ) );

		$this->assertVariableRules( $data->get() );
	}

	public function testFlowStepVariables(): void
	{
		$execute = static::getContainer()->get( Execute::class );

		$flow = $this->createFlowScenario( 'step-variables', [
			[ '_ref' => 'step_1', 'routine' => $this->createVariableEchoRoutine(), 'config' => [ 'variables' => self::VARIABLES ] ],
		] );

		$data = $execute->executeFlow( $flow, $this->createVariablesContext(), new ExecuteData( [] ) );

		$this->assertVariableRules( $data->get() );
	}

	public function testTriggerRoutineInputWithUnresolvedTagIsConfigured(): void
	{
		$execute = static::getContainer()->get( Execute::class );

		$routine = $this->createRoutineScenario( 'echo-input', [
			[ '_class' => Set::_getClassLocator(), '_ref' => 'mark', 'force' => true, 'params' => [ [ 'key' => 'routine_ran', 'value' => true ] ] ],
		] );
		$routine->setConfig( [ 'manual' => [ [ 'key' => 'name', 'column' => [ '_class' => 'Text' ] ] ] ], 'schema.input' );
		$routine->save( true );

		$trigger = [
			'_class'        => Trigger::_getClassLocator(),
			'_ref'          => 'call_with_input',
			'action'        => 'routine',
			'pass_data'     => true,
			'override_data' => true,
			'routine'       => [ 'id' => $routine->getId(), 'input' => [ 'name' => '{{ variables.does_not_exist }}' ] ],
		];

		// Configured (a tag): input is used instead of the passed data.
		$data = $execute->executeTask( $trigger, $this->createVariablesContext(), new ExecuteData( [ 'passed' => 1 ] ) );
		$this->assertArrayNotHasKey( 'passed', $data->get() );
		$this->assertTrue( $data->get()['routine_ran'] );

		// Empty structure: not configured, passed data is used.
		$trigger['routine']['input'] = [ 'name' => '' ];
		$data = $execute->executeTask( $trigger, $this->createVariablesContext(), new ExecuteData( [ 'passed' => 1 ] ) );
		$this->assertSame( 1, $data->get()['passed'] );
	}

	public function testNullUnconfigured(): void
	{
		$result = ConfigData::create( [
			'empty'  => '',
			'tag'    => '{{ x }}',
			'zero'   => 0,
			'false'  => false,
			'list'   => [],
			'nested' => [ 'empty' => '', 'value' => 'x' ],
		] )->nullUnconfigured()->getArrayCopy();

		$this->assertSame( [
			'empty'  => null,
			'tag'    => '{{ x }}',
			'zero'   => 0,
			'false'  => false,
			'list'   => [],
			'nested' => [ 'empty' => null, 'value' => 'x' ],
		], $result );
	}

	/** Routine with an input schema that echoes how input fields arrive. */
	private function createInputEchoRoutine(): int
	{
		$routine = $this->createRoutineScenario( 'echo-input-fields', [
			[
				'_class' => Set::_getClassLocator(),
				'_ref'   => 'echo',
				'force'  => true,
				'params' => [
					[ 'key' => 'untouched_fallback', 'value' => '{{ data.untouched ?? "dflt" }}' ],
				],
			],
		] );
		$routine->setConfig( [ 'manual' => [
			[ 'key' => 'untouched', 'column' => [ '_class' => 'Text' ] ],
			[ 'key' => 'value', 'column' => [ '_class' => 'Text' ] ],
			[ 'key' => 'resolved_empty', 'column' => [ '_class' => 'Text' ] ],
		] ], 'schema.input' );
		$routine->save( true );

		return $routine->getId();
	}

	private const INPUT = [ 'untouched' => '', 'value' => 'x', 'resolved_empty' => '{{ variables.empty_string }}' ];

	private function assertInputRules( array $result ): void
	{
		$this->assertArrayHasKey( 'untouched', $result, 'Keys are kept' );
		$this->assertNull( $result['untouched'], 'Untouched field becomes null' );
		$this->assertSame( 'dflt', $result['untouched_fallback'], '?? fallback applies to untouched fields' );
		$this->assertSame( 'x', $result['value'] );
		$this->assertSame( '', $result['resolved_empty'], 'A tag that resolves to "" keeps ""' );
	}

	public function testFlowStepInputUntouchedFieldsAreNull(): void
	{
		$execute = static::getContainer()->get( Execute::class );
		$context = new ExecuteContext( $execute, variables: [ 'empty_string' => '' ] );

		$flow = $this->createFlowScenario( 'step-input', [
			[ '_ref' => 'step_1', 'routine' => $this->createInputEchoRoutine(), 'config' => [ 'input' => self::INPUT ] ],
		] );

		$this->assertInputRules( $execute->executeFlow( $flow, $context, new ExecuteData( [] ) )->get() );
	}

	public function testTriggerRoutineInputUntouchedFieldsAreNull(): void
	{
		$execute = static::getContainer()->get( Execute::class );
		$context = new ExecuteContext( $execute, variables: [ 'empty_string' => '' ] );

		$data = $execute->executeTask( [
			'_class'        => Trigger::_getClassLocator(),
			'_ref'          => 'call_with_input',
			'action'        => 'routine',
			'override_data' => true,
			'routine'       => [ 'id' => $this->createInputEchoRoutine(), 'input' => self::INPUT ],
		], $context, new ExecuteData( [] ) );

		$this->assertInputRules( $data->get() );
	}
}
