<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\CliErrorResponder;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Output\CliOutputInterface;
use PHPUnit\Framework\TestCase;

final class CliErrorResponderTest extends TestCase
{
    public function testFailEmitsSnakeCaseJsonEnvelopeInJsonMode(): void
    {
        $output = $this->createSpyOutput(jsonMode: true);

        $returned = CliErrorResponder::fail(
            output: $output,
            exitCode: ExitCode::ValidationError,
            code: 'validation_error',
            message: 'Invalid option value.',
        );

        self::assertSame(ExitCode::ValidationError, $returned);
        self::assertSame([], $output->errors);
        self::assertCount(1, $output->jsonPayloads);

        $payload = $output->jsonPayloads[0];
        self::assertSame([
            'ok' => false,
            'exit_code' => ExitCode::ValidationError->value,
            'error' => [
                'code' => 'validation_error',
                'type' => 'cli_error',
                'message' => 'Invalid option value.',
            ],
        ], $payload);
        self::assertArrayNotHasKey('exitCode', $payload);
    }

    public function testFailSupportsCustomErrorTypeInJsonMode(): void
    {
        $output = $this->createSpyOutput(jsonMode: true);

        $returned = CliErrorResponder::fail(
            output: $output,
            exitCode: ExitCode::NotFound,
            code: 'not_found',
            message: 'User "ghost" was not found.',
            type: 'user_not_found',
        );

        self::assertSame(ExitCode::NotFound, $returned);
        self::assertCount(1, $output->jsonPayloads);
        self::assertSame([
            'ok' => false,
            'exit_code' => 4,
            'error' => [
                'code' => 'not_found',
                'type' => 'user_not_found',
                'message' => 'User "ghost" was not found.',
            ],
        ], $output->jsonPayloads[0]);
    }

    public function testFailWritesFormattedErrorLineInTextMode(): void
    {
        $output = $this->createSpyOutput(jsonMode: false);

        $returned = CliErrorResponder::fail(
            output: $output,
            exitCode: ExitCode::NotFound,
            code: 'not_found',
            message: 'Resource missing.',
        );

        self::assertSame(ExitCode::NotFound, $returned);
        self::assertSame([], $output->jsonPayloads);
        self::assertSame(['Error [4]: Resource missing.'], $output->errors);
    }

    /**
     * @return CliOutputInterface&object{jsonPayloads: list<array<string, mixed>>, errors: list<string>}
     */
    private function createSpyOutput(bool $jsonMode): CliOutputInterface
    {
        return new class ($jsonMode) implements CliOutputInterface {
            /** @var list<array<string, mixed>> */
            public array $jsonPayloads = [];

            /** @var list<string> */
            public array $errors = [];

            public function __construct(
                private readonly bool $jsonMode,
            ) {}

            public function write(string $text): void {}

            public function writeln(string $text = ''): void {}

            public function error(string $text): void
            {
                $this->errors[] = $text;
            }

            /**
             * @param array<string, mixed> $data
             */
            public function json(array $data): void
            {
                $this->jsonPayloads[] = $data;
            }

            /**
             * @param list<string> $headers
             * @param list<list<string>> $rows
             */
            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return $this->jsonMode;
            }
        };
    }
}
