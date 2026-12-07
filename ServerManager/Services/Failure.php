<?php

namespace Plugin\ServerManager\Services;

final class Failure extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $status = 422,
        public readonly string $kind = 'error',
        public readonly string $detail = '',
        public readonly array $fields = [],
    ) {
        parent::__construct($reason);
    }

    public static function operationCode(\Throwable $error): string
    {
        if (!$error instanceof self) {
            return 'OPERATION_FAILED';
        }
        return match ($error->kind) {
            'hostkey' => 'HOST_KEY_CHANGED',
            'ssh' => 'SSH_UNAVAILABLE',
            'auth' => 'SSH_AUTH_FAILED',
            'privilege' => 'SSH_PRIVILEGE_REQUIRED',
            default => preg_match('/^[A-Z][A-Z0-9_]{1,47}$/D', $error->kind) ? $error->kind : 'OPERATION_FAILED',
        };
    }
}
