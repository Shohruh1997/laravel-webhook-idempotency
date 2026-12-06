<?php

declare(strict_types=1);

namespace Ecomdev\LaravelWebhookIdempotency\Tests;

use Ecomdev\LaravelWebhookIdempotency\Clock\LaravelClock;
use Ecomdev\LaravelWebhookIdempotency\Http\KeyResolver;
use Ecomdev\LaravelWebhookIdempotency\Http\SerializedResponse;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use RuntimeException;

final class EnsureIdempotentWebhookTest extends TestCase
{
    public function testFirstCallExecutesAndSecondCallReplaysWithoutInvokingController(): void
    {
        $runs = 0;

        Route::post('/webhooks/payme', static function () use (&$runs) {
            $runs++;

            return response()->json([
                'result' => ['state' => 2, 'run' => $runs],
            ], 201);
        })->middleware('webhook.idempotent:payme');

        $first = $this->postJson('/webhooks/payme', ['event' => 'paid'], [
            'X-Webhook-Id' => 'evt_1001',
        ]);

        $first->assertStatus(201);
        $first->assertHeader('Content-Type', 'application/json');
        $first->assertHeaderMissing('X-Webhook-Idempotency-Replay');
        $first->assertExactJson(['result' => ['state' => 2, 'run' => 1]]);
        self::assertSame(1, $runs);

        $second = $this->postJson('/webhooks/payme', ['event' => 'paid'], [
            'X-Webhook-Id' => 'evt_1001',
        ]);

        $second->assertStatus(201);
        $second->assertHeader('Content-Type', 'application/json');
        $second->assertHeader('X-Webhook-Idempotency-Replay', 'true');
        $second->assertExactJson(['result' => ['state' => 2, 'run' => 1]]);
        self::assertSame(1, $runs);

        // Fallback to Idempotency-Key header for a distinct event.
        $third = $this->postJson('/webhooks/payme', ['event' => 'paid'], [
            'Idempotency-Key' => 'evt_1002',
        ]);
        $third->assertStatus(201);
        $third->assertExactJson(['result' => ['state' => 2, 'run' => 2]]);
        self::assertSame(2, $runs);
    }

    public function testConcurrentInProgressReturns409Conflict(): void
    {
        Carbon::setTestNow('2026-09-12 10:00:00');

        /** @var ReceiptStore $store */
        $store = $this->app->make(ReceiptStore::class);
        $store->claim(new RequestKey('payme', 'evt_busy'), (new LaravelClock())->now());

        $runs = 0;
        Route::post('/webhooks/busy', static function () use (&$runs) {
            $runs++;

            return response()->json(['ok' => true]);
        })->middleware('webhook.idempotent:payme');

        $response = $this->postJson('/webhooks/busy', [], [
            'X-Webhook-Id' => 'evt_busy',
        ]);

        $response->assertStatus(409);
        $response->assertJson(['message' => 'Webhook request is already in progress.']);
        self::assertSame(0, $runs);
    }

    public function testMissingAndOversizedKeysReturn400BadRequest(): void
    {
        $runs = 0;
        Route::post('/webhooks/missing', static function () use (&$runs) {
            $runs++;

            return response()->json(['ok' => true]);
        })->middleware('webhook.idempotent:payme');

        $missing = $this->postJson('/webhooks/missing', ['payload' => 'no-header']);
        $missing->assertStatus(400);
        $missing->assertJson(['message' => 'Missing webhook idempotency key.']);

        $tooLong = $this->postJson('/webhooks/missing', [], [
            'X-Webhook-Id' => str_repeat('a', RequestKey::MAX_LENGTH + 1),
        ]);
        $tooLong->assertStatus(400);
        self::assertSame(0, $runs);
    }

