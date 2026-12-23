<?php

namespace SyncEngine\Service;

use Symfony\Bundle\FrameworkBundle\Secrets\AbstractVault;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class Encryption
{
	/**
	 * Marks a value as encrypted, including the format version.
	 */
	public const PREFIX = 'enc:v1:';

	private string $key;
	private const KEY_LENGTH = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
	private const NONCE_LENGTH = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

	public function __construct(
		#[Autowire(service: 'secrets.vault')]
		private readonly AbstractVault $vault,
		private string $keyName = 'ENCRYPTION_KEY',
	) {}

	public function setKeyName( string $keyName ): void
	{
		if ( isset( $this->key ) ) {
			throw new \RuntimeException('Cannot change key name after the key has been initialized.');
		}

		$this->keyName = $keyName;
	}

	/**
	 * Whether a key exists, even if it can't be read.
	 */
	public function hasKey(): bool
	{
		return array_key_exists( $this->keyName, $this->vault->list() ) || null !== $this->vault->reveal( $this->keyName );
	}

	/**
	 * Create the encryption key. An existing key is never replaced since that makes all encrypted data unreadable.
	 *
	 * @return bool True if a key is created, false if there already is a (readable) key.
	 */
	public function setup(): bool
	{
		if ( $this->hasKey() ) {
			$this->init();

			return false;
		}

		if ( ! $this->vault->list() ) {
			// Does nothing if the vault already has keys.
			$this->vault->generateKeys();
		}

		$this->vault->seal( $this->keyName, base64_encode( random_bytes( self::KEY_LENGTH ) ) );

		try {
			// The vault can seal without its private key, make sure the new key is readable.
			$this->init();
		} catch ( \RuntimeException $e ) {
			$this->vault->remove( $this->keyName );
			throw $e;
		}

		return true;
	}

	private function init(): void
	{
		if ( isset( $this->key ) ) {
			return;
		}

		$key = $this->vault->reveal( $this->keyName );

		if ( null === $key ) {
			$reason = $this->vault->getLastMessage();

			if ( $this->hasKey() ) {
				throw new \RuntimeException( 'The encryption key exists but cannot be read. ' . $reason );
			}

			throw new \RuntimeException( 'No encryption key found. Run `bin/console syncengine:encryption:setup` to create one.' );
		}

		$key = base64_decode( $key, true );

		if ( false === $key || self::KEY_LENGTH !== strlen( $key ) ) {
			throw new \RuntimeException( 'Invalid encryption key.' );
		}

		$this->key = $key;
	}

	/**
	 * Whether a stored value is encrypted. Doesn't need the key and doesn't check if the value can be decrypted.
	 */
	public function isEncrypted( string $data ): bool
	{
		return str_starts_with( $data, self::PREFIX );
	}

	public function encrypt( string $data ): string
	{
		$this->init();

		$nonce      = random_bytes( self::NONCE_LENGTH );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $data, '', $nonce, $this->key );

		return self::PREFIX . base64_encode( $nonce . $ciphertext );
	}

	public function decrypt( string $data ): string
	{
		if ( ! $this->isEncrypted( $data ) ) {
			throw new \RuntimeException( 'The data is not encrypted.' );
		}

		$this->init();

		$data = base64_decode( substr( $data, strlen( self::PREFIX ) ), true );

		if (
			$data === false ||
			strlen( $data ) <= self::NONCE_LENGTH
		) {
			throw new \RuntimeException('Invalid encrypted data.');
		}

		$nonce      = substr( $data, 0, self::NONCE_LENGTH );
		$ciphertext = substr( $data, self::NONCE_LENGTH );

		$decrypted = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, '', $nonce, $this->key );

		if ( $decrypted === false ) {
			throw new \RuntimeException('Decryption failed.');
		}

		return $decrypted;
	}
}
