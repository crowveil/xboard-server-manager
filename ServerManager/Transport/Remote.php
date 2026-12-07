<?php

namespace Plugin\ServerManager\Transport;

interface Remote
{
    public function connect(array $connection, string $fingerprint): void;
    public function logs(string $owner): string;
    public function observed(): ?string;
    public function publicAddress(bool $prepareDependencies = false): string;
    /**
     * @param list<array{transport: string, guest_port: int}> $listeners
     * @return list<array{transport: string, guest_port: int, listening: bool}> Results in the same order as the input.
     */
    public function verifyListeners(string $owner, array $listeners): array;
    public function inspect(string $owner, bool $sampleLoad = false): array;
    public function acquire(string $owner, string $nonce): void;
    public function upload(string $owner, string $nonce, array $artifact): void;
    public function apply(
        string $owner,
        string $nonce,
        array $profile,
        int $machineId,
        string $token,
        string $panel,
        bool $restart,
    ): array;
    public function rollback(string $owner, string $nonce): array;
    public function commit(string $owner, string $nonce): void;
    public function profileAction(string $owner, string $nonce, string $operation, string $action): array;
    public function remove(string $owner, string $nonce): void;
    public function release(string $owner, string $nonce): void;
    public function disconnect(): void;
}