    public function testServerErrorResponseFailsReceiptAndAllowsRetry(): void
    {
        $attempt = 0;

        Route::post('/webhooks/flaky', static function () use (&$attempt) {
            $attempt++;

            if ($attempt === 1) {
                return response()->json(['error' => 'upstream unavailable'], 503);
            }

            return response()->json(['ok' => true, 'attempt' => $attempt], 200);
        })->middleware('webhook.idempotent:uzum');

        $first = $this->postJson('/webhooks/flaky', [], [
            'X-Webhook-Id' => 'evt_flaky_1',
        ]);

        $first->assertStatus(503);
        $first->assertExactJson(['error' => 'upstream unavailable']);

        /** @var ReceiptStore $store */
        $store = $this->app->make(ReceiptStore::class);
        $receipt = $store->find(new RequestKey('uzum', 'evt_flaky_1'));
        self::assertSame(ReceiptStatus::Failed, $receipt?->status);

        $retry = $this->postJson('/webhooks/flaky', [], [
            'X-Webhook-Id' => 'evt_flaky_1',
        ]);

        $retry->assertStatus(200);
        $retry->assertHeaderMissing('X-Webhook-Idempotency-Replay');
        $retry->assertExactJson(['ok' => true, 'attempt' => 2]);

        $replay = $this->postJson('/webhooks/flaky', [], [
            'X-Webhook-Id' => 'evt_flaky_1',
        ]);

        $replay->assertStatus(200);
        $replay->assertHeader('X-Webhook-Idempotency-Replay', 'true');
        $replay->assertExactJson(['ok' => true, 'attempt' => 2]);
        self::assertSame(2, $attempt);
    }

    public function testUncaughtExceptionInControllerMarksReceiptFailedAndAllowsRetry(): void
    {
        $attempt = 0;

        Route::post('/webhooks/throws', static function () use (&$attempt) {
            $attempt++;
            if ($attempt === 1) {
                throw new RuntimeException('boom');
            }

            return response()->json(['recovered' => true], 200);
        })->middleware('webhook.idempotent:uzum');

        $first = $this->postJson('/webhooks/throws', [], [
            'X-Webhook-Id' => 'evt_throws_1',
        ]);
        $first->assertStatus(500);

        /** @var ReceiptStore $store */
        $store = $this->app->make(ReceiptStore::class);
        self::assertSame(ReceiptStatus::Failed, $store->find(new RequestKey('uzum', 'evt_throws_1'))?->status);

        $retry = $this->postJson('/webhooks/throws', [], [
            'X-Webhook-Id' => 'evt_throws_1',
        ]);
        $retry->assertStatus(200);
        $retry->assertExactJson(['recovered' => true]);
    }

    public function testPayloadDotPathAndCustomHeaderExtraction(): void
    {
        $stripeRuns = 0;
        Route::post('/webhooks/stripe', static function () use (&$stripeRuns) {
            $stripeRuns++;

            return response()->json(['handled' => $stripeRuns]);
        })->middleware('webhook.idempotent:stripe,payload:data.id');

        $this->postJson('/webhooks/stripe', ['data' => ['id' => 'evt_stripe_99']])
            ->assertStatus(200)
            ->assertExactJson(['handled' => 1]);

        $this->postJson('/webhooks/stripe', ['data' => ['id' => 'evt_stripe_99']])
            ->assertStatus(200)
            ->assertHeader('X-Webhook-Idempotency-Replay', 'true')
            ->assertExactJson(['handled' => 1]);

        self::assertSame(1, $stripeRuns);

        $clickRuns = 0;
        Route::post('/webhooks/click', static function () use (&$clickRuns) {
            $clickRuns++;

            return response('OK', 200, ['Content-Type' => 'text/plain']);
        })->middleware('webhook.idempotent:click,X-Click-Trans-Id');

        $this->post('/webhooks/click', [], ['X-Click-Trans-Id' => 'click_77'])
            ->assertStatus(200)
            ->assertSee('OK');

        $this->post('/webhooks/click', [], ['X-Click-Trans-Id' => 'click_77'])
            ->assertStatus(200)
            ->assertHeader('X-Webhook-Idempotency-Replay', 'true')
            ->assertSee('OK');

        self::assertSame(1, $clickRuns);
    }

