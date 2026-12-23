<?php

namespace SyncEngine\Tests\Auth;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SyncEngine\Entity\TwoFactor;
use SyncEngine\Entity\User;
use SyncEngine\Service\Encryption;
use SyncEngine\Tests\Fixture\TestUser;
use SyncEngine\Tests\Fixture\TestUserTwoFactor;
use SyncEngine\Tests\TestCase\WebTestCase;

class LoginTwoFactorTest extends WebTestCase
{
	private ?User $testUser = null;
	private ?string $totpSecret = null;
	private ?KernelBrowser $client = null;

	protected function setUp(): void
	{
		$this->client = static::createClient();
		$container    = $this->client->getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get( 'doctrine' )->getManager();

		/** @var UserPasswordHasherInterface $passwordHasher */
		$passwordHasher = $container->get( 'security.password_hasher' );

		// Create a user with TOTP enabled and a known secret for testing.
		$this->testUser   = TestUser::getOrCreate( $em, $passwordHasher );
		$this->totpSecret = TestUserTwoFactor::generateTotpSecret();

		$this->testUser->getTwoFactorMethods()->clear();

		$twoFactor = new TwoFactor();
		$twoFactor->setUser( $this->testUser );
		$twoFactor->setType( 'totp' );
		$twoFactor->setSecret( $this->totpSecret );
		$twoFactor->setEnabled( true );

		$this->testUser->addTwoFactorMethod( $twoFactor );
		$this->testUser->setTwoFactorEnabled( true );

		$em->persist( $twoFactor );
		$em->persist( $this->testUser );
		$em->flush();
	}

	public function startLoginSequence(): Crawler
	{
		$result = $this->client->request( 'GET', '/login' );

		$this->assertResponseIsSuccessful();

		$form = $result->filter( 'form' )->first()->form();

		$this->client->submit(
			$form,
			[
				'_username' => $this->testUser->getEmail(),
				'_password' => TestUser::PASSWORD,
			]
		);

		return $this->client->followRedirect();
	}

	/**
	 * Test that a user without 2FA enrolled is redirected to normal login.
	 */
	public function testLogin2faRedirectWhenNoTotpEnrolled(): void
	{
		// Create a user without TOTP enabled.
		$container = static::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get( 'doctrine' )->getManager();

		$this->testUser->setTwoFactorEnabled( false );
		foreach ( $this->testUser->getTwoFactorMethods() as $method ) {
			$this->testUser->removeTwoFactorMethod( $method );
		}
		$em->persist( $this->testUser );
		$em->flush();

		$crawler = $this->startLoginSequence();

		$current_location = $crawler->getUri();
		$this->assertStringContainsString(
			'/admin',
			$current_location,
			'User without 2FA should be redirected to /admin'
		);

		// Accessing /login/2fa without TOTP enrolled should return a 403.
		$this->client->request( 'GET', '/login/2fa' );

		$this->assertGreaterThanOrEqual(
			400,
			$this->client->getResponse()->getStatusCode(),
			'Accessing /login/2fa without TOTP enrolled should return an error (4xx/5xx)'
		);
	}

	/**
	 * Test that a user with TOTP enabled sees the 2FA form.
	 */
	public function testLogin2faRendersFormForTotpUser(): void
	{
		$this->startLoginSequence();

		$this->assertTrue( $this->testUser->isTotpAuthenticationEnabled() );

		// Access the 2FA form directly (in real flow, this is redirected after password auth).
		$this->client->request( 'GET', '/login/2fa' );

		$this->assertResponseIsSuccessful();
		$this->assertSelectorExists( 'form' );

		// The auth code field name comes from the firewall config (default: _auth_code).
		$this->assertSelectorExists( 'input[name="_auth_code"]' );
	}

	/**
	 * Test that submitting a correct TOTP code completes authentication.
	 */
	public function testLogin2faCheckWithValidCode(): void
	{
		$this->startLoginSequence();

		$this->assertTrue( $this->testUser->isTotpAuthenticationEnabled() );

		// Get the CSRF token from the 2FA form.
		$crawler = $this->client->request( 'GET', '/login/2fa' );

		// Submit the 2FA check form using the form node directly.
		$form = $crawler->filter( 'form' )->first()->form();
		$form['_auth_code']->setValue( TestUserTwoFactor::generateTotpCode( $this->totpSecret ) );

		$this->client->submit( $form );

		// After successful 2FA, the user should be redirected.
		$this->assertResponseRedirects();

		$redirect = $this->client->getResponse()->headers->get( 'Location' );

		$this->assertStringNotContainsString(
			'2fa',
			$redirect,
			'After successful 2FA, should not redirect back to /login/2fa'
		);
	}

