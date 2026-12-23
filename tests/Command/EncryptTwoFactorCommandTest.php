<?php

namespace SyncEngine\Tests\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use SyncEngine\Command\EncryptTwoFactorCommand;
use SyncEngine\Entity\TwoFactor;
use SyncEngine\Entity\User;
use SyncEngine\Service\Encryption;

class EncryptTwoFactorCommandTest extends KernelTestCase
{
	private string $dir;
	private EntityManagerInterface $em;
	private Encryption $encryption;

	/**
	 * @var array<int, string> Plain secrets by method id.
	 */
	private array $secrets = [];

	protected function setUp(): void
	{
		// Use a separate vault, never the one from the project.
		$this->dir        = sys_get_temp_dir() . '/syncengine_encrypt_2fa_' . bin2hex( random_bytes( 8 ) );
		$this->encryption = new Encryption( new SodiumVault( $this->dir . '/test' ) );

		self::bootKernel();
		$this->em = static::getContainer()->get( 'doctrine' )->getManager();
		// Everything is rolled back, including the removal of methods left by other tests.
		$this->em->getConnection()->beginTransaction();
		$this->em->createQuery( 'DELETE FROM ' . TwoFactor::class )->execute();

		foreach ( [ 'AAAA', 'BBBB', 'CCCC' ] as $secret ) {
			$user = ( new User() )->setEmail( strtolower( $secret ) . '@example.com' )->setName( $secret );
			$user->setPassword( 'x' );
			$method = ( new TwoFactor() )->setType( 'totp' )->setSecret( $secret );
			$user->addTwoFactorMethod( $method );
			$user->setEmailAuthCode( '123456' );
			$this->em->persist( $user );
			$this->em->flush();
			$this->secrets[ $method->getId() ] = $secret;
		}
		$this->em->clear();
	}

	protected function tearDown(): void
	{
		$this->em->getConnection()->rollBack();
		( new Filesystem() )->remove( $this->dir );
		parent::tearDown();
	}

	private function getCommandTester( bool $enabled ): CommandTester
	{
		return new CommandTester( new EncryptTwoFactorCommand( $this->em, $this->encryption, $enabled ) );
	}

	/**
	 * @return array<int, string>
	 */
	private function getStored( string $type = 'totp' ): array
	{
		return array_column(
			$this->em->createQuery(
				'SELECT t.id, t.secret FROM ' . TwoFactor::class . ' t WHERE t.type = :type ORDER BY t.id'
			)->setParameter( 'type', $type )->getArrayResult(),
			'secret',
			'id'
		);
	}

	private function store( int $id, string $secret ): void
	{
		$this->em->createQuery( 'UPDATE ' . TwoFactor::class . ' t SET t.secret = :secret WHERE t.id = :id' )
			->execute( [ 'secret' => $secret, 'id' => $id ] );
	}

	public function testContinuesPartialRunAndDecryptsAgain(): void
	{
		$this->encryption->setup();

		// An earlier run stopped after the first secret.
		$first   = array_key_first( $this->secrets );
		$partial = $this->encryption->encrypt( $this->secrets[ $first ] );
		$this->store( $first, $partial );

		$tester = $this->getCommandTester( true );
		$this->assertSame( Command::SUCCESS, $tester->execute( [] ) );
		$this->assertStringContainsString( 'encrypted: 2, already encrypted: 1, failed: 0', $tester->getDisplay() );

		$stored = $this->getStored();
		$this->assertSame( $partial, $stored[ $first ] );
		$this->assertSame( $this->secrets, array_map( $this->encryption->decrypt( ... ), $stored ) );
		$this->assertSame( [ '123456' ], array_values( array_unique( $this->getStored( 'email' ) ) ) );

		$this->assertSame( Command::SUCCESS, $tester->execute( [] ) );
		$this->assertSame( $stored, $this->getStored() );

		$this->assertSame( Command::SUCCESS, $this->getCommandTester( false )->execute( [ '--decrypt' => true ] ) );
		$this->assertSame( $this->secrets, $this->getStored() );
	}

	public function testUnreadableSecretIsReportedAndKept(): void
	{
		$this->encryption->setup();
		$this->getCommandTester( true )->execute( [] );

		$first = array_key_first( $this->secrets );
		$this->store( $first, Encryption::PREFIX . 'broken' );

		$tester = $this->getCommandTester( false );
		$this->assertSame( Command::FAILURE, $tester->execute( [ '--decrypt' => true ] ) );
		$this->assertStringContainsString( 'decrypted: 2, already decrypted: 0, failed: 1', $tester->getDisplay() );
		$this->assertSame( [ $first => Encryption::PREFIX . 'broken' ] + $this->secrets, $this->getStored() );
	}

	public function testNothingChangesWithoutKeyOrWithOtherSetting(): void
	{
		$this->assertSame( Command::FAILURE, $this->getCommandTester( true )->execute( [] ) );
		$this->assertSame( Command::INVALID, $this->getCommandTester( false )->execute( [] ) );
		$this->assertSame( Command::INVALID, $this->getCommandTester( true )->execute( [ '--decrypt' => true ] ) );
		$this->assertSame( $this->secrets, $this->getStored() );
	}
}
