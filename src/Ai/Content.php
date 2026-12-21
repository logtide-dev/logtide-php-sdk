<?php

declare(strict_types=1);

namespace LogTide\Ai;

/**
 * Message content in the OpenTelemetry GenAI JSON shape, with files replaced by their type and
 * size and each attribute kept under a length limit. Nothing here runs unless capture is on.
 *
 * @internal
 */
final class Content
{
    public const MAX_LENGTH = 10240;

    public const CUT = '…[truncated]';

    private const MAX_DEPTH = 32;

    /** Types of the parts and blocks that stand for a file, an image or a link. */
    private const FILE_TYPES = [
        'blob', 'uri', 'url', 'file', 'image', 'audio', 'video', 'document', 'resource', 'resource_link',
        'image_url', 'input_image', 'input_file', 'input_audio', 'search_result',
    ];

    private function __construct()
    {
    }

    /** @return list<array{type: string, content: string}> */
    public static function text(mixed $content): array
    {
        return is_string($content) && $content !== '' ? [['type' => 'text', 'content' => $content]] : [];
    }

    /**
     * A file sent inline: its type and size, never its bytes.
     *
     * @return array<string, mixed>
     */
    public static function blob(string $modality, mixed $mimeType, mixed $data): array
    {
        $part = ['type' => 'blob', 'modality' => $modality];
        if (is_string($mimeType) && $mimeType !== '') {
            $part['mime_type'] = $mimeType;
        }
        if (is_string($data)) {
            $padding = str_ends_with($data, '==') ? 2 : (str_ends_with($data, '=') ? 1 : 0);
            $part['size'] = max(0, intdiv(strlen($data) * 3, 4) - $padding);
        }

        return $part;
    }

    /**
     * A `data:` URL becomes a blob; any other URL is left out, only its kind stays.
     *
     * @return array<string, mixed>
     */
    public static function link(string $modality, mixed $url): array
    {
        if (!is_string($url) || !str_starts_with($url, 'data:')) {
            return ['type' => 'uri', 'modality' => $modality];
        }
        $comma = (int) strpos($url, ',');
        $header = substr($url, 5, max(0, $comma - 5));
        $data = substr($url, $comma + 1);
        $mimeType = explode(';', $header)[0];
        if (str_ends_with($header, ';base64')) {
            return self::blob($modality, $mimeType, $data);
        }

        return ['type' => 'blob', 'modality' => $modality, 'mime_type' => $mimeType, 'size' => strlen($data)];
    }

    /** Tool arguments arrive as JSON text from some providers; store them as JSON. */
    public static function decode(mixed $value): mixed
    {
        if (!is_string($value) || $value === '' || ($value[0] !== '{' && $value[0] !== '[')) {
            return $value;
        }
        $decoded = json_decode($value);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * Messages as JSON: the oldest go first, then long strings are shortened.
     *
     * @param array<array-key, mixed> $messages
     */
    public static function messages(array $messages): string
    {
        $messages = array_values((array) self::scrub($messages));
        $json = self::encode($messages);
        if (strlen($json) <= self::MAX_LENGTH) {
            return $json;
        }

        $sizes = array_map(static fn (mixed $m): int => strlen(self::encode($m)) + 1, $messages);
        $total = array_sum($sizes) + 1;
        $dropped = 0;
        // room for the note that replaces the dropped messages
        while ($dropped < count($messages) - 1 && $total + 128 > self::MAX_LENGTH) {
            $total -= $sizes[$dropped++];
        }
        $kept = array_slice($messages, $dropped);
        if ($dropped > 0) {
            array_unshift($kept, ['role' => 'system', 'parts' => self::text("[{$dropped} earlier messages omitted]")]);
        }

        return self::shrink($kept, [['role' => 'user', 'parts' => self::text('[truncated]')]]);
    }

    /** @param array<array-key, mixed> $parts */
    public static function parts(array $parts): string
    {
        return self::shrink(array_values((array) self::scrub($parts)), self::text('[truncated]'));
    }

    /** Tool arguments or a tool result: text as it is, anything else as JSON. */
    public static function value(mixed $input): string
    {
        $value = self::scrub(self::decode($input));

        return is_string($value) ? self::clamp($value) : self::shrink($value, '[truncated]');
    }

    /** Shortens a string to the limit without splitting a UTF-8 character. */
    public static function clamp(string $value, int $max = self::MAX_LENGTH): string
    {
        if (strlen($value) <= $max) {
            return $value;
        }
        $cut = substr($value, 0, max(0, $max - strlen(self::CUT)));

        return (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut) . self::CUT;
    }

    /** Shortens the strings of `$value` until its JSON fits; the result is always valid JSON. */
    private static function shrink(mixed $value, mixed $fallback): string
    {
        $json = self::encode($value);
        for ($max = self::MAX_LENGTH >> 1; strlen($json) > self::MAX_LENGTH && $max >= 32; $max >>= 1) {
            $json = self::encode(self::clampAll($value, $max));
        }

        return strlen($json) <= self::MAX_LENGTH ? $json : self::encode($fallback);
    }

    private static function clampAll(mixed $value, int $max): mixed
    {
        if (is_string($value)) {
            return self::clamp($value, $max);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::clampAll($v, $max), $value);
        }
        if ($value instanceof \stdClass) {
            return (object) self::clampAll((array) $value, $max);
        }

        return $value;
    }

