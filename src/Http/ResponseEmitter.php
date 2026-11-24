<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

/**
 * Emits a PSR-7 ResponseInterface to the active SAPI (or injectable test doubles).
 */
final readonly class ResponseEmitter
{
    public const int DEFAULT_CHUNK_SIZE = 8192;

    /** @var Closure(string, bool, int): void */
    private Closure $headerEmitter;

    /** @var Closure(string): void */
    private Closure $bodyWriter;

    /** @var Closure(): bool */
    private Closure $headersSent;

    /**
     * @param (callable(string, bool, int): void)|null $headerEmitter
     * @param (callable(string): void)|null $bodyWriter
     * @param (callable(): bool)|null $headersSent
     */
    public function __construct(
        ?callable $headerEmitter = null,
        ?callable $bodyWriter = null,
        ?callable $headersSent = null,
        private int $chunkSize = self::DEFAULT_CHUNK_SIZE,
    ) {
        if ($this->chunkSize < 1) {
            throw new InvalidArgumentException(sprintf(
                'ResponseEmitter chunk size must be at least 1, got %d.',
                $this->chunkSize,
            ));
        }

        $this->headerEmitter = $headerEmitter !== null
            ? Closure::fromCallable($headerEmitter)
            : static function (string $header, bool $replace, int $statusCode): void {
                header($header, $replace, $statusCode);
            };

        $this->bodyWriter = $bodyWriter !== null
            ? Closure::fromCallable($bodyWriter)
            : static function (string $chunk): void {
                echo $chunk;
            };

        $this->headersSent = $headersSent !== null
            ? Closure::fromCallable($headersSent)
            : static fn(): bool => headers_sent();
    }

    public function emit(ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();

        if (!($this->headersSent)()) {
            $this->emitStatusLine($response, $statusCode);
            $this->emitHeaders($response, $statusCode);
        }

        if ($statusCode === 204 || $statusCode === 304) {
            return;
        }

        $this->emitBody($response);
    }

    private function emitStatusLine(ResponseInterface $response, int $statusCode): void
    {
        $reasonPhrase = $response->getReasonPhrase();
        $statusLine = sprintf(
            'HTTP/%s %d%s',
            $response->getProtocolVersion(),
            $statusCode,
            $reasonPhrase !== '' ? ' ' . $reasonPhrase : '',
        );

        ($this->headerEmitter)($statusLine, true, $statusCode);
    }

    private function emitHeaders(ResponseInterface $response, int $statusCode): void
    {
        foreach ($response->getHeaders() as $name => $values) {
            $first = true;
            foreach ($values as $value) {
                ($this->headerEmitter)(
                    sprintf('%s: %s', $name, $value),
                    $first,
                    $statusCode,
                );
                $first = false;
            }
        }
    }

    private function emitBody(ResponseInterface $response): void
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if (!$body->isReadable()) {
            return;
        }

        while (!$body->eof()) {
            $chunk = $body->read($this->chunkSize);
            if ($chunk === '') {
                break;
            }

            ($this->bodyWriter)($chunk);
        }
    }
}
