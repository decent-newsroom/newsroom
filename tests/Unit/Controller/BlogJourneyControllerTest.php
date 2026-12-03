<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Newsroom\BlogJourneyController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class BlogJourneyControllerTest extends TestCase
{
    public function testSetupMarksJourneyAndRedirectsWithoutStartingSync(): void
    {
        $controller = $this->getMockBuilder(BlogJourneyController::class)
            ->onlyMethods(['redirectToRoute', 'isGranted'])
            ->getMock();
        $controller->expects(self::never())->method('isGranted');
        $redirect = new RedirectResponse('/magazine/wizard/setup');
        $controller->expects(self::once())->method('redirectToRoute')
            ->with('mag_wizard_setup')->willReturn($redirect);

        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        self::assertSame($redirect, $controller->setup($request));
        self::assertTrue($session->get('blog_journey'));
    }
}