    private static function encode(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }

    /**
     * A resource embedded in an MCP tool result is a file, its text included.
     *
     * @param array<array-key, mixed> $resource
     * @return array<string, mixed>
     */
    private static function resource(array $resource): array
    {
        $mime = $resource['mimeType'] ?? $resource['mime_type'] ?? null;
        if (is_string($resource['blob'] ?? null)) {
            return self::blob('file', $mime, $resource['blob']);
        }
        if (!is_string($resource['text'] ?? null)) {
            return ['type' => 'uri', 'modality' => 'file'];
        }

        return ['type' => 'blob', 'modality' => 'file']
            + (is_string($mime) ? ['mime_type' => $mime] : [])
            + ['size' => strlen($resource['text'])];
    }

    /**
     * Content written by hand, or returned by a tool, may still carry file bytes or links to files
     * at any depth. Whatever is nested in a file part belongs to the file. A URL written inside
     * ordinary text stays.
     */
    private static function scrub(mixed $value, int $depth = 0, bool $insideFile = false): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return '[truncated]';
        }
        if (is_string($value)) {
            return str_starts_with($value, 'data:') && str_contains($value, ';base64,') ? self::link('file', $value) : $value;
        }
        if ($value instanceof \JsonSerializable) {
            // one value that cannot be read is dropped alone
            try {
                $value = $value->jsonSerialize();
            } catch (\Throwable) {
                return '[unreadable]';
            }

            return self::scrub($value, $depth + 1, $insideFile);
        }
        if (is_object($value)) {
            $properties = get_object_vars($value);
            // an empty object stays an object
            return $properties === [] ? new \stdClass() : self::scrub($properties, $depth + 1, $insideFile);
        }
        if (!is_array($value)) {
            return $value;
        }

        $type = is_string($value['type'] ?? null) ? $value['type'] : null;
        $mime = $value['mime_type'] ?? $value['media_type'] ?? $value['mimeType'] ?? $value['mediaType'] ?? null;
        $isFile = $insideFile || ($type !== null && in_array($type, self::FILE_TYPES, true)) || $mime !== null;
        if ($type === 'base64' || ($type === 'blob' && isset($value['content']))) {
            $modality = is_string($value['modality'] ?? null) ? $value['modality'] : 'file';

            return self::blob($modality, $mime, $value['data'] ?? $value['content'] ?? null);
        }

        if ($type === 'resource') {
            return self::resource(is_array($value['resource'] ?? null) || is_object($value['resource'] ?? null)
                ? (array) $value['resource']
                : $value);
        }

        $result = [];
        foreach ($value as $key => $item) {
            if (($key === 'b64_json' || $key === 'file_data' || ($isFile && ($key === 'data' || $key === 'blob'))) && is_string($item)) {
                $result['size'] = self::blob('file', null, $item)['size'] ?? 0;
                continue;
            }
            $isLink = $key === 'file_url' || $key === 'image_url'
                || ($isFile && in_array($key, ['url', 'uri', 'href', 'source'], true));
            if ($isLink && is_string($item)) {
                if (str_starts_with($item, 'data:')) {
                    $result[$key] = self::link('file', $item);
                }
                continue;
            }
            // {image_url: {url}} and {type: "url", url}
            if ($key === 'image_url' && (is_array($item) || is_object($item))) {
                $result[$key] = self::link('image', ((array) $item)['url'] ?? null);
                continue;
            }
            $result[$key] = self::scrub($item, $depth + 1, $isFile);
        }

        // an object emptied of its links is still an object
        return $result === [] && $value !== [] ? new \stdClass() : $result;
    }
}
