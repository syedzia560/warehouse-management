<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;

class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function secret(): string
    {
        return self::encode(random_bytes(20));
    }

    public static function encode(string $bytes): string
    {
        $bits = '';
        foreach (unpack('C*', $bytes) as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }
        $result = '';
        foreach (str_split($bits, 5) as $chunk) {
            $result .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $result;
    }

    private static function decode(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $char) {
            $index = strpos(self::ALPHABET, $char);
            if ($index === false) {
                throw new \InvalidArgumentException('Invalid TOTP secret.');
            }$bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }
        $result = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $result .= chr(bindec($byte));
            }
        }

        return $result;
    }

    public static function code(string $secret, int $counter, int $digits = 6): string
    {
        $bytes = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
        $hash = hash_hmac('sha1', $bytes, self::decode($secret), true);
        $offset = ord($hash[19]) & 15;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function counter(string $secret, string $code, ?int $last = null): ?int
    {
        if (! preg_match('/^[0-9]{6}$/', $code)) {
            return null;
        }
        $current = intdiv(now()->timestamp, 30);
        foreach ([$current, $current - 1, $current + 1] as $counter) {
            if ($counter > ($last ?? -1) && hash_equals(self::code($secret, $counter), $code)) {
                return $counter;
            }
        }

        return null;
    }

    // Caller holds a row lock on this user. Counters and recovery codes are consumed atomically.
    public static function consume(User $user, string $code): void
    {
        $counter = self::counter($user->mfa_secret, $code, $user->mfa_last_counter);
        if ($counter !== null) {
            $user->mfa_last_counter = $counter;
            $user->save();

            return;
        }
        $hashes = $user->mfa_recovery_hashes ?? [];
        $hash = hash('sha256', $code);
        foreach ($hashes as $i => $candidate) {
            if (hash_equals($candidate, $hash)) {
                unset($hashes[$i]);
                $user->mfa_recovery_hashes = array_values($hashes);
                $user->save();

                return;
            }
        }
        throw ValidationException::withMessages(['code' => 'The verification or recovery code is invalid, expired, or already used.']);
    }

    public static function recoveryCodes(): array
    {
        return array_map(fn () => bin2hex(random_bytes(10)), range(1, 10));
    }
}
