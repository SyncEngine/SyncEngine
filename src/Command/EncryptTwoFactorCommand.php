<?php

namespace SyncEngine\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use SyncEngine\Entity\TwoFactor;
use SyncEngine\Service\Encryption;

/**
 * Every secret is saved separately and encrypted secrets are recognised by their prefix,
 * so this can be stopped and started again at any time.
 *
 * @return void
 */
#[AsCommand(
	name: 'syncengine:encryption:2fa',
	description: 'Encrypt (or decrypt) the existing authenticator app secrets',
)]
class EncryptTwoFactorCommand extends Command
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Encryption $encryption,
		#[Autowire( '%syncengine.security.encrypt_2fa%' )]
		private readonly bool $encryptSecrets,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addOption( 'decrypt', null, InputOption::VALUE_NONE, 'Decrypt the secrets instead.' );
	}

	protected function execute( InputInterface $input, OutputInterface $output ): int
	{
		$decrypt = (bool) $input->getOption( 'decrypt' );

		// New secrets follow the setting, converting the other way would leave a mix of both.
		if ( $decrypt === $this->encryptSecrets ) {
			$output->writeln( '<error>Set SYNCENGINE_ENCRYPT_2FA=' . ( $decrypt ? '0' : '1' ) . ' first.</error>' );
			return Command::INVALID;
		}

		try {
			// Check the key before changing anything.
			$this->encryption->decrypt( $this->encryption->encrypt( 'test' ) );
		} catch ( \Throwable $e ) {
			$output->writeln( '<error>' . $e->getMessage() . '</error>' );
			return Command::FAILURE;
		}

		$rows = $this->entityManager->createQuery(
			'SELECT t.id, t.secret FROM ' . TwoFactor::class . " t WHERE t.type = 'totp' ORDER BY t.id"
		)->getArrayResult();

		$changed = 0;
		$skipped = 0;
		$failed  = 0;

		foreach ( $rows as $row ) {
			if ( $decrypt !== $this->encryption->isEncrypted( $row['secret'] ) ) {
				$skipped++;
				continue;
			}

			try {
				$secret = $decrypt
					? $this->encryption->decrypt( $row['secret'] )
					: $this->encryption->encrypt( $row['secret'] );
			} catch ( \Throwable $e ) {
				$output->writeln( '<error>2FA method ' . $row['id'] . ': ' . $e->getMessage() . '</error>' );
				$failed++;
				continue;
			}

			// Only replace the secret that was read, it could be changed or removed in the meantime.
			$changed += $this->entityManager->createQuery(
				'UPDATE ' . TwoFactor::class . ' t SET t.secret = :new WHERE t.id = :id AND t.secret = :old'
			)->execute( [ 'new' => $secret, 'id' => $row['id'], 'old' => $row['secret'] ] );
		}

		$label = $decrypt ? 'decrypted' : 'encrypted';
		$output->writeln( "<info>Secrets {$label}: {$changed}, already {$label}: {$skipped}, failed: {$failed}</info>" );

		return $failed ? Command::FAILURE : Command::SUCCESS;
	}
}
