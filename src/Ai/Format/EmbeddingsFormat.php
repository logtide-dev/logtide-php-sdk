<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;

/** @internal the input of an embedding is not a conversation: it is never recorded */
final class EmbeddingsFormat extends Format
{
    public function operation(): string
    {
        return 'embeddings';
    }

    public function record(AiCall $call, array $data): void
    {
        $call->recordUsage(self::int($data['usage']['prompt_tokens'] ?? null));
        $call->recordResponse(self::string($data['model'] ?? null));
    }
}
