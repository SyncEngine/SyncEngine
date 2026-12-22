<?php

namespace SyncEngine\Tests\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use SyncEngine\Entity\TwoFactor;
use SyncEngine\Entity\User;
use SyncEngine\Tests\Fixture\TestUser;
use SyncEngine\Tests\Fixture\TestUserTwoFactor;

class UserResetTwoFactorCommandTest extends KernelTestCase
{
	private function getCommandTester(): CommandTester
	{
		return new CommandTester( ( new Application( self::bootKernel() ) )->find( 'syncengine:user:reset-2fa' ) );
	}

	public function testResetRemovesAllMethods(): void
	{
		$tester = $this->getCommandTester();

		/** @var EntityManagerInterface $em */
		$em   = static::getContainer()->get( 'doctrine' )->getManager();
		$user = TestUser::getOrCreate( $em, static::getContainer()->get( 'security.password_hasher' ) );
		$user->setEmailAuthCode( '123456' );
		TestUserTwoFactor::enableTotpWithSecret( $em, $user, TestUserTwoFactor::generateTotpSecret() );
		$em->clear();

		$this->assertSame( Command::SUCCESS, $tester->execute( [ 'email' => TestUser::EMAIL ] ) );

		$em->clear();
		$user = $em->getRepository( User::class )->findOneBy( [ 'email' => TestUser::EMAIL ] );
		$this->assertFalse( $user->isTwoFactorEnabled() );
		$this->assertCount( 0, $em->getRepository( TwoFactor::class )->findBy( [ 'user' => $user ] ) );
	}

	public function testUnknownUser(): void
	{
		$tester = $this->getCommandTester();

		$this->assertSame( Command::INVALID, $tester->execute( [ 'email' => 'unknown@example.com' ] ) );
		$this->assertStringContainsString( 'User not found', $tester->getDisplay() );
	}
}
