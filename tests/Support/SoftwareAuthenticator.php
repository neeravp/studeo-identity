<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapItem;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RuntimeException;

final class SoftwareAuthenticator
{
    private OpenSSLAsymmetricKey $privateKey;

    private int $assertionCounter = 0;

    private ?string $credentialId = null;

    private ?string $userHandle = null;

    public function __construct()
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);

        if ($key === false) {
            throw new RuntimeException('Failed to generate EC private key.');
        }

        $this->privateKey = $key;
    }

    public function credentialId(): string
    {
        if ($this->credentialId === null) {
            throw new RuntimeException('Credential ID has not been generated yet.');
        }

        return Base64UrlSafe::encodeUnpadded($this->credentialId);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function register(array $options, bool $reuseCredentialId = false): array
    {
        $challenge = (string) ($options['challenge'] ?? '');
        $rpId = (string) ($options['rp']['id'] ?? 'localhost');
        $rawUserId = isset($options['user']['id']) && is_string($options['user']['id'])
            ? Base64UrlSafe::decodeNoPadding($options['user']['id'])
            : '';

        $this->userHandle = $rawUserId;
        if (! $reuseCredentialId || $this->credentialId === null) {
            $this->credentialId = random_bytes(32);
        }

        $clientDataJson = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $coseKey = $this->buildCoseKey();

        $rpHash = hash('sha256', $rpId, true);
        $flags = chr(0x45);
        $counter = pack('N', 0);
        $aaguid = str_repeat("\0", 16);
        $credIdLength = pack('n', strlen($this->credentialId));

        $authData = $rpHash.$flags.$counter.$aaguid.$credIdLength.$this->credentialId.$coseKey;

        $attestationMap = MapObject::create([
            MapItem::create(TextStringObject::create('fmt'), TextStringObject::create('none')),
            MapItem::create(TextStringObject::create('attStmt'), MapObject::create([])),
            MapItem::create(TextStringObject::create('authData'), ByteStringObject::create($authData)),
        ]);
        $attestationObject = (string) $attestationMap;

        $b64Id = Base64UrlSafe::encodeUnpadded($this->credentialId);

        return [
            'id' => $b64Id,
            'rawId' => $b64Id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJson),
                'attestationObject' => Base64UrlSafe::encodeUnpadded($attestationObject),
            ],
            'clientExtensionResults' => (object) [],
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function assert(array $options, bool $corruptSignature = false): array
    {
        $challenge = (string) ($options['challenge'] ?? '');
        $rpId = (string) ($options['rpId'] ?? $options['rp']['id'] ?? 'localhost');

        $clientDataJson = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->assertionCounter++;

        $rpHash = hash('sha256', $rpId, true);
        $flags = chr(0x05);
        $counter = pack('N', $this->assertionCounter);
        $authenticatorData = $rpHash.$flags.$counter;

        $clientDataHash = hash('sha256', $clientDataJson, true);
        $signedData = $authenticatorData.$clientDataHash;

        $signature = '';
        $signed = openssl_sign($signedData, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        if (! $signed) {
            throw new RuntimeException('Failed to create signature.');
        }

        if ($corruptSignature) {
            $lastIndex = strlen($signature) - 1;
            $signature[$lastIndex] = chr(ord($signature[$lastIndex]) ^ 0xFF);
        }

        $b64Id = $this->credentialId();
        $userHandleBytes = $this->userHandle ?? '';

        return [
            'id' => $b64Id,
            'rawId' => $b64Id,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded($clientDataJson),
                'authenticatorData' => Base64UrlSafe::encodeUnpadded($authenticatorData),
                'signature' => Base64UrlSafe::encodeUnpadded($signature),
                'userHandle' => Base64UrlSafe::encodeUnpadded($userHandleBytes),
            ],
            'clientExtensionResults' => (object) [],
        ];
    }

    private function buildCoseKey(): string
    {
        $details = openssl_pkey_get_details($this->privateKey);
        if ($details === false || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Failed to get EC key details.');
        }

        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $coseMap = MapObject::create([
            MapItem::create(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2)),
            MapItem::create(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7)),
            MapItem::create(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1)),
            MapItem::create(NegativeIntegerObject::create(-2), ByteStringObject::create($x)),
            MapItem::create(NegativeIntegerObject::create(-3), ByteStringObject::create($y)),
        ]);

        return (string) $coseMap;
    }
}
