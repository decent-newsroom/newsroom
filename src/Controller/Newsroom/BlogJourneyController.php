<?php

declare(strict_types=1);

namespace App\Controller\Newsroom;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Blog Journey Controller
 *
 * Provides the marketing landing page and entry point for the magazine wizard.
 * Redirects to the magazine wizard, which handles the full flow.
 */
#[Route('/blog', name: 'blog_journey_')]
class BlogJourneyController extends AbstractController
{
    private const SESSION_JOURNEY_FLAG = 'blog_journey';

    /**
     * Landing page — marketing page that sells the idea.
     */
    #[Route('/start', name: 'landing')]
    public function landing(): Response
    {
        return $this->render('blog-journey/landing.html.twig');
    }

    /**
     * Entry point to the magazine wizard.
     */
    #[Route('/setup', name: 'setup')]
    public function setup(Request $request): Response
    {
        // Mark session so the magazine wizard knows the user came from the blog journey
        $request->getSession()->set(self::SESSION_JOURNEY_FLAG, true);

        return $this->redirectToRoute('mag_wizard_setup');
    }
}
