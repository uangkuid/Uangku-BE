<?php

namespace App\Helpers;

use App\Exceptions\EncryptionException;
use App\Exceptions\SecurityException;
use Illuminate\Support\Facades\Hash;

/**
 * Server-side crypto surface for the Zero-Knowledge architecture.
 *
 * All key generation, key derivation (2SKD: password + secret key), and
 * encryption of financial data (wallet/transaction fields, private keys)
 * happens on the CLIENT. The server never receives a raw password, the
 * user's Secret Key, or a private key in plaintext.
 *
 * The only primitives that remain here are the ones the server legitimately
 * needs: verifying proof of the client-derived authKey, and encrypting the
 * deliberately-excluded fields (email, category names) with a server-held
 * key so support/admin tooling can read them.
 *
 * See docs/encryption.md for the full key hierarchy and the
 * client-side derivation contract clients must implement identically.
 */
class EncryptionHelper
{
    /** Version byte for the AES-256-GCM container: ver(1B)‖iv(12B)‖ciphertext(N)‖tag(16B), base64-encoded. */
    public const CIPHER_VERSION_GCM = 0x02;

    private const GCM_IV_LEN = 12;

    private const GCM_TAG_LEN = 16;

    /**
     * PBKDF2 iteration count clients must use to derive kdfPass in the 2SKD scheme.
     * Returned to clients via /auth/salt so it can be raised later without breaking old clients.
     */
    public const PBKDF2_ITERATIONS = 600000;

    /** HKDF `info` domain-separation labels for the 2SKD contract (docs/encryption.md §4.2). */
    public const INFO_SECRET_KEY = 'uangku-secretkey-v1';

    public const INFO_AUTH = 'uangku-auth-v1';

    // =========================================================================
    // AES-256-GCM (AEAD) — the only symmetric primitive used server-side.
    // =========================================================================

    /**
     * @throws EncryptionException
     */
    public static function aesGcmEncrypt(string $plaintext, string $key, string $aad = ''): string
    {
        if (strlen($key) !== 32) {
            throw new EncryptionException('AES-256-GCM requires a 32-byte key.');
        }

        $iv = random_bytes(self::GCM_IV_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::GCM_TAG_LEN);

        if ($ciphertext === false) {
            throw new EncryptionException('AES-256-GCM encryption failed.');
        }

        return base64_encode(chr(self::CIPHER_VERSION_GCM).$iv.$ciphertext.$tag);
    }

    /**
     * @throws SecurityException
     */
    public static function aesGcmDecrypt(string $blob, string $key, string $aad = ''): string
    {
        if (strlen($key) !== 32) {
            throw new SecurityException('AES-256-GCM requires a 32-byte key.');
        }

        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 1 + self::GCM_IV_LEN + self::GCM_TAG_LEN) {
            throw new SecurityException('Malformed ciphertext container.');
        }

        if (ord($raw[0]) !== self::CIPHER_VERSION_GCM) {
            throw new SecurityException('Unsupported ciphertext version.');
        }

