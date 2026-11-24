<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\ResponseEmitter;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class ResponseEmitterTest extends TestCase
{
    public function testEmitsStatusLineSingleAndMultiValueHeadersAndBody(): void
    {
        /** @var list<array{string, bool, int}> $headers */
        $headers = [];
        /** @var list<string> $chunks */
        $chunks = [];

        $emitter = new ResponseEmitter(
            headerEmitter: static function (string $header, bool $replace, int $statusCode) use (&$headers): void {
                $headers[] = [$header, $replace, $statusCode];
            },
            bodyWriter: static function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            headersSent: static fn(): bool => false,
            chunkSize: 5,
        );

        $response = (new Response(
            status: 201,
            headers: [
                'Content-Type' => 'application/json',
                'Vary' => ['Accept', 'Origin'],
                'Set-Cookie' => ['a=1; Path=/', 'b=2; Path=/'],
            ],
            body: 'Hello, PhrameCMS!',
            version: '1.1',
            reason: 'Created',
        ));

        // Advance cursor before emitting to prove seekable streams are rewound.
        $response->getBody()->read(6);

        $emitter->emit($response);

        self::assertSame([
            ['HTTP/1.1 201 Created', true, 201],
            ['Content-Type: application/json', true, 201],
            ['Vary: Accept', true, 201],
            ['Vary: Origin', false, 201],
            ['Set-Cookie: a=1; Path=/', true, 201],
            ['Set-Cookie: b=2; Path=/', false, 201],
        ], $headers);

        self::assertSame(['Hello', ', Phr', 'ameCM', 'S!'], $chunks);
        self::assertSame('Hello, PhrameCMS!', implode('', $chunks));
    }

    public function testEmitsStatusLineWithoutTrailingSpaceWhenReasonPhraseIsEmpty(): void
    {
        /** @var list<array{string, bool, int}> $headers */
        $headers = [];

        $emitter = new ResponseEmitter(
            headerEmitter: static function (string $header, bool $replace, int $statusCode) use (&$headers): void {
                $headers[] = [$header, $replace, $statusCode];
            },
            bodyWriter: static function (string $chunk): void {},
            headersSent: static fn(): bool => false,
        );

        $response = (new Response(status: 299, version: '2'))->withStatus(299, '');
        $emitter->emit($response);

        self::assertSame([['HTTP/2 299', true, 299]], $headers);
    }

    public function testEmitsNonSeekableStreamWithoutRewinding(): void
    {
        $output = '';
        $stream = new class ('streamed-payload') implements StreamInterface {
            private int $offset = 0;

            public function __construct(private readonly string $data) {}

            public function __toString(): string
            {
                return $this->data;
            }

            public function close(): void {}

            public function detach(): mixed
            {
                return null;
            }

            public function getSize(): int
            {
                return strlen($this->data);
            }

            public function tell(): int
            {
                return $this->offset;
            }

            public function eof(): bool
            {
                return $this->offset >= strlen($this->data);
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
                throw new RuntimeException('Non-seekable stream must not be seeked.');
            }

            public function rewind(): void
            {
                throw new RuntimeException('Non-seekable stream must not be rewound.');
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                throw new RuntimeException('Not writable.');
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(int $length): string
            {
                $slice = substr($this->data, $this->offset, $length);
                $this->offset += strlen($slice);

                return $slice;
            }

            public function getContents(): string
            {
                return $this->read(strlen($this->data) - $this->offset);
            }

            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? [] : null;
            }
        };

        $emitter = new ResponseEmitter(
            headerEmitter: static function (string $header, bool $replace, int $statusCode): void {},
            bodyWriter: static function (string $chunk) use (&$output): void {
                $output .= $chunk;
            },
            headersSent: static fn(): bool => false,
            chunkSize: 6,
        );

        $emitter->emit(new Response(status: 200, body: $stream));

        self::assertSame('streamed-payload', $output);
    }

    public function testSkipsBodyFor204AndHandlesEmpty202Body(): void
    {
        /** @var list<array{string, bool, int}> $headers */
        $headers = [];
        /** @var list<string> $chunks */
        $chunks = [];

        $emitter = new ResponseEmitter(
            headerEmitter: static function (string $header, bool $replace, int $statusCode) use (&$headers): void {
                $headers[] = [$header, $replace, $statusCode];
            },
            bodyWriter: static function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            },
            headersSent: static fn(): bool => false,
        );

        $emitter->emit(new Response(status: 204, body: 'must-not-be-emitted'));
        self::assertSame([['HTTP/1.1 204 No Content', true, 204]], $headers);
        self::assertSame([], $chunks);

        $headers = [];
        $emitter->emit(new Response(status: 304, body: 'must-not-be-emitted'));
        self::assertSame([['HTTP/1.1 304 Not Modified', true, 304]], $headers);
        self::assertSame([], $chunks);

        $headers = [];
        $emitter->emit(new Response(status: 202, body: Stream::create('')));
        self::assertSame([['HTTP/1.1 202 Accepted', true, 202]], $headers);
        self::assertSame([], $chunks);
    }

    public function testDoesNotEmitHeadersWhenHeadersAlreadySent(): void
    {
        /** @var list<array{string, bool, int}> $headers */
        $headers = [];
        $output = '';

        $emitter = new ResponseEmitter(
            headerEmitter: static function (string $header, bool $replace, int $statusCode) use (&$headers): void {
                $headers[] = [$header, $replace, $statusCode];
            },
            bodyWriter: static function (string $chunk) use (&$output): void {
                $output .= $chunk;
            },
            headersSent: static fn(): bool => true,
        );

        $emitter->emit(new Response(status: 200, headers: ['X-Test' => '1'], body: 'still-emitted'));

        self::assertSame([], $headers);
        self::assertSame('still-emitted', $output);
    }

    public function testRejectsNonPositiveChunkSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ResponseEmitter(chunkSize: 0);
    }
}
