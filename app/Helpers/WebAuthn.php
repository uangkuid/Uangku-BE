<?php

namespace App\Helpers;

use App\Exceptions\ConfigurationException;
use App\Exceptions\PasskeyException;
use App\Models\User;
use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use Cose\Algorithms;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The only place that talks to the WebAuthn library. User verification is always required, also
 * because an authenticator may give another PRF result without it, which would not open the keys.
 */
class WebAuthn
{
    public static function isEnabled(): bool
    {
        return config('passkey.allowed_origins') !== [];
    }

    /**
     * @param  list<CredentialRecord>  $existing  passkeys the account has; their authenticators refuse to make another
     */
    public static function creationOptions(User $user, string $email, string $challenge, array $existing = []): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create(config('passkey.rp_name'), config('passkey.rp_id')),
            user: PublicKeyCredentialUserEntity::create($email, $user->id, $user->name),
            challenge: $challenge,
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_ES256),
                PublicKeyCredentialParameters::createPk(Algorithms::COSE_ALGORITHM_RS256),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: self::descriptors($existing),
            timeout: self::timeout(),
        );
    }

    /**
     * @param  list<CredentialRecord>  $allowed  empty lets the user pick any passkey they have for this domain
     */
    public static function requestOptions(string $challenge, array $allowed = []): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            challenge: $challenge,
            rpId: config('passkey.rp_id'),
            allowCredentials: self::descriptors($allowed),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::timeout(),
        );
    }

    /**
     * The options as `PublicKeyCredential.parse*OptionsFromJSON()` takes them.
     *
     * @return array<string, mixed>
     */
    public static function toArray(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): array
    {
        $json = self::serializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR,
        ]);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $credential  `PublicKeyCredential.toJSON()`
     *
     * @throws PasskeyException
     */
    public static function parse(array $credential): PublicKeyCredential
    {
        return self::guard(fn () => self::serializer()->deserialize(
            json_encode($credential, JSON_THROW_ON_ERROR),
            PublicKeyCredential::class,
            'json'
        ));
    }

    /**
     * @throws PasskeyException
     */
    public static function verifyCreation(PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw PasskeyException::invalid();
        }

        return self::guard(fn () => AuthenticatorAttestationResponseValidator::create(self::ceremonies()->creationCeremony())
            ->check($credential->response, $options, config('passkey.rp_id')));
    }

    /**
     * @param  string|null  $userHandle  the signed-in user; null when the passkey says who it is
     * @return CredentialRecord the record to store, with the new counter
     *
     * @throws PasskeyException
     */
    public static function verifyAssertion(
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        CredentialRecord $record,
        ?string $userHandle = null,
    ): CredentialRecord {
        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            throw PasskeyException::invalid();
        }

        return self::guard(fn () => AuthenticatorAssertionResponseValidator::create(self::ceremonies()->requestCeremony())
            ->check($record, $credential->response, $options, config('passkey.rp_id'), $userHandle));
    }

    public static function encodeRecord(CredentialRecord $record): string
    {
        return self::serializer()->serialize($record, 'json');
    }

    public static function decodeRecord(string $json): CredentialRecord
    {
        return self::serializer()->deserialize($json, CredentialRecord::class, 'json');
    }

    /**
     * Reject a configuration in which browsers would refuse every passkey, or which would accept
     * them from a page that is not ours.
     *
     * @throws ConfigurationException
     */
    public static function assertValidConfig(): void
    {
        $rpId = (string) config('passkey.rp_id');

        if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $rpId) !== 1) {
            throw new ConfigurationException('PASSKEY_RP_ID must be a bare domain, e.g. orata.id.');
        }

        foreach ((array) config('passkey.allowed_origins') as $origin) {
            if (preg_match('#^(https?)://([a-z0-9.-]+)(:\d+)?$#D', $origin, $parts) !== 1) {
                throw new ConfigurationException("PASSKEY_ALLOWED_ORIGINS contains \"{$origin}\", expected scheme://host[:port].");
            }

            [, $scheme, $host] = $parts;

            if ($host !== $rpId && ! str_ends_with($host, ".{$rpId}")) {
                throw new ConfigurationException("PASSKEY_ALLOWED_ORIGINS contains \"{$origin}\", which is not on PASSKEY_RP_ID \"{$rpId}\".");
            }

            if ($scheme !== 'https' && $host !== 'localhost') {
                throw new ConfigurationException("PASSKEY_ALLOWED_ORIGINS contains \"{$origin}\": passkeys need https, except on localhost.");
            }
        }
    }

    /**
     * The library reports a malformed or refused credential with many exception types, and with
     * plain PHP errors for wrong JSON types. All of them mean the same to the client.
     *
     * @template T
     *
     * @param  callable(): T  $check
     * @return T
     *
     * @throws PasskeyException
     */
    private static function guard(callable $check): mixed
    {
        try {
            return $check();
        } catch (Throwable $e) {
            Log::warning('Passkey refused', ['error' => $e::class, 'message' => $e->getMessage()]);

            throw PasskeyException::invalid();
        }
    }

    /**
     * @throws PasskeyException
     */
    private static function ceremonies(): CeremonyStepManagerFactory
    {
        // With no origins the library would fall back to accepting any https origin on the domain.
        if (! self::isEnabled()) {
            throw PasskeyException::unavailable();
        }

        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins(config('passkey.allowed_origins'));
        $factory->setAttestationStatementSupportManager(self::attestationSupport());

        return $factory;
    }

    private static function serializer(): SerializerInterface
    {
        return (new WebauthnSerializerFactory(self::attestationSupport()))->create();
    }

    /** `packed` too: browsers may leave self attestation in place although we ask for none. */
    private static function attestationSupport(): AttestationStatementSupportManager
    {
        return new AttestationStatementSupportManager([
            new NoneAttestationStatementSupport,
            new PackedAttestationStatementSupport(Manager::create()->add(ES256::create(), RS256::create())),
        ]);
    }

    /**
     * @param  list<CredentialRecord>  $records
     */
    private static function descriptors(array $records): array
    {
        return array_map(fn (CredentialRecord $record) => $record->getPublicKeyCredentialDescriptor(), $records);
    }

    private static function timeout(): int
    {
        return config('passkey.challenge_ttl') * 1000;
    }
}
