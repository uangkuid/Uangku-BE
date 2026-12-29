<?php

namespace Tests\Concerns;

use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A software authenticator holding one passkey: it makes real attestations and signatures, so
 * tests run the whole verification. The public properties change what it claims.
 */
class FakePasskey
{
    public string $origin = 'https://app.orata.id';

    public string $rpId = 'orata.id';

    public bool $userVerified = true;

    public int $counter = 0;

    public string $id;

    private OpenSSLAsymmetricKey $key;

    private ?string $userHandle = null;

    public function __construct()
    {
        $this->id = random_bytes(32);
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function create(array $options): array
    {
        $this->userHandle = Base64UrlSafe::decodeNoPadding($options['user']['id']);
        $ec = openssl_pkey_get_details($this->key)['ec'];

        $publicKey = MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)),
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))),
        ]);

        $authData = $this->authData(0x40).str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$publicKey;
        $attestation = MapObject::create([
            MapItem::create(TextStringObject::create('fmt'), TextStringObject::create('none')),
            MapItem::create(TextStringObject::create('attStmt'), MapObject::create()),
            MapItem::create(TextStringObject::create('authData'), ByteStringObject::create($authData)),
        ]);

        return $this->credential([
            'clientDataJSON' => $this->encode($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => $this->encode((string) $attestation),
            'transports' => ['internal', 'hybrid'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function get(array $options): array
    {
        $authData = $this->authData();
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => $this->encode($clientData),
            'authenticatorData' => $this->encode($authData),
            'signature' => $this->encode($signature),
            'userHandle' => $this->encode((string) $this->userHandle),
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        return [
            'id' => $this->encode($this->id),
            'rawId' => $this->encode($this->id),
            'type' => 'public-key',
            'response' => $response,
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => ['prf' => ['enabled' => true]],
        ];
    }

    private function authData(int $flags = 0): string
    {
        $flags |= 0x01 | ($this->userVerified ? 0x04 : 0);

        return hash('sha256', $this->rpId, true).chr($flags).pack('N', $this->counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
    }

    private function encode(string $bytes): string
    {
        return Base64UrlSafe::encodeUnpadded($bytes);
    }
}
