<?php

namespace SyncEngine\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

class ErrorPageTest extends KernelTestCase
{
	/**
	 * Custom error templates are only used when debug is disabled, so render the template directly.
	 */
	public function testCustom404TemplateRendersWithLinkToIndex(): void
	{
		$container = static::getContainer();
		$container->get( 'request_stack' )->push( Request::create( '/this-page-does-not-exist' ) );

		$html = $container->get( 'twig' )->render( '@Twig/Exception/error404.html.twig', [
			'status_code' => 404,
			'status_text' => 'Not Found',
		] );

		$this->assertStringContainsString( '<a class="btn btn-primary" href="/">', $html );
	}
}
