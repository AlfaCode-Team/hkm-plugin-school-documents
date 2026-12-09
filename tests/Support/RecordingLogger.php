<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;

/**
 * Keeps every line the module logs, so a test can read the message AND the
 * context and prove the context carries no content.
 *
 * `LoggerPort` has nine methods. All nine funnel into {@see record()}, so an
 * assertion on `$lines` sees every severity.
 */
final class RecordingLogger implements LoggerPort
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $lines = [];

    public function emergency(string|\Stringable $message, array $context = []): void { $this->record('emergency', $message, $context); }
    public function alert(string|\Stringable $message, array $context = []): void { $this->record('alert', $message, $context); }
    public function critical(string|\Stringable $message, array $context = []): void { $this->record('critical', $message, $context); }
    public function error(string|\Stringable $message, array $context = []): void { $this->record('error', $message, $context); }
    public function warning(string|\Stringable $message, array $context = []): void { $this->record('warning', $message, $context); }
    public function notice(string|\Stringable $message, array $context = []): void { $this->record('notice', $message, $context); }
    public function info(string|\Stringable $message, array $context = []): void { $this->record('info', $message, $context); }
    public function debug(string|\Stringable $message, array $context = []): void { $this->record('debug', $message, $context); }

    public function log(string $level, string|\Stringable $message, array $context = []): void
    {
        $this->record($level, $message, $context);
    }

    /** @param array<string, mixed> $context */
    private function record(string $level, string|\Stringable $message, array $context): void
    {
        $this->lines[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
