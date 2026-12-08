<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Enum\RolesEnum;
use App\Enum\KindsEnum;
use App\Entity\Article;
use App\Repository\ArticleRepository;
use App\Service\Essayist\EssayistFeedService;
use App\Util\CommonMark\Converter;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EssayistArticleController extends AbstractController
{
    #[Route('/essayist/read/{eventId}', name: 'app_essayist_read', requirements: ['eventId' => '[0-9a-f]{64}'], methods: ['GET'])]
    public function read(string $eventId, EssayistFeedService $feed, ArticleRepository $articles, Converter $converter, LoggerInterface $logger): Response
    {
        $viewer = $this->getUser();
        if (!$viewer instanceof User) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'login_required']);
        }
        if (!in_array(RolesEnum::ESSAYIST_MEMBER->value, $viewer->getRoles(), true)
            && !in_array('ROLE_ADMIN', $viewer->getRoles(), true)) {
            return $this->redirectToRoute('app_static_essayist', ['join_status' => 'access_denied']);
        }

        try {
            $data = $feed->article($viewer, $eventId);
            if ($data === null) {
                throw $this->createNotFoundException();
            }
            try {
                $local = $articles->findOneBy([
                    'slug' => $data['article']->slug,
                    'pubkey' => $data['article']->pubkey,
                    'kind' => KindsEnum::LONGFORM,
                ], ['createdAt' => 'DESC']);
                if ($local instanceof Article && $local->getEventId() === $eventId) {
                    $response = $this->redirectToRoute('author-article-slug', [
                        'npub' => $data['article']->npub,
                        'slug' => $data['article']->slug,
                    ]);
                    $response->headers->set('Cache-Control', 'private, no-store');
                    $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
                    return $response;
                }
            } catch (\Throwable $e) {
                $logger->warning('Essayist local article lookup failed; rendering relay revision', ['error' => $e->getMessage()]);
            }
            $data['content'] = $converter->withLocalRendering(
                fn (): string => $converter->convertToHTML($data['content'], 'markdown', 30023, $data['tags'], false),
            );
            $response = $this->render('essayist/article.html.twig', $data);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $logger->warning('Essayist article unavailable', ['error' => $e->getMessage()]);
            $response = $this->render('essayist/article_unavailable.html.twig', [], new Response(status: Response::HTTP_SERVICE_UNAVAILABLE));
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        return $response;
    }
}