	/**
	 * Test that an encrypted secret works, also when encryption is not enabled (anymore), and never skips 2FA when the
	 * key is unavailable. An email code can be used in that case.
	 *
	 * @dataProvider provideEncryptedLogins
	 */
	public function testLogin2faWithEncryptedSecret( bool $hasKey, bool $validCode, bool $loggedIn ): void
	{
		$dir   = sys_get_temp_dir() . '/syncengine_2fa_' . bin2hex( random_bytes( 8 ) );
		$vault = new SodiumVault( $dir . '/test' );

		try {
			$encryption = new Encryption( $vault );
			$encryption->setup();
			$encrypted = $encryption->encrypt( $this->totpSecret );

			$em = static::getContainer()->get( 'doctrine' )->getManager();
			$this->testUser->getTwoFactorMethod( 'totp' )->setSecret( $encrypted );
			$em->flush();

			$this->startLoginSequence();
			$form = $this->client->request( 'GET', '/login/2fa' )->filter( 'form' )->first()->form();
			$code = $validCode ? TestUserTwoFactor::generateTotpCode( $this->totpSecret ) : '000000';

			// Replace the service in a new kernel and keep that kernel for the next requests.
			$this->client->getKernel()->shutdown();
			$this->client->getKernel()->boot();
			$this->client->disableReboot();
			static::getContainer()->set(
				Encryption::class,
				$hasKey ? $encryption : new Encryption( new SodiumVault( $dir . '/empty' ) )
			);
			$this->client->submit( $form, [ '_auth_code' => $code ] );

			$this->assertResponseRedirects();
			$redirect = $this->client->getResponse()->headers->get( 'Location' );
			$this->assertSame( ! $loggedIn, str_contains( $redirect, '2fa' ) );

			// The session contains the user, it should never contain the decrypted secret.
			$session = serialize( $this->client->getRequest()->getSession()->all() );
			$this->assertStringContainsString( TestUser::EMAIL, $session );
			$this->assertStringNotContainsString( $this->totpSecret, $session );

			$this->client->request( 'GET', '/admin/account' );
			$this->assertSame( $loggedIn, $this->client->getResponse()->isSuccessful() );

			if ( ! $hasKey ) {
				$this->client->request( 'GET', '/login/2fa' );
				$this->assertSelectorTextContains( '.alert', 'Use an email code instead' );

				// An email code doesn't need the key.
				$crawler = $this->client->request( 'GET', '/login/2fa?preferProvider=email' );
				$code    = static::getContainer()->get( 'doctrine' )->getManager()
					->getRepository( User::class )->find( $this->testUser->getId() )->getEmailAuthCode();
				$this->assertNotNull( $code );
				$this->client->submit( $crawler->filter( 'form' )->first()->form(), [ '_auth_code' => $code ] );
				$this->client->request( 'GET', '/admin/account' );
				$this->assertResponseIsSuccessful();
			}
		} finally {
			( new Filesystem() )->remove( $dir );
		}
	}

	/**
	 * @return array<string, array{bool, bool, bool}>
	 */
	public static function provideEncryptedLogins(): array
	{
		return [
			'valid code'   => [ true, true, true ],
			'invalid code' => [ true, false, false ],
			'missing key'  => [ false, true, false ],
		];
	}

	/**
	 * Test that submitting an invalid TOTP code shows an error.
	 */
	public function testLogin2faCheckWithInvalidCode(): void
	{
		// Set up the TwoFactorToken to simulate post-password-auth state.
		$this->startLoginSequence();

		// Get the CSRF token from the 2FA form.
		$crawler = $this->client->request( 'GET', '/login/2fa' );

		// Submit with an invalid code using the form node directly.
		$form               = $crawler->filter( 'form' )->first()->form();
		$form['_auth_code'] = '000000'; // Invalid code

		$this->client->submit( $form );

		// Should stay on the 2FA form with an error message.
		$this->assertResponseRedirects();

		$redirect = $this->client->getResponse()->headers->get( 'Location' );
		$this->assertStringContainsString(
			'/login/2fa',
			$redirect,
			'After invalid 2FA, should redirect back to /login/2fa'
		);

		$crawler = $this->client->followRedirect();

		// The Scheb bundle uses 'invalid' as the message key for invalid codes.
		$alertContent = $crawler->filter( '.alert, .error, [class*="error"], [class*="invalid"]' )->first()->text();
		$this->assertStringContainsStringIgnoringCase( 'valid', $alertContent );
	}

