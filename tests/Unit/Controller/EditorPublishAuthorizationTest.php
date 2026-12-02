<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Editor\EditorController;
use App\Entity\User;
use App\Service\Publishing\EditorArticleAuthorizer;
use Doctrine\ORM\EntityManagerInterface;
use Innis\Nostr\Core\Domain\ValueObject\Identity\PublicKey;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

final class EditorPublishAuthorizationTest extends TestCase
{
    public function testAnonymousAndForeignEventsAreRejectedBeforePersistence(): void
    {
        $user = new User();
        $user->setNpub(PublicKey::fromHex(str_repeat('a', 64))->toBech32());

        foreach ([null, $user] as $actor) {
            $controller = new class($actor) extends EditorController {
                public function __construct(private ?UserInterface $actor) {}
                protected function getUser(): ?UserInterface { return $this->actor; }
            };
            $em = $this->createMock(EntityManagerInterface::class);
            $em->expects(self::never())->method('persist');
            $em->expects(self::never())->method('flush');
            $request = Request::create('/api/article/publish', 'POST', content: json_encode([
                'event' => ['kind' => 30023, 'pubkey' => str_repeat('b', 64)],
            ], JSON_THROW_ON_ERROR));
            $arguments = [];
            foreach ((new \ReflectionMethod(EditorController::class, 'publishNostrEvent'))->getParameters() as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
                if ($name === Request::class) {
                    $arguments[] = $request;
                } elseif ($name === EntityManagerInterface::class) {
                    $arguments[] = $em;
                } elseif ($name === EditorArticleAuthorizer::class) {
                    $arguments[] = new EditorArticleAuthorizer();
                } elseif ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                } else {
                    $class = new \ReflectionClass($name);
                    $arguments[] = $class->isInterface()
                        ? $this->createMock($name)
                        : $class->newInstanceWithoutConstructor();
                }
            }

            $response = $controller->publishNostrEvent(...$arguments);
            self::assertSame($actor === null ? 401 : 403, $response->getStatusCode());
        }
    }
}
