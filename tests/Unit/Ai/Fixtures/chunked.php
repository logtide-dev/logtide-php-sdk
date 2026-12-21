<?php

namespace GuzzleHttp\Handler;

/** Stands in for the class Guzzle 8.3 added. */
class ChunkedBodyStream implements \Psr\Http\Message\StreamInterface
{
    use \GuzzleHttp\Psr7\StreamDecoratorTrait;

    private \Psr\Http\Message\StreamInterface $stream;

    public function __construct()
    {
        $this->stream = \GuzzleHttp\Psr7\Utils::streamFor('');
    }

    public function getMetadata($key = null)
    {
        return $key === 'wrapper_type' ? 'http' : null;
    }
}
