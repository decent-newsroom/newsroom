<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Event;
use App\Repository\EventRepository;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventRepositoryDiscussionTest extends KernelTestCase
{
    /** @dataProvider roots */
    public function testTraversalOnlyFollowsCommentsAndKeepsDirectInteractions(string $root, string $rootTag): void
    {
        self::bootKernel();
        $repository = self::getContainer()->get(EventRepository::class);
        $db = $repository->getConnection();
        if (!$db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Discussion traversal uses PostgreSQL JSONB indexes.');
        }
        $db->beginTransaction();
        try {
            $db->executeStatement('CREATE TEMPORARY TABLE event (
                id varchar PRIMARY KEY, kind int NOT NULL, pubkey varchar NOT NULL,
                content text NOT NULL, created_at bigint NOT NULL, tags jsonb NOT NULL, sig varchar NOT NULL
            ) ON COMMIT DROP');
            $db->executeStatement('CREATE INDEX ON event USING gin (tags jsonb_path_ops)');
            $rootReference = [[$rootTag, $root]];
            $events = [
                ['parent', 1111, [[$rootTag, $root, 'relay'], ['e', 'grandchild']]],
                ['legacy', 1, $rootReference],
                ['reaction', 7, $rootReference],
                ['root-zap', 9735, [[strtolower($rootTag), $root]]],
                ['child', 1111, [['e', 'parent', 'relay']]],
                ['grandchild', 1111, [['E', 'child']]],
                ['child-zap', 9735, [['e', 'child']]],
                ['duplicate', 1111, [[$rootTag, $root], ['e', 'parent']]],
                ['embedded-id', 1111, [['e', 'other-id', 'parent']]],
                ['unrelated', 9802, $rootReference],
                ['nested-reaction', 7, [['e', 'parent']]],
                ['reply-to-note', 1111, [['e', 'legacy']]],
                ['reply-to-zap', 1111, [['e', 'child-zap']]],
                ['wrong-tag', 9735, [['q', 'child']]],
            ];
            foreach ($events as $position => [$id, $kind, $tags]) {
                $db->insert('event', [
                    'id' => $id,
                    'kind' => $kind,
                    'pubkey' => str_repeat('a', 64),
                    'content' => '',
                    'sig' => str_repeat('0', 128),
                    'created_at' => $position + 1,
                    'tags' => json_encode($tags, JSON_THROW_ON_ERROR),
                ]);
            }

            $id = static fn (Event $event): string => $event->getId();
            self::assertSame(
                ['duplicate', 'child-zap', 'grandchild', 'child', 'root-zap', 'reaction', 'legacy', 'parent'],
                array_map($id, $repository->findCommentsByCoordinate($root)),
            );
            self::assertSame(['duplicate', 'child-zap'], array_map($id, $repository->findCommentsByCoordinate($root, 4, 2)));
            self::assertSame([], $repository->findCommentsByCoordinate('missing'));
        } finally {
            $db->rollBack();
        }
    }

    public static function roots(): iterable
    {
        yield 'highlight ID' => [str_repeat('f', 64), 'E'];
        yield 'article coordinate' => ['30023:'.str_repeat('b', 64).':example', 'A'];
    }
}