        $iv = substr($raw, 1, self::GCM_IV_LEN);
        $tag = substr($raw, -self::GCM_TAG_LEN);
        $ciphertext = substr($raw, 1 + self::GCM_IV_LEN, -self::GCM_TAG_LEN);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);

        if ($plaintext === false) {
            throw new SecurityException('AES-256-GCM decryption/authentication failed.');
        }

        return $plaintext;
    }

    // =========================================================================
    // Shape checks for client-supplied key material. The server cannot check
    // that a key is the RIGHT one (that is the clients' job, by fingerprint),
    // only that it is well formed, so a client bug fails loudly at upload
    // instead of producing data nobody can decrypt later.
    // =========================================================================

    /** RSA modulus every client keypair (user and family) must use. */
    public const RSA_KEY_BITS = 4096;

    /** Raw length of the per-user KDF salt. */
    public const SALT_BYTES = 16;

    /** True when $value is base64(PEM SPKI) of an RSA public key with RSA_KEY_BITS bits. */
    public static function isRsaPublicKey(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 4096) {
            return false;
        }

        $pem = base64_decode($value, true);
        if ($pem === false || ! str_starts_with(ltrim($pem), '-----BEGIN PUBLIC KEY-----')) {
            return false;
        }

        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }

        $details = openssl_pkey_get_details($key);

        return $details !== false
            && $details['type'] === OPENSSL_KEYTYPE_RSA
            && $details['bits'] === self::RSA_KEY_BITS;
    }

    /** True when $value is base64 of exactly SALT_BYTES raw bytes. */
    public static function isRawSalt(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $raw = base64_decode($value, true);

        return $raw !== false && strlen($raw) === self::SALT_BYTES;
    }

    /** True when $value is base64(SPKI DER) of an ECDSA P-256 public key — the `sign_public_key` shape. */
    public static function isEcPublicKey(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 512) {
            return false;
        }

        $der = base64_decode($value, true);
        if ($der === false || $der === '') {
            return false;
        }

        $key = openssl_pkey_get_public(self::derToPem($der, 'PUBLIC KEY'));
        if ($key === false) {
            return false;
        }

        $details = openssl_pkey_get_details($key);

        return $details !== false
            && $details['type'] === OPENSSL_KEYTYPE_EC
            && ($details['ec']['curve_name'] ?? null) === self::EC_CURVE;
    }

    // =========================================================================
    // Envelope v3 (docs/encryption.md §4.3): AES-GCM with a canonical context
    // as AAD, signed by the writer with ECDSA P-256. The server only checks
    // the SHAPE (isEnvelopeV3) and never verifies signatures; the builders
    // below exist for the seeder, the tests and the client test vectors.
    // =========================================================================

    public const ENVELOPE_VERSION = 3;

    public const ENVELOPE_AAD_PREFIX = 'uangku-env-v3';

    public const ENVELOPE_SIGNATURE_DOMAIN = 'uangku-sig-v3';

    /** HKDF `info` of the key that wraps the signing private key (`wrapped_sign_private_key`). */
    public const INFO_SIGN_WRAP = 'uangku-sign-wrap-v1';

    public const EC_CURVE = 'prime256v1';

    /** Input of the WebAuthn PRF extension (docs/encryption.md §11.2). Changing it locks out every passkey. */
    public const PASSKEY_PRF_INPUT = 'uangku-passkey-prf-v1';

    /** HKDF info of the keys that seal the private keys for a passkey: RSA, then signing. */
    public const INFO_PASSKEY_WRAP = 'uangku-passkey-wrap-v1';

    public const INFO_PASSKEY_SIGN_WRAP = 'uangku-passkey-sign-wrap-v1';

    /** Raw r‖s of a P-256 signature. */
    public const SIGNATURE_BYTES = 64;

    /** RSA-OAEP-4096 output = modulus size. */
    private const ENCRYPTED_KEY_BYTES = 512;

    /** Upper bound of a stored envelope; a wrapped family private key is the largest (~4.5 KB). */
    public const ENVELOPE_MAX_LENGTH = 16384;

    /** Canonical lowercase UUID, the only form a record id or scope takes in an envelope context. */
    public const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /**
     * The canonical envelope context, `uangku-env-v3|table|record_id|field|scope|revision`.
     * The ONLY PHP implementation; clients build the identical string (EnvelopeContext.kt).
     *
     * @throws \InvalidArgumentException when a part breaks its rule (that is what keeps `|` out).
     */
    public static function envelopeAad(string $table, string $recordId, string $field, string $scope, int $revision): string
    {
        foreach (['table' => [$table, self::NAME_PATTERN], 'record_id' => [$recordId, self::UUID_PATTERN],
            'field' => [$field, self::NAME_PATTERN], 'scope' => [$scope, self::UUID_PATTERN]] as $part => [$value, $pattern]) {
            if (preg_match($pattern, $value) !== 1) {
                throw new \InvalidArgumentException("Invalid envelope context part: {$part}");
            }
        }
        if ($revision < 1) {
            throw new \InvalidArgumentException('Invalid envelope context part: revision');
        }

        return implode('|', [self::ENVELOPE_AAD_PREFIX, $table, $recordId, $field, $scope, (string) $revision]);
    }

    /** The bytes an envelope v3 signs: domain ‖ 0x00 ‖ lp(aad) ‖ lp(kid) ‖ lp(ek) ‖ lp(ct), raw ek/ct. */
    public static function envelopeSignedMessage(string $aad, string $kid, string $ekRaw, string $ctRaw): string
    {
        $lp = static fn (string $value): string => pack('N', strlen($value)).$value;

        return self::ENVELOPE_SIGNATURE_DOMAIN."\0".$lp($aad).$lp($kid).$lp($ekRaw).$lp($ctRaw);
    }

    /**
     * A fresh ECDSA P-256 signing keypair in the wire encodings.
     *
     * @return array{public_key: string, private_key_der: string} base64(SPKI DER) and raw PKCS#8 DER.
     */
    public static function generateSigningKeyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => self::EC_CURVE]);
        openssl_pkey_export($key, $privatePem);

        return [
            'public_key' => base64_encode(self::pemToDer(openssl_pkey_get_details($key)['key'])),
            'private_key_der' => self::pemToDer($privatePem),
        ];
    }

    /** `wrapped_sign_private_key` = AES-GCM(HKDF(unlockKey, INFO_SIGN_WRAP), PKCS#8 DER). */
    public static function wrapSigningKey(string $privateKeyDer, string $unlockKey): string
    {
        return self::aesGcmEncrypt($privateKeyDer, self::hkdf($unlockKey, self::INFO_SIGN_WRAP));
    }

    /**
     * Raw r‖s ECDSA P-256/SHA-256 signature of $message (openssl yields DER; clients use raw).
     *
     * @throws EncryptionException
     */
    public static function ecdsaSign(string $message, string $privateKeyDer): string
    {
        $key = openssl_pkey_get_private(self::derToPem($privateKeyDer, 'PRIVATE KEY'));
        if ($key === false || ! openssl_sign($message, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new EncryptionException('ECDSA signing failed.');
        }

        return self::ecdsaDerToRaw($der);
    }

    /** Verifies a raw r‖s signature against base64(SPKI DER). Used by tests; the server never verifies envelopes. */
    public static function ecdsaVerify(string $message, string $rawSignature, string $publicKeyBase64): bool
    {
        $der = base64_decode($publicKeyBase64, true);
        if ($der === false || strlen($rawSignature) !== self::SIGNATURE_BYTES) {
            return false;
        }
        $key = openssl_pkey_get_public(self::derToPem($der, 'PUBLIC KEY'));

        return $key !== false
            && openssl_verify($message, self::ecdsaRawToDer($rawSignature), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Wraps a data key for an envelope's `ek` exactly as clients do: RSA-OAEP with SHA-256 and
     * MGF1-SHA-256. PHP's default OAEP digest is SHA-1, so the digest is passed explicitly
     * (PHP >= 8.5, see composer.json). Returns the raw ciphertext (one RSA block).
     *
     * @param  string  $publicKeyPem  SPKI public key in PEM form (decode `user_keys.public_key` from base64 first).
     *
     * @throws EncryptionException
     */
    public static function rsaOaepWrap(string $dataKey, string $publicKeyPem): string
    {
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            throw new EncryptionException('Invalid RSA public key.');
        }

        if (! openssl_public_encrypt($dataKey, $encryptedKey, $publicKey, OPENSSL_PKCS1_OAEP_PADDING, 'sha256')) {
            throw new EncryptionException('RSA-OAEP encryption of the data key failed.');
        }

        return $encryptedKey;
    }

    /**
     * Seals an envelope v3 around an already-wrapped data key. $ekRaw is rsaOaepWrap($dataKey, ...)
     * for an envelope a client must open (the seeder); tests may pass placeholder bytes, which
     * keeps every other part real and verifiable.
     *
     * @return array{v: int, kid: string, ek: string, ct: string, sig: string}
     */
    public static function sealEnvelope(
        string $plaintext,
        string $dataKey,
        string $ekRaw,
        string $aad,
        string $kid,
        string $signPrivateKeyDer,
    ): array {
        $ct = self::aesGcmEncrypt($plaintext, $dataKey, $aad);
        $sig = self::ecdsaSign(self::envelopeSignedMessage($aad, $kid, $ekRaw, base64_decode($ct)), $signPrivateKeyDer);

        return ['v' => self::ENVELOPE_VERSION, 'kid' => $kid, 'ek' => base64_encode($ekRaw), 'ct' => $ct, 'sig' => base64_encode($sig)];
    }

    /**
     * Shape check of a client envelope v3 — what the server can check without keys: JSON object,
     * `v` = 3, `kid` = the writing user, base64 `ek` of RSA-4096 size, base64 `ct` holding a GCM
     * container, base64 `sig` of 64 bytes. Says nothing about whether the signature is valid.
     */
    public static function isEnvelopeV3(mixed $value, string $expectedKid): bool
    {
        if (! is_string($value) || strlen($value) > self::ENVELOPE_MAX_LENGTH) {
            return false;
        }

        $envelope = json_decode($value, true);
        if (! is_array($envelope) || array_is_list($envelope)) {
            return false;
        }

        if (($envelope['v'] ?? null) !== self::ENVELOPE_VERSION || ($envelope['kid'] ?? null) !== $expectedKid) {
            return false;
        }

        $decode = static fn (mixed $field): string|false => is_string($field) ? base64_decode($field, true) : false;
        $ek = $decode($envelope['ek'] ?? null);
        $ct = $decode($envelope['ct'] ?? null);
        $sig = $decode($envelope['sig'] ?? null);

        return $ek !== false && strlen($ek) === self::ENCRYPTED_KEY_BYTES
            && $ct !== false && strlen($ct) >= 1 + self::GCM_IV_LEN + self::GCM_TAG_LEN && ord($ct[0]) === self::CIPHER_VERSION_GCM
            && $sig !== false && strlen($sig) === self::SIGNATURE_BYTES;
    }

    private static function pemToDer(string $pem): string
    {
        return base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem));
    }

    private static function derToPem(string $der, string $label): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";
    }

    /** DER `SEQUENCE { INTEGER r, INTEGER s }` → 32-byte r ‖ 32-byte s. */
    private static function ecdsaDerToRaw(string $der): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7F : 0);
        $parts = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $int = ltrim(substr($der, $offset + 2, $length), "\0");
            $parts .= str_pad($int, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts;
    }

    /** 32-byte r ‖ 32-byte s → DER, for openssl_verify. */
    private static function ecdsaRawToDer(string $raw): string
    {
        $int = static function (string $value): string {
            $value = ltrim($value, "\0");
            if ($value === '' || ord($value[0]) & 0x80) {
                $value = "\0".$value;
            }

            return "\x02".chr(strlen($value)).$value;
        };
        $body = $int(substr($raw, 0, 32)).$int(substr($raw, 32, 32));

        return "\x30".chr(strlen($body)).$body;
    }

    // =========================================================================
    // KDF primitives — exposed so the server can generate/verify the shared
    // test vectors clients (Vue/KMP) must reproduce byte-for-byte. Not used
    // to derive any key the server itself relies on for financial data.
    // =========================================================================

    public static function pbkdf2(string $password, string $salt, int $iterations = self::PBKDF2_ITERATIONS, int $length = 32): string
    {
        return hash_pbkdf2('sha256', $password, $salt, $iterations, $length, true);
    }

    public static function hkdf(string $ikm, string $info, int $length = 32, string $salt = ''): string
    {
        return hash_hkdf('sha256', $ikm, $length, $info, $salt);
    }

    // =========================================================================
    // Canonical 2SKD derivation (docs/encryption.md §4.2). This is the ONLY
    // place the derivation steps may be written — the seeder and the test
    // suite must call these functions, never re-implement the steps, or the
    // three copies can silently diverge (see faq-backend.md Blocker #1).
    // =========================================================================

    /**
     * @param  string  $rawSalt  16 raw bytes — already base64_decode()'d from user_keys.salt.
     *                           Used as BOTH the PBKDF2 salt and the HKDF salt for kdfSecret.
     */
    public static function deriveUnlockKey(string $password, string $secretKey, string $rawSalt, int $iterations = self::PBKDF2_ITERATIONS): string
    {
        $kdfPass = self::pbkdf2($password, $rawSalt, $iterations, 32);
        $kdfSecret = self::hkdf($secretKey, self::INFO_SECRET_KEY, 32, $rawSalt);

        return $kdfPass ^ $kdfSecret;
    }

    /** @param  string  $rawSalt  16 raw bytes — see deriveUnlockKey(). */
    public static function deriveAuthKey(string $password, string $secretKey, string $rawSalt, int $iterations = self::PBKDF2_ITERATIONS): string
    {
        return base64_encode(self::hkdf(
            self::deriveUnlockKey($password, $secretKey, $rawSalt, $iterations),
            self::INFO_AUTH,
            32
        ));
    }

    // =========================================================================
    // Family Secret Key (docs/encryption.md §9.2). Clients derive and seal; the
    // server only checks the shape of what it stores. The PHP derivation exists
    // for the shared test vectors and the test suite, like 2SKD above.
    // =========================================================================

    /** HKDF `info` for the key that wraps the family private key under the Family Secret Key. */
    public const INFO_FAMILY_SECRET = 'uangku-family-secret-v1';

    /** Prefix of the AAD of `family_keys.secret_wrapped_private_key`. */
    public const FAMILY_SECRET_AAD_PREFIX = 'uangku-fsk-v1';

    /** Upper bound on a sealed blob (`0x02‖iv‖ct‖tag`, base64): an RSA-4096 PKCS#8 key fits with room to spare. */
    public const SEALED_BLOB_MAX_BYTES = 8192;

    /**
     * KEK = HKDF-SHA256(ikm = the Family Secret Key exactly as formatted, `ORATA-…` (or the older `UANGKU-…`) with its dashes,
     * salt = the 16 raw bytes of the family id, info = INFO_FAMILY_SECRET, 32 bytes).
     */
    public static function familySecretKek(string $formattedSecretKey, string $familyId): string
    {
        return self::hkdf($formattedSecretKey, self::INFO_FAMILY_SECRET, 32, self::uuidBytes($familyId));
    }

    /**
     * AAD of the secret wrap: `uangku-fsk-v1|<family id>|<key_version>|<secret_generation>`. Binds the
     * wrap to its family, the family key version it holds and the secret it was sealed under.
     *
     * @throws \InvalidArgumentException
     */
    public static function familySecretWrapAad(string $familyId, int $keyVersion, int $secretGeneration): string
    {
        if (preg_match(self::UUID_PATTERN, $familyId) !== 1 || $keyVersion < 1 || $secretGeneration < 1) {
            throw new \InvalidArgumentException('Invalid family secret wrap context.');
        }

        return implode('|', [self::FAMILY_SECRET_AAD_PREFIX, $familyId, (string) $keyVersion, (string) $secretGeneration]);
    }

    /**
     * Envelope v3 context of `family_keys.secret_kek`: `(family_keys, family id, secret_kek, family id,
     * secret_generation)`. The revision is the secret generation, so the KEK of a replaced Secret Key never
     * opens as the current one; the key version is bound by the family key the envelope is sealed to.
     *
     * @throws \InvalidArgumentException
     */
    public static function familySecretKekAad(string $familyId, int $secretGeneration): string
    {
        return self::envelopeAad('family_keys', $familyId, 'secret_kek', $familyId, $secretGeneration);
    }

    /**
     * Shape check of a client-sealed AES-GCM blob (`0x02‖iv12‖ct‖tag16`, base64): what the server can
     * check without the key. $minPlaintext is the smallest plaintext the blob may hold.
     */
    public static function isSealedBlob(mixed $value, int $minPlaintext = 1, int $maxBytes = self::SEALED_BLOB_MAX_BYTES): bool
    {
        if (! is_string($value) || strlen($value) > (int) ceil($maxBytes / 3) * 4) {
            return false;
        }

        $raw = base64_decode($value, true);

        return $raw !== false
            && strlen($raw) >= 1 + self::GCM_IV_LEN + $minPlaintext + self::GCM_TAG_LEN
            && strlen($raw) <= $maxBytes
            && ord($raw[0]) === self::CIPHER_VERSION_GCM;
    }

    /** The 16 raw bytes of a canonical UUID. */
    public static function uuidBytes(string $uuid): string
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new \InvalidArgumentException('Not a canonical lowercase UUID.');
        }

        return hex2bin(str_replace('-', '', $uuid));
    }

    // =========================================================================
    // Email blind index + system-key encryption (the deliberate ZK exception).
    // Also reused for other admin-manageable, non-financial text such as
    // category/sub-category names.
    // =========================================================================

    /**
     * Deterministic HMAC-SHA256 lookup index for a system-decryptable value (email).
     * Deterministic-but-keyed avoids the static-IV equality leak of the old scheme
     * while still allowing O(1) lookups and uniqueness checks.
     *
     * @throws EncryptionException
     */
    public static function blindIndex(string $value): string
    {
        $key = config('uangku.blind_index_key');
        if (empty($key)) {
            throw new EncryptionException('MAIN_BLIND_INDEX_KEY is not configured.');
        }

        return hash_hmac('sha256', mb_strtolower(trim($value)), $key);
    }

    /**
     * Encrypt a system-readable value (email, category name) with the server-held
     * system key, AES-256-GCM with a random IV (no more static-IV equality leak).
     *
     * @throws EncryptionException
     */
    public static function encryptSystem(string $plaintext): string
    {
        return self::aesGcmEncrypt($plaintext, self::systemKey());
    }

    /**
     * @throws SecurityException
     * @throws EncryptionException
     */
    public static function decryptSystem(string $blob): string
    {
        return self::aesGcmDecrypt($blob, self::systemKey());
    }

    /** @throws EncryptionException */
    public static function encryptEmail(string $email): string
    {
        return self::encryptSystem($email);
    }

    /**
     * @throws SecurityException
     * @throws EncryptionException
     */
    public static function decryptEmail(string $blob): string
    {
        return self::decryptSystem($blob);
    }

    /**
     * @throws EncryptionException
     */
    private static function systemKey(): string
    {
        $key = config('uangku.system_key');
        if (empty($key)) {
            throw new EncryptionException('MAIN_SYSTEM_KEY is not configured.');
        }

        return hash('sha256', $key, true);
    }

    // =========================================================================
    // Generic secret hashing — used for the authKey verifier and the local PIN.
    // Both are bcrypt with a server-held pepper (MAIN_SALT_KEY); neither value
    // is reversible, and neither is the user's real password or secret key.
    // =========================================================================

    /**
     * @throws EncryptionException
     */
    public static function hashSecret(string $secret): string
    {
        return Hash::make(self::pepperedInput($secret));
    }

    /**
     * @throws EncryptionException
     */
    public static function validateSecret(string $secret, string $hashedSecret): bool
    {
        return Hash::check(self::pepperedInput($secret), $hashedSecret);
    }

    /**
     * HMAC-SHA256 the secret with the pepper first, so the bcrypt input is
     * always a fixed 44-char base64 string regardless of pepper length.
     * Without this, a MAIN_SALT_KEY of 72+ bytes silently truncates the
     * secret out of the bcrypt input entirely — see faq-backend.md Finding B.
     *
     * @throws EncryptionException
     */
    private static function pepperedInput(string $secret): string
    {
        $pepper = config('uangku.salt_key');
        if (empty($pepper)) {
            throw new EncryptionException('MAIN_SALT_KEY is not configured.');
        }

        return base64_encode(hash_hmac('sha256', $secret, $pepper, true));
    }
}