	/**
	 * Test that an emailed code logs the user in once and is cleared, and is rejected once expired.
	 *
	 * @dataProvider provideEmailCodes
	 */
	public function testLogin2faCheckWithEmailCode( int $age, bool $valid ): void
	{
		$em = static::getContainer()->get( 'doctrine' )->getManager();

		foreach ( $this->testUser->getTwoFactorMethods()->toArray() as $method ) {
			$this->testUser->removeTwoFactorMethod( $method );
		}
		$this->testUser->setTwoFactorEnabled( true );
		$em->flush();

		$this->startLoginSequence();
		$crawler = $this->client->request( 'GET', '/login/2fa' );
		$form    = $crawler->filter( 'form' )->first()->form();

		$em = static::getContainer()->get( 'doctrine' )->getManager();
		$em->clear();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$code = $user->getEmailAuthCode();
		$this->assertNotNull( $code );
		$user->getTwoFactorMethod( 'email' )->setUpdatedAt( new \DateTimeImmutable( "-{$age} seconds" ) );
		$em->flush();

		$form['_auth_code']->setValue( $code );
		$this->client->submit( $form );

		$this->assertResponseRedirects();
		$redirect = $this->client->getResponse()->headers->get( 'Location' );
		$this->assertSame( ! $valid, str_contains( $redirect, '2fa' ) );

		$em = static::getContainer()->get( 'doctrine' )->getManager();
		$em->clear();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$this->assertSame( $valid ? '' : $code, $user->getTwoFactorMethod( 'email' )->getSecret() );
		$this->assertTrue( $user->isTwoFactorEnabled() );
	}

	/**
	 * Test that the login form shows an error when the code can't be emailed, and tries again on reload.
	 *
	 * @dataProvider provideMailErrors
	 */
	public function testLogin2faShowsErrorWhenEmailFails( bool $validSender ): void
	{
		$sender = $_ENV['SYNCENGINE_MAILER_SENDER'] ?? '';

		$this->startLoginSequence();

		try {
			$_ENV['SYNCENGINE_MAILER_SENDER'] = $validSender ? $sender : '';

			// Replace the service in a new kernel and keep that kernel for the next requests.
			$this->client->getKernel()->shutdown();
			$this->client->getKernel()->boot();
			$this->client->disableReboot();

			$sent   = 0;
			$fail   = true;
			$mailer = $this->createMock( MailerInterface::class );
			$mailer->method( 'send' )->willReturnCallback(
				static function () use ( &$sent, &$fail ) {
					$sent++;
					if ( $fail ) {
						throw new TransportException( 'Mail server is down' );
					}
				}
			);
			static::getContainer()->set( 'mailer.mailer', $mailer );

			$this->client->request( 'GET', '/login/2fa?preferProvider=email' );
			$this->assertResponseIsSuccessful();
			$this->assertSelectorTextContains( '.alert', 'Could not send verification email' );
			$this->assertSelectorExists( 'input[name="_auth_code"]' );
			$this->assertSelectorExists( 'a[href*="preferProvider=totp"]' );
			$this->assertSame( $validSender ? 1 : 0, $sent );

			// Still not logged in.
			$this->client->request( 'GET', '/admin/account' );
			$this->assertResponseRedirects();

			if ( $validSender ) {
				$fail = false;
				$this->client->request( 'GET', '/login/2fa' );
				$this->assertResponseIsSuccessful();
				$this->assertSelectorNotExists( '.alert' );
				$this->assertSame( 2, $sent );
			}
		} finally {
			$_ENV['SYNCENGINE_MAILER_SENDER'] = $sender;
		}
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function provideMailErrors(): array
	{
		return [
			'mail server down' => [ true ],
			'missing sender'   => [ false ],
		];
	}

	/**
	 * @return array<string, array{int, bool}>
	 */
	public static function provideEmailCodes(): array
	{
		return [
			'valid'   => [ 0, true ],
			'expired' => [ User::EMAIL_AUTH_CODE_TTL, false ],
		];
	}
}
