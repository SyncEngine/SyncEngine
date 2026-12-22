<?php

namespace SyncEngine\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use SyncEngine\Entity\User;
use SyncEngine\Tests\Fixture\TestUser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Doctrine\ORM\EntityManagerInterface;

class RouteHealthTest extends WebTestCase
{
	private ?User $testUser = null;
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

		$this->client->loginUser( $this->testUser, 'main' );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int|null, 3?: string}> Path, method, expected status, body.
	 */
	public static function provideRoutes(): array
	{
		return [
			// Core (public)
			'index' => [ '/', 'GET', 302 ], // Redirect to /admin

			// JSON metadata endpoints (require ROLE_USER)
			'json_preferences' => [ '/admin/json/preferences', 'POST', 200 ],
			'json_blueprints' => [ '/admin/json/blueprints', 'GET', 200 ],
			'json_codecs' => [ '/admin/json/codecs', 'GET', 200 ],
			'json_columns' => [ '/admin/json/columns', 'GET', 200 ],
			'json_tasks' => [ '/admin/json/tasks', 'GET', 200 ],
			'json_webservices' => [ '/admin/json/webservices', 'GET', 200 ],
			'json_onboarding' => [ '/admin/json/onboarding', 'GET', 404 ], // Should have onboarding resource.
			'json_onboarding_invalid_sequence' => [ '/admin/json/onboarding?sequence=nonexistent', 'GET', 404 ],
			'json_webservice_retrieve_no_connection' => [ '/admin/json/webservice/retrieve', 'GET', 400 ],

			// Sandbox / Preview (require ROLE_USER for /admin/json/*, API token for /api/*)
			'json_preview_invalid_json' => [ '/admin/json/preview', 'POST', 400, '{invalid' ], // Bad request
			'json_preview_invalid_type' => [ '/admin/json/preview', 'POST', 400 ], // Bad request

			// Execute (require ROLE_USER)
			//'execute_clear_cache' => [ '/execute/clear:cache', 'GET', 200 ],

			// Admin / System (require ROLE_ADMIN, under /admin prefix)
			/*'admin_index' => [ '/admin', 'GET', 200 ],
			'system_info' => [ '/admin/system/info', 'GET', 200 ],
			'system_env' => [ '/admin/system/env', 'GET', 200 ],
			'system_processes' => [ '/admin/system/processes', 'GET', 200 ],
			'admin_heartbeat' => [ '/admin/heartbeat', 'GET', 200 ],*/

			// Menu / Hooks (require ROLE_USER)
			/*'json_menu_default' => [ '/admin/json/menu/default', 'GET', 200 ],
			'json_menu_invalid' => [ '/admin/json/menu/nonexistent', 'GET', 200 ],
			'json_hook_default' => [ '/admin/json/hook/default', 'GET', 200 ],
			'json_hook_invalid' => [ '/admin/json/hook/nonexistent', 'GET', 200 ],*/
		];
	}

	/**
	 * @dataProvider provideRoutes
	 */
	public function testRouteNoFatalError( string $path, string $method, ?int $expectedStatus, string $body = '{}' ): void
	{
		$client = $this->getAuthenticatedClient();

		$token = bin2hex(random_bytes(32));

		$tokenName = $client->getContainer()->get( 'security.csrf.token_manager' )->getToken( 'client' )->getValue();

		$headers = [
			'HTTP_' . $tokenName => $token,
		];

		$client->getCookieJar()->set( new \Symfony\Component\BrowserKit\Cookie( $tokenName, $token ) );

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

		if ( str_contains( $path, '/json/' ) ) {
			$this->assertJson( $response->getContent() );
		}
	}

	private function getAuthenticatedClient(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
	{
		return $this->client;
	}
}
