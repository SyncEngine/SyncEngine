<?php

namespace SyncEngine\EventSubscriber;

use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Controller\FormController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Shows an error on the 2FA login form when the code can't be emailed.
 */
final class EmailTwoFactorErrorSubscriber implements EventSubscriberInterface
{
	public function __construct(
		#[Autowire( service: 'scheb_two_factor.form_controller' )]
		private readonly FormController $formController,
		private readonly LoggerInterface $logger,
	) {}

	public static function getSubscribedEvents(): array
	{
		return [
			ExceptionEvent::class => [ 'onMailError', 20 ],
		];
	}

	/**
	 * The code is sent after the form is rendered, so the form needs to be rendered again to show the error.
	 * The code isn't marked as sent, so reloading the form tries again.
	 */
	public function onMailError( ExceptionEvent $event ): void
	{
		$request   = $event->getRequest();
		$exception = $event->getThrowable();

		if ( ! $event->isMainRequest() || '2fa_login' !== $request->attributes->get( '_route' ) ) {
			return;
		}

		// An invalid sender address is a mime exception.
		if ( ! $exception instanceof MailerException && ! $exception instanceof MimeException ) {
			return;
		}

		$this->logger->error( 'Could not send 2FA code: ' . $exception->getMessage(), [ 'exception' => $exception ] );

		// Translated in the SchebTwoFactorBundle domain.
		$request->getSession()->set(
			SecurityRequestAttributes::AUTHENTICATION_ERROR,
			new CustomUserMessageAuthenticationException( 'email_failed' )
		);

		$event->allowCustomResponseCode();
		$event->setResponse( $this->formController->form( $request ) );
	}
}
