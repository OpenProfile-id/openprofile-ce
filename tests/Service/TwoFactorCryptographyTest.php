<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\Totp;
use App\Service\TwoFactorSecrets;
use PHPUnit\Framework\TestCase;

final class TwoFactorCryptographyTest extends TestCase
{
    public function testRfc6238Sha1VectorsReducedToSixDigits(): void
    {
        $totp = new Totp();
        $secret = $totp->encode('12345678901234567890');
        self::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        foreach ([59=>'287082',1111111109=>'081804',1111111111=>'050471',1234567890=>'005924',2000000000=>'279037',20000000000=>'353130'] as $timestamp=>$expected) {
            self::assertSame($expected, $totp->code($secret, intdiv($timestamp, 30)));
        }
        self::assertSame(1, $totp->match($secret, '287082', null, 59));
        self::assertNull($totp->match($secret, '287082', 1, 59));
        self::assertSame(1, $totp->match($secret, '287082', null, 60));
        self::assertNull($totp->match($secret, '287082', null, 120));
        self::assertNull($totp->match($secret, 'not-a-code', null, 59));
    }
    public function testSecretEncryptionAndRecoveryHashing(): void
    {
        $secrets = new TwoFactorSecrets('unit-test-secret');
        $secret = (new Totp())->generateSecret();
        $cipher = $secrets->encrypt(42, $secret);
        self::assertStringNotContainsString($secret, $cipher);
        self::assertNotSame($cipher, $secrets->encrypt(42, $secret));
        self::assertSame($secret, $secrets->decrypt(42, $cipher));
        $recovery = $secrets->recoveryCodes(42);
        self::assertCount(10, array_unique($recovery['codes']));
        self::assertCount(10, array_unique($recovery['hashes']));
        foreach ($recovery['codes'] as $i=>$code) {
            self::assertSame($recovery['hashes'][$i], $secrets->recoveryHash(42, strtolower(str_replace('-', '', $code))));
            self::assertNotSame($recovery['hashes'][$i], $secrets->recoveryHash(43, $code));
        }
        $this->expectException(\RuntimeException::class);
        $secrets->decrypt(43, $cipher);
    }
    public function testTamperedCiphertextFailsClosed(): void
    {
        $secrets = new TwoFactorSecrets('unit-test-secret');
        $cipher = $secrets->encrypt(42, (new Totp())->generateSecret());
        $raw = base64_decode(substr($cipher, 3));
        $raw[40] = chr(ord($raw[40]) ^ 1);
        $this->expectException(\RuntimeException::class);
        $secrets->decrypt(42, 'v1:'.base64_encode($raw));
    }
}
