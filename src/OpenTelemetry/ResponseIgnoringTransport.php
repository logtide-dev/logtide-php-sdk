<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;

/**
 * LogTide answers a protobuf export with a JSON body (`{"partialSuccess": ...}`). The OpenTelemetry
 * exporter would try to read it as protobuf and log "Export failure" for a batch that was accepted,
 * so the body is dropped; HTTP errors still fail the export as usual.
 *
 * @implements TransportInterface<'application/x-protobuf'>
 * @internal
 */
final class ResponseIgnoringTransport implements TransportInterface
{
    /** @param TransportInterface<'application/x-protobuf'> $inner */
    public function __construct(
        private readonly TransportInterface $inner,
    ) {
    }

    public function contentType(): string
    {
        return $this->inner->contentType();
    }

    /** @return FutureInterface<string|null> */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        return $this->inner->send($payload, $cancellation)->map(static fn (?string $body): ?string => null);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }
}
