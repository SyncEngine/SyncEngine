<?php

namespace SyncEngine\Tests\Auth;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SyncEngine\Entity\TwoFactor;
use SyncEngine\Entity\User;
use SyncEngine\Service\Encryption;
use SyncEngine\Tests\Fixture\TestUser;
use SyncEngine\Tests\Fixture\TestUserTwoFactor;
use SyncEngine\Tests\TestCase\WebTestCase;

class AccountTwoFactorTest extends WebTestCase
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

		$this->testUser = TestUser::getOrCreate( $em, $passwordHasher );

		// Ensure TOTP is disabled for this test by removing any existing methods.
		$this->testUser->getTwoFactorMethods()->clear();
		$this->testUser->setTwoFactorEnabled( false );
		$em->persist( $this->testUser );
		$em->flush();

		$this->client->loginUser( $this->testUser, 'main' );
	}

	/**
	 * Test that requesting TOTP setup generates a QR code and secret.
	 */
	public function testTotpSetupGeneratesQrCode(): void
	{
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/setup' );

		$this->assertResponseIsSuccessful();

		// Should contain a QR code or secret key display.
		$qrCode      = $crawler->filter( 'img[src*="data:image"]' )->count();
		$secretField = $crawler->filter( 'code' )->count();

		$this->assertGreaterThan(
			0,
			$qrCode + $secretField,
			'TOTP setup page should display QR code or secret key'
		);
	}

	/**
	 * Test that submitting a correct verification code enables TOTP.
	 */
	public function testTotpSetupWithValidCode(): void
	{
		// First, get the setup form to extract the generated secret.
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/setup' );

		// Find the TOTP verify form by looking for a form with a secret input.
		$totpFormNode = null;
		$formCount    = $crawler->filter( 'form' )->count();

		$crawler->filter( 'form' )->each(
			function ( Crawler $node ) use ( &$totpFormNode ) {
				if ( $node->filter( 'input[name="secret"]' )->count() > 0 ) {
					$totpFormNode = $node;
				}
			}
		);

		$this->assertNotNull( $totpFormNode, 'TOTP verify form not found. Form count: ' . $formCount );

		// Extract the secret from the hidden input in the form.
		$secretInput = $totpFormNode->filter( 'input[name="secret"]' )->first();
		$this->assertGreaterThan( 0, $secretInput->count(), 'Secret input not found in TOTP verify form' );

		$this->totpSecret = $secretInput->attr( 'value' );
		$this->assertNotNull( $this->totpSecret );

		// Generate a valid code for the current time window.
		$validCode = TestUserTwoFactor::generateTotpCode( $this->totpSecret );

		$form               = $totpFormNode->form();
		$form['_auth_code'] = $validCode;
		$form['secret']     = $this->totpSecret;

		$this->client->submit( $form );

		// After successful verification, should redirect to account index.
		$this->assertResponseRedirects( '/admin/account', 302 );

		// Verify TOTP is now enabled for the user by fetching fresh from DB.
		/** @var EntityManagerInterface $em */
		$em        = static::getContainer()->get( 'doctrine' )->getManager();
		$freshUser = $em->getRepository( User::class )->find( $this->testUser->getId() );

		$this->assertTrue( $freshUser->isTwoFactorEnabled(), 'TwoFactor should be enabled after verification' );
		$this->assertTrue( $freshUser->isTotpAuthenticationEnabled(), 'TOTP should be enabled after verification' );
	}

	/**
	 * Test that the secret is encrypted when enabled, and that 2FA is not enabled when it can't be encrypted.
	 *
	 * @dataProvider provideEncryptionSetups
	 */
	public function testTotpSetupWithEncryption( bool $enabled, bool $hasKey, ?bool $encrypted ): void
	{
		$dir        = sys_get_temp_dir() . '/syncengine_2fa_' . bin2hex( random_bytes( 8 ) );
		$encryption = new Encryption( new SodiumVault( $dir . '/test' ) );

		$previous = $_ENV['SYNCENGINE_ENCRYPT_2FA'] ?? null;

		$_ENV['SYNCENGINE_ENCRYPT_2FA'] = $enabled ? '1' : '0';

		try {
			if ( $hasKey ) {
				$encryption->setup();
			}

			// The page and the submit have to use the same (new) kernel.
			$this->client->request( 'GET', '/admin/account' );
			$this->client->disableReboot();
			static::getContainer()->set( Encryption::class, $encryption );

			$form   = $this->client->request( 'GET', '/admin/account/2fa/setup' )
				->filter( 'form:contains("Verify")' )->reduce(
					static fn( Crawler $node ) => $node->filter( 'input[name="secret"]' )->count() > 0
				)->form();
			$secret = $form['secret']->getValue();

			$this->client->submit( $form, [ '_auth_code' => TestUserTwoFactor::generateTotpCode( $secret ) ] );
			$this->assertResponseRedirects( '/admin/account' );

			$em = static::getContainer()->get( 'doctrine' )->getManager();
			$em->clear();
			$user   = $em->getRepository( User::class )->find( $this->testUser->getId() );
			$stored = $user->getTwoFactorMethod( 'totp' )?->getSecret();

			$this->assertSame( null !== $encrypted, $user->isTotpAuthenticationEnabled() );

			if ( $encrypted ) {
				$this->assertSame( $secret, $encryption->decrypt( $stored ) );
			} else {
				$this->assertSame( null === $encrypted ? null : $secret, $stored );
			}
		} finally {
			if ( null === $previous ) {
				unset( $_ENV['SYNCENGINE_ENCRYPT_2FA'] );
			} else {
				$_ENV['SYNCENGINE_ENCRYPT_2FA'] = $previous;
			}
			( new Filesystem() )->remove( $dir );
		}
	}

	/**
	 * @return array<string, array{bool, bool, ?bool}>
	 */
	public static function provideEncryptionSetups(): array
	{
		return [
			'disabled'            => [ false, true, false ],
			'enabled'             => [ true, true, true ],
			'enabled without key' => [ true, false, null ],
		];
	}

	/**
	 * Test that submitting an incorrect verification code fails gracefully.
	 */
	public function testTotpSetupWithInvalidCode(): void
	{
		// Get the setup form first (to get CSRF token and secret).
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/setup' );

		// Find the TOTP verify form by looking for a form with a secret input.
		$totpFormNode = null;
		$formCount    = $crawler->filter( 'form' )->count();

		$crawler->filter( 'form' )->each(
			function ( Crawler $node ) use ( &$totpFormNode ) {
				if ( $node->filter( 'input[name="secret"]' )->count() > 0 ) {
					$totpFormNode = $node;
				}
			}
		);

		$this->assertNotNull( $totpFormNode, 'TOTP verify form not found. Form count: ' . $formCount );

		// Extract the secret from the hidden input.
		$secretInput = $totpFormNode->filter( 'input[name="secret"]' )->first();
		$this->assertGreaterThan( 0, $secretInput->count(), 'Secret input not found in TOTP verify form' );

		$secret = $secretInput->attr( 'value' );

		$form               = $totpFormNode->form();
		$form['_auth_code'] = '000000';
		$form['secret']     = $secret;

		$this->client->submit( $form );

		// Should redirect back to setup with error flash.
		$this->assertResponseRedirects( '/admin/account/2fa/setup', 302 );
	}

	/**
	 * Test that disabling TOTP removes the method.
	 */
	public function testTotpDisableRemovesMethod(): void
	{
		// First, enable TOTP for this user.
		$container = static::getContainer();
		/** @var EntityManagerInterface $em */
		$em = $container->get( 'doctrine' )->getManager();

		// Get a managed entity from the current EM.
		$managedUser = $em->getRepository( User::class )->find( $this->testUser->getId() );

		$totpSecret = bin2hex( random_bytes( 20 ) );
		$twoFactor  = new TwoFactor();
		$twoFactor->setUser( $managedUser );
		$twoFactor->setType( 'totp' );
		$twoFactor->setSecret( $totpSecret );
		$twoFactor->setEnabled( true );

		$managedUser->addTwoFactorMethod( $twoFactor );
		$managedUser->setTwoFactorEnabled( true );
		$em->persist( $twoFactor );
		$em->flush();

		// Verify TOTP is enabled.
		$this->assertTrue( $managedUser->isTwoFactorEnabled() );
		$this->assertTrue( $managedUser->isTotpAuthenticationEnabled() );

		// Get the CSRF token from the disable form.
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/disable' );

		// Now submit the disable form with password.
		$formNode = $crawler->filter( 'form[action*="account/2fa/disable"]' )->first();
		$this->assertGreaterThan( 0, $formNode->count(), 'Form not found on disable page' );

		$form             = $formNode->form();
		$form['password'] = TestUser::PASSWORD;

		$this->client->submit( $form );

		// Get fresh user from DB.
		$freshUser = $em->getRepository( User::class )->find( $managedUser->getId() );

		// Verify TOTP is disabled.
		$this->assertFalse(
			$freshUser->isTotpAuthenticationEnabled(),
			'TOTP should be disabled after disable action'
		);
	}

	/**
	 * Test that the email setup page renders with working verify and resend links.
	 */
	public function testEmailSetupRendersVerifyForm(): void
	{
		// Never send real mail from tests.
		$mailer = $this->createMock( MailerInterface::class );
		$mailer->expects( $this->once() )->method( 'send' );
		static::getContainer()->set( 'mailer.mailer', $mailer );

		$this->client->request( 'GET', '/admin/account/2fa/email-setup' );

		$this->assertResponseIsSuccessful();
		$this->assertSelectorExists( 'form[action="/admin/account/2fa/email-verify"] input[name="_auth_code"]' );
		$this->assertSelectorExists( 'a[href="/admin/account/2fa/email-setup"]' );
	}

	/**
	 * Test that a missing sender address shows an error instead of crashing.
	 */
	public function testEmailSetupWithoutSenderShowsError(): void
	{
		$mailer = $this->createMock( MailerInterface::class );
		$mailer->expects( $this->never() )->method( 'send' );
		static::getContainer()->set( 'mailer.mailer', $mailer );

		$sender = $_ENV['SYNCENGINE_MAILER_SENDER'] ?? '';

		$_ENV['SYNCENGINE_MAILER_SENDER'] = '';

		try {
			$this->client->request( 'GET', '/admin/account/2fa/email-setup' );
		} finally {
			$_ENV['SYNCENGINE_MAILER_SENDER'] = $sender;
		}

		$this->assertResponseRedirects( '/admin/account' );
	}

	/**
	 * Test that an emailed code enables 2FA while valid, and is rejected once expired.
	 *
	 * @dataProvider provideEmailCodeExpiry
	 */
	public function testEmailVerifyHonoursExpiry( int $expiresIn, string $redirect, bool $enabled ): void
	{
		$mailer = $this->createMock( MailerInterface::class );
		static::getContainer()->set( 'mailer.mailer', $mailer );

		$this->client->disableReboot();
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/email-setup' );
		$form    = $crawler->filter( 'form[action="/admin/account/2fa/email-verify"]' )->form();

		$em   = static::getContainer()->get( 'doctrine' )->getManager();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$code = $user->getEmailAuthCode();
		$age  = User::EMAIL_AUTH_CODE_TTL - $expiresIn;
		$user->getTwoFactorMethod( 'email' )->setUpdatedAt( new \DateTimeImmutable( "-{$age} seconds" ) );
		$em->flush();

		$this->client->submit( $form, [ '_auth_code' => $code ] );

		$this->assertResponseRedirects( $redirect );

		$em->clear();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$this->assertSame( $enabled, $user->isTwoFactorEnabled() );
		$this->assertSame( $enabled, null !== $user->getTwoFactorMethod( 'email' )->getVerifiedAt() );
	}

	/**
	 * @return array<string, array{int, string, bool}>
	 */
	public static function provideEmailCodeExpiry(): array
	{
		return [
			'valid'   => [ 300, '/admin/account', true ],
			'expired' => [ -1, '/admin/account/2fa/email-setup', false ],
		];
	}

	/**
	 * Test that disabling 2FA removes every method, not just the first one.
	 */
	public function testDisableRemovesAllMethods(): void
	{
		$em   = static::getContainer()->get( 'doctrine' )->getManager();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$user->setEmailAuthCode( '123456' );
		TestUserTwoFactor::enableTotpWithSecret( $em, $user, TestUserTwoFactor::generateTotpSecret() );
		$this->assertCount( 2, $user->getTwoFactorMethods() );

		$crawler = $this->client->request( 'GET', '/admin/account/2fa/disable' );
		$form    = $crawler->filter( 'form[action="/admin/account/2fa/disable"]' )->form();
		$this->client->submit( $form, [ 'password' => TestUser::PASSWORD ] );
		$this->assertResponseRedirects( '/admin/account' );

		$em = static::getContainer()->get( 'doctrine' )->getManager();
		$em->clear();
		$user = $em->getRepository( User::class )->find( $this->testUser->getId() );
		$this->assertFalse( $user->isTwoFactorEnabled() );
		$this->assertCount( 0, $user->getTwoFactorMethods() );
	}

	/**
	 * Test that unauthenticated users cannot access account 2FA routes.
	 */
	public function testUnauthenticatedAccessToAccount2faRedirectsToLogin(): void
	{
		// Logout the current user by making a request to the logout path.
		$this->client->request( 'GET', '/logout' );

		// Try to access TOTP setup without authentication.
		$crawler = $this->client->request( 'GET', '/admin/account/2fa/setup' );

		// Should redirect to login.
		$this->assertResponseRedirects( '/login', 302 );
	}
}
