<?php

namespace SyncEngine\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use SyncEngine\Repository\UserRepository;

/**
 * @return void
 */
#[AsCommand(
	name: 'syncengine:user:reset-2fa',
	description: 'Disable two-factor authentication for a user and remove all methods',
)]
class UserResetTwoFactorCommand extends Command
{
	public function __construct( private readonly UserRepository $userRepository ) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->addArgument( 'email', InputArgument::REQUIRED, 'The user email.' );
	}

	protected function execute( InputInterface $input, OutputInterface $output ): int
	{
		$email = $input->getArgument( 'email' );
		$user  = $this->userRepository->findOneBy( [ 'email' => $email ] );

		if ( ! $user ) {
			$output->writeln( '<error>User not found</error>: <info>' . $email . '</info>' );
			return Command::INVALID;
		}

		foreach ( $user->getTwoFactorMethods()->toArray() as $method ) {
			$user->removeTwoFactorMethod( $method );
		}

		$user->setTwoFactorEnabled( false );
		$this->userRepository->save( $user, true );

		$output->writeln( '<comment>Two-factor authentication reset</comment>: <info>' . $email . '</info>' );

		return Command::SUCCESS;
	}
}
