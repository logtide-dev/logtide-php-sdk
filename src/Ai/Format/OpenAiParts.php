<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\Content;

/** @internal message parts of the chat completions and responses APIs */
final class OpenAiParts
{
    private function __construct()
    {
    }

    /** @return list<mixed> */
    public static function of(mixed $content): array
    {
        if (is_string($content)) {
            return Content::text($content);
        }
        $parts = [];
        foreach (is_array($content) ? $content : [] as $block) {
            if (is_array($block)) {
                array_push($parts, ...self::block($block));
            }
        }

        return $parts;
    }

    /** @return array<string, mixed> */
    public static function toolCall(mixed $id, mixed $name, mixed $arguments): array
    {
        return ['type' => 'tool_call', 'id' => $id, 'name' => $name, 'arguments' => Content::decode($arguments)];
    }

    /** @return array<string, mixed> */
    public static function toolResponse(mixed $id, mixed $response): array
    {
        return [
            'type' => 'tool_call_response',
            'id' => $id,
            'response' => is_array($response) ? self::of($response) : Content::decode($response),
        ];
    }

    /**
     * @param array<array-key, mixed> $block
     * @return list<mixed>
     */
    private static function block(array $block): array
    {
        $type = is_string($block['type'] ?? null) ? $block['type'] : 'unknown';
        switch ($type) {
            case 'text':
            case 'input_text':
            case 'output_text':
                return Content::text($block['text'] ?? null);
            case 'refusal':
                return Content::text($block['refusal'] ?? null);
            case 'image_url':
                return [Content::link('image', $block['image_url']['url'] ?? null)];
            case 'input_image':
                return isset($block['image_url'])
                    ? [Content::link('image', $block['image_url'])]
                    : [['type' => 'file', 'modality' => 'image']];
            case 'input_audio':
                $format = $block['input_audio']['format'] ?? null;

                return [Content::blob(
                    'audio',
                    is_string($format) ? "audio/{$format}" : null,
                    $block['input_audio']['data'] ?? null,
                )];
            case 'file':
            case 'input_file':
                $data = $block['file']['file_data'] ?? $block['file_data'] ?? null;
                if (is_string($data)) {
                    return [str_starts_with($data, 'data:') ? Content::link('file', $data) : Content::blob('file', null, $data)];
                }

                return [['type' => isset($block['file_url']) ? 'uri' : 'file', 'modality' => 'file']];
            default:
                return [['type' => $type]];
        }
    }
}
