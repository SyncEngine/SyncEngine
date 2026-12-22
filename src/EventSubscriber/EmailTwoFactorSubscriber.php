<?php

namespace SyncEngine\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\EmailCodeEvents;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorCodeEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use SyncEngine\Entity\User;

final class EmailTwoFactorSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {}

	public static function getSubscribedEvents(): array
	{
		return [
			EmailCodeEvents::VALID => 'onValidCode',
		];
	}

	/**
	 * Email codes are single use, clear the code once it's used to log in.
	 */
	public function onValidCode( TwoFactorCodeEvent $event ): void
	{
		$user = $event->getUser();

		if ( ! $user instanceof User ) {
			return;
		}

		$user->unsetEmailAuthCode();
		$this->entityManager->flush();
	}
}
