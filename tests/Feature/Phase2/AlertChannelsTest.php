<?php

declare(strict_types=1);

use Bliptrace\Core\Contracts\Notifier;
use Bliptrace\Core\Notifications\Channels\PagerDutyChannel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::fake();
});

function alertPayload(array $target, array $issue = ['uuid' => 'i-1', 'type' => 'RuntimeException', 'level' => 'fatal', 'environment' => 'production']): array
{
    return ['event' => 'regression', 'message' => '[Bliptrace] Regression: RuntimeException', 'target' => $target, 'issue' => $issue];
}

it('posts to a Discord webhook without allowing mentions', function (): void {
    app(Notifier::class)->notify('discord', alertPayload(['webhook' => 'https://discord.com/api/webhooks/1/abc']));

    Http::assertSent(fn (Request $request) => $request->url() === 'https://discord.com/api/webhooks/1/abc'
        && $request['content'] === '[Bliptrace] Regression: RuntimeException'
        && $request['allowed_mentions'] === ['parse' => []]);
});

it('truncates a Discord message to 2000 characters', function (): void {
    $payload = alertPayload(['webhook' => 'https://discord.com/api/webhooks/1/abc']);
    $payload['message'] = str_repeat('x', 2500);

    app(Notifier::class)->notify('discord', $payload);

    Http::assertSent(fn (Request $request) => mb_strlen($request['content']) === 2000);
});

it('posts an Adaptive Card to a Teams workflow', function (): void {
    app(Notifier::class)->notify('teams', alertPayload(['webhook' => 'https://prod.westus.logic.azure.com/workflows/x']));

    Http::assertSent(function (Request $request): bool {
        $card = $request['attachments'][0]['content'] ?? [];

        return $request['type'] === 'message'
            && $request['attachments'][0]['contentType'] === 'application/vnd.microsoft.card.adaptive'
            && $card['body'][1]['text'] === '[Bliptrace] Regression: RuntimeException'
            && $card['body'][2]['facts'] === [['title' => 'Level', 'value' => 'fatal'], ['title' => 'Environment', 'value' => 'production']];
    });
});

it('triggers a PagerDuty event deduplicated per issue', function (): void {
    app(Notifier::class)->notify('pagerduty', alertPayload(['routing_key' => 'R0UT1NGK3Y']));

    Http::assertSent(fn (Request $request) => $request->url() === PagerDutyChannel::ENDPOINT
        && $request['routing_key'] === 'R0UT1NGK3Y'
        && $request['event_action'] === 'trigger'
        && $request['dedup_key'] === 'bliptrace-issue-i-1'
        && $request['payload']['severity'] === 'critical'
        && $request['payload']['source'] === 'bliptrace'
        && $request['payload']['class'] === 'regression');
});

it('maps levels onto PagerDuty severities', function (?string $level, string $severity): void {
    expect(PagerDutyChannel::severity($level))->toBe($severity);
})->with([['fatal', 'critical'], ['error', 'error'], ['warning', 'warning'], ['info', 'info'], ['debug', 'info'], [null, 'info']]);

it('sends nothing when a channel has no usable target', function (string $channel): void {
    app(Notifier::class)->notify($channel, alertPayload([]));

    Http::assertNothingSent();
})->with(['discord', 'teams', 'pagerduty']);
