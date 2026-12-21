<?php

declare(strict_types=1);

namespace LogTide\Ai;

use LogTide\Ai\Format\Format;
use LogTide\LogtideSdk;

/** @internal what the wrappers share */
final class Recording
{
    private function __construct()
    {
    }

    /**
     * Starts the span of a call made through a wrapped client, or returns null when there is
     * nothing to record with.
     *
     * @param array<string, mixed> $options the wrapper's
     * @param array<array-key, mixed> $body the request
     * @param array{conversation_id: ?string, parent: array<string, mixed>}|null $captured context of an earlier helper call
     */
    public static function begin(
        Format $format,
        string $provider,
        array $options,
        array $body,
        ?string $providerConversation,
        ?array $captured = null,
    ): ?AiCall {
        try {
            if (LogtideSdk::getCurrentHub()->getClient() === null) {
                return null;
            }
            // what the helper call captured wins; what it had none of comes from here and now
            $now = self::capture($options);
            $conversation = $captured['conversation_id'] ?? $now['conversation_id'];
            $parent = ($captured['parent'] ?? []) ?: $now['parent'];
            $capture = ($options['capture_content'] ?? false) === true;
            $option = $options['conversation_id'] ?? null;

            $info = [
                'operation' => $format->operation(),
                'provider' => $options['provider'] ?? $provider,
                'model' => $body['model'] ?? null,
                'conversation_id' => $conversation
                    ?? (is_string($option) && $option !== '' ? $option : null)
                    ?? $providerConversation,
                'capture_content' => $capture,
            ];
            if ($capture) {
                try {
                    $info += $format->input($body);
                } catch (\Throwable) {
                    // the call is still recorded, without its content
                }
            }
            $call = AiCall::start($info, $parent);

            return $call->isRecording() ? $call : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{conversation_id: ?string, parent: array<string, mixed>}
     */
    public static function capture(array $options): array
    {
        $scope = $options['scope'] ?? null;

        return [
            'conversation_id' => Context::conversationId(),
            'parent' => Context::parent($scope instanceof \LogTide\State\Scope ? $scope : null),
        ];
    }
}
