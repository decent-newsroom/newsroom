<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller;

use App\Controller\Editor\EditorController;
use App\Service\Nostr\RelayPublishResult;
use PHPUnit\Framework\TestCase;

final class EditorRelayResultTest extends TestCase
{
    public function testTransportSuccessIsNotReportedAsRelayConfirmation(): void
    {
        $method = new \ReflectionMethod(EditorController::class, 'transformRelayResults');
        $results = $method->invoke(new EditorController(), [
            'wss://array.example' => ['ok' => true],
            'wss://typed.example' => new RelayPublishResult(true),
            'wss://object.example' => (object) ['type' => 'OK', 'isSuccess' => true],
            'wss://rejected.example' => ['ok' => false, 'message' => 'rejected'],
            'wss://auth.example' => (object) ['type' => 'AUTH'],
        ]);
        foreach (array_slice($results, 0, 3) as $result) {
            self::assertFalse($result['success']);
            self::assertSame('unknown', $result['type']);
        }
        self::assertFalse($results[3]['success']);
        self::assertSame('rejected', $results[3]['message']);
        self::assertSame('auth', $results[4]['type']);
    }
}
