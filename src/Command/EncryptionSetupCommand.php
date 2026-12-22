<?php

namespace SyncEngine\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use SyncEngine\Service\Encryption;

/**
 * @return void
 */
#[AsCommand(
	name: 'syncengine:encryption:setup',
	description: 'Create the encryption key if there is none',
)]
class EncryptionSetupCommand extends Command
{
	public function __construct( private readonly Encryption $encryption ) {
		parent::__construct();
	}

	protected function execute( InputInterface $input, OutputInterface $output ): int
	{
		try {
			$created = $this->encryption->setup();
		} catch ( \Throwable $e ) {
			$output->writeln( '<error>' . $e->getMessage() . '</error>' );
			return Command::FAILURE;
		}

		if ( ! $created ) {
			$output->writeln( '<info>Encryption key already exists.</info>' );
			return Command::SUCCESS;
		}

		$output->writeln( '<info>Encryption key created.</info>' );
		$output->writeln( '<comment>Back up the config/secrets directory together with the database. Encrypted data cannot be recovered without it.</comment>' );

		return Command::SUCCESS;
	}
}
