<?php

namespace SyncEngine\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SyncEngine\Entity\ApiToken;
use SyncEngine\Entity\User;
use SyncEngine\Security\Scope\ScopeRegistry;
use SyncEngine\Tests\Fixture\TestUser;

class ApiRouteHealthTest extends WebTestCase
{
	private ?User $testUser = null;
	private ?string $apiToken = null;
	private ?\Symfony\Bundle\FrameworkBundle\KernelBrowser $client = null;

	protected function setUp(): void
	{
		$this->client = static::createClient();
		$container = $this->client->getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get( 'doctrine' )->getManager();

		/** @var UserPasswordHasherInterface $passwordHasher */
		$passwordHasher = $container->get( 'security.password_hasher' );

		$this->testUser = TestUser::getOrCreate( $em, $passwordHasher );

		// Create an API token for authenticated requests.
		$apiToken = new ApiToken();
		$apiToken->setUser( $this->testUser );
		$apiToken->setToken( bin2hex( random_bytes( 32 ) ) );
		$apiToken->setExpiresAt( new \DateTime( '+1 year' ) );
		$apiToken->setConfig( [ 'scopes' => ScopeRegistry::ALL ] );
		$em->persist( $apiToken );
		$em->flush();

		$this->apiToken = $apiToken->getToken();
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int|null, 3?: string}> Path, method, expected status, body.
	 */
	public static function provideRoutes(): array
	{
		return [

			// API endpoint (require ROLE_USER)
			'api_endpoint_list' => [ '/api/endpoint', 'GET', 200 ],
			'api_endpoint_action' => [ '/api/endpoint/test/nonexistent', 'GET', 404 ],

			// API (requires auth)
			'api_status' => [ '/api/status', 'GET', 200 ],
			'api_index' => [ '/api', 'GET', 200 ], // Redirect?

			// Sandbox / Preview (require ROLE_USER for /json/*, API token for /api/*)
			'api_preview_invalid_json' => [ '/api/preview', 'POST', 400, '{invalid' ], // Bad request
			'api_preview_invalid_type' => [ '/api/preview', 'POST', 400 ], // Bad request

			// REST API v1 (require API token auth)
			'api_rest_v1_automation_list' => [ '/api/rest/v1/automation', 'GET', 200 ],
			'api_rest_v1_connection_list' => [ '/api/rest/v1/connection', 'GET', 200 ],
			'api_rest_v1_flow_list' => [ '/api/rest/v1/flow', 'GET', 200 ],
			'api_rest_v1_routine_list' => [ '/api/rest/v1/routine', 'GET', 200 ],
			'api_rest_v1_storage_list' => [ '/api/rest/v1/storage', 'GET', 200 ],

			// REST API v1 - get entity (non-existent = 404, not 500)
			'api_rest_v1_automation_get_404' => [ '/api/rest/v1/automation/999999', 'GET', 404 ],
			'api_rest_v1_connection_get_404' => [ '/api/rest/v1/connection/999999', 'GET', 404 ],
			'api_rest_v1_flow_get_404' => [ '/api/rest/v1/flow/999999', 'GET', 404 ],
			'api_rest_v1_routine_get_404' => [ '/api/rest/v1/routine/999999', 'GET', 404 ],
			'api_rest_v1_storage_get_404' => [ '/api/rest/v1/storage/999999', 'GET', 404 ],

			// REST API v1 - create entity
			'api_rest_v1_automation_create' => [ '/api/rest/v1/automation', 'POST', 400 ], // Bad request because no body.
			'api_rest_v1_connection_create' => [ '/api/rest/v1/connection', 'POST', 400 ], // Bad request because no body.
			'api_rest_v1_flow_create' => [ '/api/rest/v1/flow', 'POST', 400 ], // Bad request because no body.
			'api_rest_v1_routine_create' => [ '/api/rest/v1/routine', 'POST', 400 ], // Bad request because no body.
			'api_rest_v1_storage_create' => [ '/api/rest/v1/storage', 'POST', 400 ], // Bad request because no body.

			// REST API v1 - update entity (non-existent = 404)
			'api_rest_v1_automation_update' => [ '/api/rest/v1/automation/999999', 'PUT', 404 ],
			'api_rest_v1_connection_update' => [ '/api/rest/v1/connection/999999', 'PUT', 404 ],
			'api_rest_v1_flow_update' => [ '/api/rest/v1/flow/999999', 'PUT', 404 ],
			'api_rest_v1_routine_update' => [ '/api/rest/v1/routine/999999', 'PUT', 404 ],
			'api_rest_v1_storage_update' => [ '/api/rest/v1/storage/999999', 'PUT', 404 ],

			// REST API v1 - delete entity (non-existent = 404)
			'api_rest_v1_automation_delete' => [ '/api/rest/v1/automation/999999', 'DELETE', 404 ],
			'api_rest_v1_connection_delete' => [ '/api/rest/v1/connection/999999', 'DELETE', 404 ],
			'api_rest_v1_flow_delete' => [ '/api/rest/v1/flow/999999', 'DELETE', 404 ],
			'api_rest_v1_routine_delete' => [ '/api/rest/v1/routine/999999', 'DELETE', 404 ],
			'api_rest_v1_storage_delete' => [ '/api/rest/v1/storage/999999', 'DELETE', 404 ],

			// REST API v1 - invalid entity
			'api_rest_v1_invalid_entity_list' => [ '/api/rest/v1/invalid_entity', 'GET', 501 ],
			'api_rest_v1_invalid_entity_create' => [ '/api/rest/v1/invalid_entity', 'POST', 501 ],
		];
	}

	/**
	 * @dataProvider provideRoutes
	 */
	public function testRouteNoFatalError( string $path, string $method, ?int $expectedStatus, string $body = '{}' ): void
	{
		$client = $this->getAuthenticatedClient();

		$headers = [
			'CONTENT_TYPE'       => 'application/json',
			'HTTP_AUTHORIZATION' => 'Bearer ' . $this->apiToken,
		];

		if ( $method === 'POST' ) {
			$client->request( $method, $path, [], [], $headers, $body );
		} else {
			$client->request( $method, $path, [], [], $headers );
		}

		$response = $client->getResponse();

		// Assert no 5xx server errors.
		if ( null !== $expectedStatus ) {
			$this->assertSame(
				$expectedStatus,
				$response->getStatusCode(),
				"Route '{$path}' ({$method}) returned {$response->getStatusCode()} instead of {$expectedStatus}\nMessage: {$response->getContent()}"
			);
		} else {
			$this->assertLessThan(
				500,
				$response->getStatusCode(),
				"Route '{$path}' ({$method}) returned 5xx error: {$response->getStatusCode()}\nMessage: {$response->getContent()}"
			);
		}

		$this->assertJson( $response->getContent() );
	}

	public function testInvalidTokenIsUnauthorized(): void
	{
		$client = $this->getAuthenticatedClient();
		$client->request( 'GET', '/api/status', [], [], [ 'HTTP_AUTHORIZATION' => 'Bearer invalid' ] );

		$this->assertSame( 401, $client->getResponse()->getStatusCode() );
	}

	private function getAuthenticatedClient(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
	{
		return $this->client;
	}
}