    public function testCustomProviderResolver(): void
    {
        /** @var KeyResolver $resolver */
        $resolver = $this->app->make(KeyResolver::class);
        $resolver->forProvider('payme', static function (Request $request): ?string {
            $id = $request->input('params.id');

            return is_string($id) || is_int($id) ? (string) $id : null;
        });

        $runs = 0;
        Route::post('/webhooks/payme-rpc', static function () use (&$runs) {
            $runs++;

            return response()->json(['result' => ['runs' => $runs]]);
        })->middleware('webhook.idempotent:payme');

        $this->postJson('/webhooks/payme-rpc', ['method' => 'PerformTransaction', 'params' => ['id' => 987654]])
            ->assertStatus(200)
            ->assertExactJson(['result' => ['runs' => 1]]);

        $this->postJson('/webhooks/payme-rpc', ['method' => 'PerformTransaction', 'params' => ['id' => 987654]])
            ->assertStatus(200)
            ->assertHeader('X-Webhook-Idempotency-Replay', 'true')
            ->assertExactJson(['result' => ['runs' => 1]]);

        self::assertSame(1, $runs);
    }

    public function testSerializedResponseDecodesPlainStringsGracefully(): void
    {
        $plain = SerializedResponse::decode('OK');
        self::assertSame(200, $plain->status);
        self::assertSame([], $plain->headers);
        self::assertSame('OK', $plain->body);

        $jsonPlain = SerializedResponse::decode('{"ok":true}');
        self::assertSame(200, $jsonPlain->status);
        self::assertSame('{"ok":true}', $jsonPlain->body);
    }

    public function testDeterministic4xxAndEmpty204ResponsesAreCachedAndReplayed(): void
    {
        $runs = 0;

        Route::post('/webhooks/unprocessable', static function () use (&$runs) {
            $runs++;

            return response()->json(['error' => 'unknown order'], 422);
        })->middleware('webhook.idempotent:payme');

        $this->postJson('/webhooks/unprocessable', [], ['X-Webhook-Id' => 'evt_422'])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'unknown order']);

        $this->postJson('/webhooks/unprocessable', [], ['X-Webhook-Id' => 'evt_422'])
            ->assertStatus(422)
            ->assertHeader('X-Webhook-Idempotency-Replay', 'true')
            ->assertExactJson(['error' => 'unknown order']);

        self::assertSame(1, $runs);

        $emptyRuns = 0;
        Route::post('/webhooks/empty', static function () use (&$emptyRuns) {
            $emptyRuns++;

            return response()->noContent();
        })->middleware('webhook.idempotent:payme');

        $this->post('/webhooks/empty', [], ['X-Webhook-Id' => 'evt_204'])->assertStatus(204);
        $this->post('/webhooks/empty', [], ['X-Webhook-Id' => 'evt_204'])
            ->assertStatus(204)
            ->assertHeader('X-Webhook-Idempotency-Replay', 'true');

        self::assertSame(1, $emptyRuns);
    }

    public function testCustomStoredHeadersAreReplayedVerbatim(): void
    {
        $this->app['config']->set('webhook-idempotency.middleware.stored_headers', ['Content-Type', 'X-Trace-Id']);
        $this->app->forgetInstance(\Ecomdev\LaravelWebhookIdempotency\Http\Middleware\EnsureIdempotentWebhook::class);

        Route::post('/webhooks/traced', static function () {
            return response('ok', 200, [
                'Content-Type' => 'text/plain',
                'X-Trace-Id' => 'trace-99',
                'X-Ephemeral' => 'not-stored',
            ]);
        })->middleware('webhook.idempotent:payme');

        $first = $this->post('/webhooks/traced', [], ['X-Webhook-Id' => 'evt_trace']);
        $first->assertHeader('X-Trace-Id', 'trace-99');
        $first->assertHeader('X-Ephemeral', 'not-stored');

        $replay = $this->post('/webhooks/traced', [], ['X-Webhook-Id' => 'evt_trace']);
        $replay->assertHeader('X-Webhook-Idempotency-Replay', 'true');
        $replay->assertHeader('X-Trace-Id', 'trace-99');
        $replay->assertHeaderMissing('X-Ephemeral');
    }
}
