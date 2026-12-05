<?php

declare(strict_types=1);

namespace RoundlyConsulting\KubernetesApi\Exceptions;

use RuntimeException;

class WebSocketException extends RuntimeException
{
    /**
     * An exec session's output (stdout, stderr and the status together) grew past the limit.
     */
    public static function outputTooLarge(int $limit): self
    {
        return new self("The exec output exceeded {$limit} bytes.");
    }
}
