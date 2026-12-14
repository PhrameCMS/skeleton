<?php

declare(strict_types=1);

namespace App\Command;

use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Output\CliOutputInterface;

/**
 * Shared CLI error responder emitting `--json` error envelopes consistent with `CliApplication`.
 */
final class CliErrorResponder
{
    public static function fail(
        CliOutputInterface $output,
        ExitCode $exitCode,
        string $code,
        string $message,
        string $type = 'cli_error',
    ): ExitCode {
        if ($output->isJsonMode()) {
            $output->json([
                'ok' => false,
                'exit_code' => $exitCode->value,
                'error' => [
                    'code' => $code,
                    'type' => $type,
                    'message' => $message,
                ],
            ]);
        } else {
            $output->error(sprintf('Error [%d]: %s', $exitCode->value, $message));
        }

        return $exitCode;
    }
}
