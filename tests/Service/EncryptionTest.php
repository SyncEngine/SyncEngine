<?php

namespace SyncEngine\Tests\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use SyncEngine\Command\EncryptionSetupCommand;
use SyncEngine\Service\Encryption;

class EncryptionTest extends TestCase
{
	private string $dir;

	protected function setUp(): void
	{
		// Use a separate vault, never the one from the project.
		$this->dir = sys_get_temp_dir() . '/syncengine_encryption_' . bin2hex( random_bytes( 8 ) );
	}

	protected function tearDown(): void
	{
		( new Filesystem() )->remove( $this->dir );
	}

	/**
	 * Each instance reads the vault from disk, like a new request.
	 */
	private function createEncryption(): Encryption
	{
		return new Encryption( new SodiumVault( $this->dir . '/test' ) );
	}

	/**
	 * @return array<string, string>
	 */
	private function getVaultFiles(): array
	{
		$files = glob( $this->dir . '/test/*' );

		return array_combine( $files, array_map( 'file_get_contents', $files ) );
	}

	public function testEncryptAndDecrypt(): void
	{
		$this->assertFalse( $this->createEncryption()->hasKey() );
		$this->assertTrue( $this->createEncryption()->setup() );
		$this->assertTrue( $this->createEncryption()->hasKey() );

		$encrypted = $this->createEncryption()->encrypt( 'secret' );

		$this->assertNotSame( 'secret', $encrypted );
		$this->assertSame( 'secret', $this->createEncryption()->decrypt( $encrypted ) );
	}

	public function testEncryptedDataIsRecognised(): void
	{
		$encryption = $this->createEncryption();
		$encryption->setup();
		$encrypted = $encryption->encrypt( 'secret' );

		$this->assertStringStartsWith( 'enc:v1:', $encrypted );
		$this->assertTrue( $encryption->isEncrypted( $encrypted ) );
		$this->assertFalse( $encryption->isEncrypted( 'secret' ) );

		// Unmarked data is never passed off as decrypted.
		$this->expectExceptionMessage( 'not encrypted' );
		$encryption->decrypt( 'secret' );
	}

	public function testMissingKeyIsNotCreatedOnUse(): void
	{
		try {
			$this->createEncryption()->encrypt( 'secret' );
			$this->fail( 'Encrypting without a key should fail' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'No encryption key found', $e->getMessage() );
		}

		$this->assertSame( [], $this->getVaultFiles() );
	}

	public function testSetupKeepsExistingKey(): void
	{
		$this->createEncryption()->setup();
		$encrypted = $this->createEncryption()->encrypt( 'secret' );

		$this->assertFalse( $this->createEncryption()->setup() );
		$this->assertSame( 'secret', $this->createEncryption()->decrypt( $encrypted ) );
	}

	/**
	 * An unreadable key can be a temporary problem, so it should never be replaced.
	 *
	 * @dataProvider provideUnavailableFiles
	 */
	public function testUnreadableKeyIsNeverReplaced( array $unavailable ): void
	{
		$this->createEncryption()->setup();
		$encrypted = $this->createEncryption()->encrypt( 'secret' );

		foreach ( $unavailable as $file ) {
			rename( $this->dir . '/test/' . $file, $this->dir . '/' . $file );
		}
		$files = $this->getVaultFiles();

		foreach ( [ 'encrypt', 'decrypt', 'setup' ] as $method ) {
			try {
				$encryption = $this->createEncryption();
				'setup' === $method ? $encryption->setup() : $encryption->$method( $encrypted );
				$this->fail( $method . ' should fail when the key is unreadable' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( $files, $this->getVaultFiles(), $method );
			}
		}

		foreach ( $unavailable as $file ) {
			rename( $this->dir . '/' . $file, $this->dir . '/test/' . $file );
		}

		$this->assertSame( 'secret', $this->createEncryption()->decrypt( $encrypted ) );
	}

	/**
	 * @return array<string, array{string[]}>
	 */
	public static function provideUnavailableFiles(): array
	{
		return [
			'private key' => [ [ 'test.decrypt.private.php' ] ],
			'both keys'   => [ [ 'test.decrypt.private.php', 'test.encrypt.public.php' ] ],
		];
	}

	public function testSetupFailsWithoutVaultPrivateKey(): void
	{
		( new SodiumVault( $this->dir . '/test' ) )->generateKeys();
		unlink( $this->dir . '/test/test.decrypt.private.php' );

		try {
			$this->createEncryption()->setup();
			$this->fail( 'Setup should fail when the new key is unreadable' );
		} catch ( \RuntimeException $e ) {
			$this->assertFalse( $this->createEncryption()->hasKey() );
		}
	}

	public function testSetupCommand(): void
	{
		$tester = new CommandTester( new EncryptionSetupCommand( $this->createEncryption() ) );
		$this->assertSame( Command::SUCCESS, $tester->execute( [] ) );
		$this->assertStringContainsString( 'key created', $tester->getDisplay() );

		$tester = new CommandTester( new EncryptionSetupCommand( $this->createEncryption() ) );
		$this->assertSame( Command::SUCCESS, $tester->execute( [] ) );
		$this->assertStringContainsString( 'already exists', $tester->getDisplay() );

		unlink( $this->dir . '/test/test.decrypt.private.php' );

		$tester = new CommandTester( new EncryptionSetupCommand( $this->createEncryption() ) );
		$this->assertSame( Command::FAILURE, $tester->execute( [] ) );
	}
}
