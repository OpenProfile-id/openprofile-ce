<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use CBOR\ByteStringObject as Bytes;
use CBOR\MapObject as Map;
use CBOR\NegativeIntegerObject as Negative;
use CBOR\TextStringObject as Text;
use CBOR\UnsignedIntegerObject as Unsigned;
use ParagonIE\ConstantTime\Base64UrlSafe;

/** Ephemeral, local ES256 authenticator for testing the actual WebAuthn validators. */
final class PasskeyAuthenticator
{
    private readonly \OpenSSLAsymmetricKey $key;
    private readonly string $id;
    private string $handle;

    public function __construct()
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->id = random_bytes(32);
    }

    /** @param array<string, mixed> $options */
    public function register(array $options): string
    {
        $this->handle = $options['user']['id'];
        $point = openssl_pkey_get_details($this->key)['ec'];
        $public = Map::create()
            ->add(Unsigned::create(1), Unsigned::create(2))
            ->add(Unsigned::create(3), Negative::create(-7))
            ->add(Negative::create(-1), Unsigned::create(1))
            ->add(Negative::create(-2), Bytes::create(str_pad($point['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(Negative::create(-3), Bytes::create(str_pad($point['y'], 32, "\0", STR_PAD_LEFT)));
        $data = hash('sha256', $options['rp']['id'], true).pack('CN', 0x45, 0)
            .str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$public;
        $attestation = Map::create()
            ->add(Text::create('fmt'), Text::create('none'))
            ->add(Text::create('attStmt'), Map::create())
            ->add(Text::create('authData'), Bytes::create($data));
        $client = $this->clientData('webauthn.create', $options['challenge'], 'https://profiles.example');
        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
            'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation),
        ]);
    }

    /** @param array<string, mixed> $options */
    public function assertion(array $options, string $origin = 'https://profiles.example', int $flags = 5, int $counter = 1, ?string $handle = null): string
    {
        $data = hash('sha256', $options['rpId'], true).pack('CN', $flags, $counter);
        $client = $this->clientData('webauthn.get', $options['challenge'], $origin);
        openssl_sign($data.hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($data),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => $handle ?? $this->handle,
        ]);
    }

    private function clientData(string $type, string $challenge, string $origin): string
    {
        return json_encode(compact('type', 'challenge', 'origin'), JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $response */
    private function credential(array $response): string
    {
        $id = Base64UrlSafe::encodeUnpadded($this->id);
        return json_encode(['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response], JSON_THROW_ON_ERROR);
    }
}
