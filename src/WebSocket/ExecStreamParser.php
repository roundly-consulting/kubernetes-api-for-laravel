<?php

declare(strict_types=1);

namespace RoundlyConsulting\KubernetesApi\WebSocket;

use RoundlyConsulting\KubernetesApi\DataTransferObjects\ExecResult;
use RoundlyConsulting\KubernetesApi\Exceptions\WebSocketException;

/**
 * Demultiplexes the Kubernetes `v4.channel.k8s.io` exec stream. Each message
 * is prefixed with a single channel byte: 0 = stdin, 1 = stdout, 2 = stderr,
 * 3 = error/status. The error channel carries a JSON `Status` object from
 * which the command's exit code is read.
 */
final class ExecStreamParser
{
    public const CHANNEL_STDOUT = 1;

    public const CHANNEL_STDERR = 2;

    public const CHANNEL_ERROR = 3;

    /**
     * The most output one exec session may collect (stdout, stderr and the status
     * together): 256 MiB, so a chatty command or a hostile apiserver can't exhaust memory.
     */
    public const MAX_OUTPUT_BYTES = 256 * 1024 * 1024;

    private string $stdout = '';

    private string $stderr = '';

    private string $error = '';

    private bool $statusReceived = false;

    public function __construct(public readonly int $limit = self::MAX_OUTPUT_BYTES) {}

    /**
     * Feed one demultiplexed message (channel byte + payload) into the parser.
     *
     * @throws WebSocketException when the output would grow past the limit
     */
    public function feed(string $message): void
    {
        if ($message === '') {
            return;
        }

        $channel = ord($message[0]);
        $payload = substr($message, 1);

        if (in_array($channel, [self::CHANNEL_STDOUT, self::CHANNEL_STDERR, self::CHANNEL_ERROR], true)
            && $this->collected() + strlen($payload) > $this->limit) {
            throw WebSocketException::outputTooLarge($this->limit);
        }

        match ($channel) {
            self::CHANNEL_STDOUT => $this->stdout .= $payload,
            self::CHANNEL_STDERR => $this->stderr .= $payload,
            self::CHANNEL_ERROR => $this->status($payload),
            default => null,
        };
    }

    /**
     * Bytes collected so far, on every channel together.
     */
    public function collected(): int
    {
        return strlen($this->stdout) + strlen($this->stderr) + strlen($this->error);
    }

    private function status(string $payload): void
    {
        $this->statusReceived = true;
        $this->error .= $payload;
    }

    public function result(): ExecResult
    {
        return new ExecResult(
            stdout: $this->stdout,
            stderr: $this->stderr,
            exitCode: $this->exitCode(),
        );
    }

    /**
     * Resolve the command exit code from the error-channel status. `Success` maps
     * to 0; a non-zero exit code is read from the `ExitCode` cause in the status
     * details; any other failure is 1. With `v4.channel.k8s.io` the apiserver always
     * ends a finished command with a status, so none at all means the stream ended
     * early (dropped connection, idle timeout) and the exit code is unknown: null.
     */
    public function exitCode(): ?int
    {
        if (! $this->statusReceived) {
            return null;
        }

        if (trim($this->error) === '') {
            return 0;
        }

        /** @var array<string, mixed> $status */
        $status = (array) json_decode($this->error, true);

        if (($status['status'] ?? null) === 'Success') {
            return 0;
        }

        $details = $status['details'] ?? [];
        $causes = is_array($details) ? ($details['causes'] ?? []) : [];

        if (is_array($causes)) {
            foreach ($causes as $cause) {
                if (is_array($cause) && ($cause['reason'] ?? null) === 'ExitCode') {
                    return (int) ($cause['message'] ?? 1);
                }
            }
        }

        return 1;
    }
}
