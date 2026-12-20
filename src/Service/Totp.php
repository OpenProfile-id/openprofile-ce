<?php

declare(strict_types=1);

namespace App\Service;

/** RFC 4226/6238: 160-bit keys, SHA-1, six digits, 30-second steps. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string { return $this->encode(random_bytes(20)); }

    public function encode(string $bytes): string
    {
        $buffer = 0; $bits = 0; $encoded = '';
        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte); $bits += 8;
            while ($bits >= 5) { $bits -= 5; $encoded .= self::ALPHABET[($buffer >> $bits) & 31]; }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) $encoded .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        return $encoded;
    }

    private function decode(#[\SensitiveParameter] string $secret): string
    {
        if (!preg_match('/\A[A-Z2-7]{32}\z/D', $secret)) throw new \InvalidArgumentException('Invalid TOTP key.');
        $buffer = 0; $bits = 0; $decoded = '';
        foreach (str_split($secret) as $character) {
            $buffer = ($buffer << 5) | strpos(self::ALPHABET, $character); $bits += 5;
            if ($bits >= 8) { $bits -= 8; $decoded .= chr(($buffer >> $bits) & 255); }
            $buffer &= (1 << $bits) - 1;
        }
        return $decoded;
    }

    public function code(#[\SensitiveParameter] string $secret, int $step): string
    {
        if ($step < 0) throw new \InvalidArgumentException('Invalid time step.');
        $mac = hash_hmac('sha1', pack('N2', intdiv($step, 4294967296), $step % 4294967296), $this->decode($secret), true);
        $offset = ord($mac[19]) & 15;
        $number = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
        return str_pad((string) ($number % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function match(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?int $lastStep = null, ?int $timestamp = null): ?int
    {
        if (!preg_match('/\A[0-9]{6}\z/D', $code)) return null;
        $step = intdiv($timestamp ?? time(), 30);
        // Check the current step first, then the narrow clock-skew window.
        foreach ([$step, $step - 1, $step + 1] as $candidate) {
            if ($candidate >= 0 && ($lastStep === null || $candidate > $lastStep) && hash_equals($this->code($secret, $candidate), $code)) return $candidate;
        }
        return null;
    }
}
