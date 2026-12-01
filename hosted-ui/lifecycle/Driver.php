<?php
declare(strict_types=1);
namespace Horus\Lifecycle;

interface Driver {
    /** SSH handshake only: never authenticate before host-key approval. */
    public function fingerprint(array $target): string;
    public function inspect(array $job,string $password): array;
    /** A durable, idempotent remote job; returning does not imply GUI activation. */
    public function execute(array $job,string $password,\Closure $checkpoint): array;
    public function activate(array $job,array $result): void;
}
