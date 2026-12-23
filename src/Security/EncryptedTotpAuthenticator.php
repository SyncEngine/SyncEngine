<?php

namespace SyncEngine\Security;

use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use SyncEngine\Service\Encryption;

/**
 * Decrypts TOTP secrets while a code is checked. Plain secrets are passed on as is.
 */
#[AsDecorator( 'scheb_two_factor.security.totp_authenticator' )]
final class EncryptedTotpAuthenticator implements TotpAuthenticatorInterface
{
	public function __construct(
		private readonly TotpAuthenticatorInterface $inner,
		private readonly Encryption $encryption,
		private readonly LoggerInterface $logger,
	) {}

	public function checkCode( TwoFactorInterface $user, string $code ): bool
	{
		return $this->inner->checkCode( $this->withPlainSecret( $user ), $code );
	}

	public function getQRContent( TwoFactorInterface $user ): string
	{
		return $this->inner->getQRContent( $this->withPlainSecret( $user ) );
	}

	public function generateSecret(): string
	{
		return $this->inner->generateSecret();
	}

	/**
	 * The user is stored in the session, so the decrypted secret is only set on a temporary object.
	 */
	private function withPlainSecret( TwoFactorInterface $user ): TwoFactorInterface
	{
		$config = $user->getTotpAuthenticationConfiguration();

		if ( ! $config || ! $this->encryption->isEncrypted( $config->getSecret() ) ) {
			return $user;
		}

		try {
			$secret = $this->encryption->decrypt( $config->getSecret() );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'Could not decrypt 2FA secret: ' . $e->getMessage() );

			// Shown on the login form, the user stays logged out.
			throw new CustomUserMessageAuthenticationException( 'Your authenticator app cannot be verified. Please contact an administrator.' );
		}

		$config = new TotpConfiguration( $secret, $config->getAlgorithm(), $config->getPeriod(), $config->getDigits() );

		return new class( $user, $config ) implements TwoFactorInterface {
			public function __construct(
				private readonly TwoFactorInterface $user,
				private readonly TotpConfigurationInterface $config,
			) {}

			public function isTotpAuthenticationEnabled(): bool
			{
				return $this->user->isTotpAuthenticationEnabled();
			}

			public function getTotpAuthenticationUsername(): string
			{
				return $this->user->getTotpAuthenticationUsername();
			}

			public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
			{
				return $this->config;
			}
		};
	}
}
