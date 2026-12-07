<?php

use Plugin\ServerManager\Services\Failure;
use Plugin\ServerManager\Services\Profiles;
use Plugin\ServerManager\Transport\Remote;

final class TestAuth
{
    public ?object $current = null;

    public function guard(string $name): self
    {
        if ($name !== 'sanctum') {
            throw new LogicException('Unexpected auth guard');
        }

        return $this;
    }

    public function user(): ?object
    {
        return $this->current;
    }
}

final class FakeRemote implements Remote
{
    public array $calls = [];
    public bool $trust = true;
    public bool $listening = true;
    public string $address = '203.0.113.42';
    public array $info = [];
    public ?Closure $started = null;
    public array $profiles = [];
    public ?Closure $profileHook = null;
    private string $profileHash = '';
    private ?string $savedHash = null;
    public ?string $processHash = null;
    private ?string $savedProcessHash = null;

    public function connect(array $connection, string $fingerprint): void
    {
        $this->calls[] = 'verify';
        if (! $this->trust) {
            throw new Failure('Synthetic host key changed', 409, 'HOST_KEY_CHANGED');
        }
        $this->calls[] = isset($connection['private_key']) ? 'key-auth' : 'password-auth';
    }

    public function logs(string $owner): string
    {
        return '';
    }

    public function observed(): ?string
    {
        return null;
    }

    public function publicAddress(bool $prepareDependencies = false): string
    {
        $this->calls[] = $prepareDependencies ? 'prepare-address' : 'address';

        return $this->address;
    }

    public function verifyListeners(string $owner, array $listeners): array
    {
        return array_map(fn ($l) => $l + ['listening' => $this->listening], $listeners);
    }

    public function inspect(string $owner, bool $sampleLoad = false): array
    {
        return $this->info;
    }

    public function acquire(string $owner, string $nonce): void
    {
        $this->calls[] = 'acquire';
    }

    public function upload(string $owner, string $nonce, array $artifact): void
    {
        $this->calls[] = ['upload', $artifact['version']];
    }

    public function apply(string $owner, string $nonce, array $profile, int $machineId, string $token, string $panel, bool $restart): array
    {
        $this->calls[] = 'apply';
        $this->profiles[] = $profile;
        $this->profileHash = hash('sha256', json_encode($profile));
        $this->processHash = Profiles::processHash($profile + Profiles::defaults());
        if ($this->started) {
            ($this->started)($machineId);
        }

        return ['running' => '1', 'profile_revision' => $this->profileHash];
    }

    public function profileAction(string $owner, string $nonce, string $operation, string $action): array
    {
        $this->calls[] = 'profile_'.$action;
        if ($this->profileHook) {
            ($this->profileHook)($action);
        }
        $this->profileHash = $this->profileHash ?: hash('sha256', 'original');
        $this->processHash ??= Profiles::processHash(Profiles::defaults());
        if ($action === 'prepare') {
            $this->savedHash ??= $this->profileHash;
            $this->savedProcessHash ??= $this->processHash;
        } elseif ($action === 'restore') {
            $this->profileHash = $this->savedHash ?? throw new Failure('Missing fixture backup');
            $this->processHash = $this->savedProcessHash;
        } elseif ($action === 'commit') {
            $this->savedHash = null;
            $this->savedProcessHash = null;
        }
        return ['config_hash' => $this->profileHash, 'config_revision' => $this->profileHash, 'original_hash' => $this->savedHash,
            'process_hash' => $this->processHash, 'original_process_hash' => $this->savedProcessHash, 'running' => '1'];
    }

    public array $rollbackResult = ['rolled_back' => '1', 'running' => '1'];

    public function rollback(string $owner, string $nonce): array
    {
        $this->calls[] = 'rollback';

        return $this->rollbackResult;
    }

    public function commit(string $owner, string $nonce): void
    {
        $this->calls[] = 'commit';
    }

    public function remove(string $owner, string $nonce): void
    {
        $this->calls[] = 'remove';
    }

    public function release(string $owner, string $nonce): void
    {
        $this->calls[] = 'release';
    }

    public function disconnect(): void
    {
        $this->calls[] = 'disconnect';
    }
}
