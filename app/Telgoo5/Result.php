<?php

namespace App\Telgoo5;

/** One Telgoo5 answer: ok when msg_code is RESTAPI000; errors flattened into one readable message (as the dealer portal reads it). */
final class Result
{
    public function __construct(public int $status, public array $data, public ?string $localError = null)
    {
    }

    public static function failure(string $message): self
    {
        return new self(0, [], $message);
    }

    public function ok(): bool
    {
        return $this->localError === null && ($this->data['msg_code'] ?? null) === 'RESTAPI000';
    }

    /** No answer at all (no connection, timeout, server error): a state-changing call may or may not have been done. */
    public function noAnswer(): bool
    {
        return $this->localError !== null || $this->status === 0 || $this->status >= 500;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    public function message(): string
    {
        if ($this->localError !== null) {
            return $this->localError;
        }
        $errors = self::flatten($this->data['errors'] ?? []);
        if ($errors) {
            return implode(' ', array_unique($errors));
        }
        $msg = trim((string) ($this->data['msg'] ?? ''));

        return $msg !== '' ? $msg : ($this->status >= 400 ? "Telgoo5 answered HTTP {$this->status}." : 'No reason was given.');
    }

    /** @return list<string> */
    public static function flatten(mixed $v): array
    {
        if (is_scalar($v)) {
            return trim((string) $v) === '' ? [] : [trim((string) $v)];
        }
        $out = [];
        foreach ((array) $v as $x) {
            $out = array_merge($out, self::flatten($x));
        }

        return $out;
    }
}
