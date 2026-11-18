<?php

declare(strict_types=1);

namespace Capell\UrlManager\Tests\Feature;

/**
 * The forked second request: whether it was still blocked behind the first
 * connection, and what it reported once it finished.
 */
final readonly class NotFoundCapacityRaceProcess
{
    public function __construct(private int $pid, private string $file) {}

    /** Still running after a full second: blocked on the first connection's locks. */
    public function waitedForFirst(): bool
    {
        usleep(1_000_000);

        return pcntl_waitpid($this->pid, $status, WNOHANG) === 0 && (string) file_get_contents($this->file) === '';
    }

    public function result(): string
    {
        pcntl_waitpid($this->pid, $status);
        $result = (string) file_get_contents($this->file);
        @unlink($this->file);

        return $result;
    }
}
