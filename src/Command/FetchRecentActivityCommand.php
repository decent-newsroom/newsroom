<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\KindsEnum;
use App\Exception\BannedAuthorEvent;
use App\Repository\EventRepository;
use App\Service\GenericEventProjector;
use App\Service\Nostr\NostrRequestExecutor;
use App\Service\Nostr\RelayQueryRequest;
use App\Service\Nostr\RelaySetFactory;
use App\Service\Reader\HomeActivity;
use DecentNewsroom\NostrKernelBundle\Exception\InvalidNostrEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:fetch-recent-activity',
    description: 'Refresh recent highlights and long-form article comments from the configured content relays.',
)]
final class FetchRecentActivityCommand extends Command
{
    private const LIMIT_PER_KIND = 50;

    public function __construct(
        private readonly RelaySetFactory $relays,
        private readonly NostrRequestExecutor $executor,
        private readonly EventRepository $events,
        private readonly GenericEventProjector $projector,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = time();
        $window = ['since' => $now - HomeActivity::MAX_AGE, 'until' => $now, 'limit' => self::LIMIT_PER_KIND];
        $request = new RelayQueryRequest($this->relays->getDefault(), [
            ['kinds' => [KindsEnum::COMMENTS->value], '#K' => [(string) KindsEnum::LONGFORM->value]] + $window,
            ['kinds' => [KindsEnum::HIGHLIGHTS->value]] + $window,
        ]);
        $request->setTimeout(5)->setDirectBudget(10);

        $candidates = [];
        $completed = false;
        foreach ($this->executor->execute($request, gatewayTimeout: 10) as $result) {
            $completed = $completed || $result->eose;
            if ($result->error !== null) {
                $io->warning(sprintf('%s: %s', $result->relayUrl, $result->error));
            }
            foreach (array_slice($result->events, 0, 2 * self::LIMIT_PER_KIND) as $event) {
                $raw = $event->toArray();
                if (!HomeActivity::isRecent($raw['created_at'], $now)
                    || !HomeActivity::isPublicExcerpt($raw['content'], $raw['tags'])) {
                    continue;
                }
                $supported = match ($raw['kind']) {
                    KindsEnum::COMMENTS->value => HomeActivity::articleRoot($raw['tags']) !== null,
                    KindsEnum::HIGHLIGHTS->value => array_intersect(['a', 'A', 'e'], array_column($raw['tags'], 0)) !== [],
                    default => false,
                };
                if ($supported) {
                    $candidates[$raw['id']][] = [$raw, $result->relayUrl];
                }
            }
        }

        if (!$completed && !$candidates) {
            $io->error('No relay completed the recent activity query.');
            return Command::FAILURE;
        }

        $known = $this->events->findExistingIds(array_keys($candidates));
        $pending = array_diff_key($candidates, $known);
        $errors = 0;
        foreach ($pending as $id => $copies) {
            foreach ($copies as [$raw, $relay]) {
                try {
                    // The shared projector verifies signatures and applies author and deletion gates.
                    $this->projector->projectEventFromNostrEvent((object) $raw, $relay);
                } catch (InvalidNostrEvent) {
                    // A bad signature from one relay must not discard a valid copy from another.
                    continue;
                } catch (BannedAuthorEvent) {
                    break;
                } catch (\Throwable $error) {
                    ++$errors;
                    $this->logger->error('Recent activity projection failed', ['event_id' => $id, 'exception' => $error]);
                }
                break;
            }
        }

        // A tombstone can return an unpersisted stub from the projector.
        $stored = $this->events->findExistingIds(array_keys($pending));
        $io->text(sprintf('Unique candidates: %d. Already stored: %d. Newly available: %d. Errors: %d.',
            count($candidates), count($known), count($stored), $errors));

        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
