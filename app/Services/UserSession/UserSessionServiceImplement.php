<?php

namespace App\Services\UserSession;

use App\Enums\TokenType;
use App\Enums\UserStatus;
use App\Exceptions\AuthException;
use App\Exceptions\SessionException;
use App\Exceptions\SessionOwnershipException;
use App\Helpers\DeviceLabel;
use App\Helpers\TokenHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Repositories\PinUnlock\PinUnlockRepository;
use App\Repositories\User\UserRepository;
use App\Repositories\UserSession\UserSessionRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use SensitiveParameter;

class UserSessionServiceImplement extends Service implements UserSessionService
{
    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected UserSessionRepository $mainRepository;

    protected UserRepository $userRepository;

    private PinUnlockRepository $pinUnlockRepository;

    public const CREDENTIALS_CHANGED_MESSAGE = 'Credentials changed, please log in again';

    /** `last_used_at` is written at most this often, not on every request. */
    private const LAST_USED_PRECISION_MINUTES = 5;

    public function __construct(
        UserSessionRepository $mainRepository,
        UserRepository $userRepository,
        PinUnlockRepository $pinUnlockRepository
    ) {
        $this->mainRepository = $mainRepository;
        $this->userRepository = $userRepository;
        $this->pinUnlockRepository = $pinUnlockRepository;
    }

    /**
     * A session is only stored while the `tv` claim its tokens get still matches
     * users.token_version: a login that raced a credential change or reset (which bump the
     * version and then delete every session) must not leave a session behind. The user row is
     * locked, so the check and the insert cannot interleave with the version bump.
     *
     * The block that too many wrong PINs put on the account is lifted together with the
     * session or not at all.
     */
    public function startSession(
        User $user,
        ?string $userAgent = null,
        #[SensitiveParameter] ?string $continueRefreshToken = null
    ): array {
        // The same default as the `tv` claim, see User::getJWTCustomClaims().
        $tokenVersion = (int) ($user->token_version ?? 1);
        $continued = false;

        $tokens = DB::transaction(function () use ($user, $userAgent, $continueRefreshToken, $tokenVersion, &$continued) {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

            if ($current === null || (int) $current !== $tokenVersion) {
                throw new AuthException(self::CREDENTIALS_CHANGED_MESSAGE);
            }

            UserKey::where('users', $user->id)->where('pin_failed_attempts', '>', 0)->update(['pin_failed_attempts' => 0]);
            $this->mainRepository->deleteExpired($user->id);

            $previous = $continueRefreshToken === null
                ? null
                : $this->mainRepository->findActiveByRefreshToken($user->id, $continueRefreshToken);

            if ($previous === null || ! $this->mainRepository->deleteSession($previous)) {
                return $this->storeSession($user, null, $userAgent);
            }

            $continued = true;

            // Linked like a rotation: a refresh with the old token may still be on its way.
            return $this->storeSession($user, $previous, $userAgent, [
                'previous_refresh_token' => $continueRefreshToken,
                'rotated_at' => now(),
            ]);
        });

        if ($continued) {
            TokenHelper::invalidate($continueRefreshToken);
        }

        return $tokens;
    }

    public function revokeSession(User $user, #[SensitiveParameter] string $refreshToken): void
    {
        $payload = TokenHelper::decode($refreshToken, TokenType::Refresh);

        if ($payload->get('sub') !== $user->id) {
            throw new SessionOwnershipException('Refresh token does not belong to this user');
        }

        if (
            TokenHelper::isBlacklisted($payload)
            || ! $this->mainRepository->deleteByUserIdAndRefreshToken($user->id, $refreshToken)
        ) {
            throw new SessionException('Invalid refresh token');
        }
    }

    public function rotateSession(
        #[SensitiveParameter] string $refreshToken,
        #[SensitiveParameter] ?string $accessToken = null,
        ?string $userAgent = null
    ): array {
        $payload = TokenHelper::decode($refreshToken, TokenType::Refresh);
        $user = $this->userRepository->find($payload->get('sub'));

        if (! $user) {
            throw new SessionException('Invalid refresh token');
        }

        // Issued before the last credential change or reset (users.token_version, JWT claim
        // `tv`): never redeemable, even if its session row survived. The row is dropped; the
        // user's other (current) sessions stay, on this and on every later attempt. Checked
        // before reuse detection on purpose: a stale token has no session left to steal, so
        // presenting it again (a client retry) must not revoke the sessions issued since.
        $tokenVersion = $payload->get('tv');
        if (! is_int($tokenVersion) || $tokenVersion !== (int) $user->token_version) {
            $this->mainRepository->deleteByUserIdAndRefreshToken($user->id, $refreshToken);

            throw new SessionException('Invalid refresh token');
        }

        // A signed-out device still holds its token: that is not theft, and the other devices
        // stay signed in. Tokens from before sessions had an id carry no `sid`.
        $sessionId = $payload->get('sid');
        if ($this->mainRepository->isRevoked($user->id, $sessionId, $refreshToken)) {
            throw new SessionException('Invalid refresh token');
        }

        // Must run before the blacklist check: a rotated token is both
        // blacklisted and gone from the database.
        $isRetry = false;
        if (! $this->mainRepository->isRefreshTokenExist($refreshToken)) {
            $isRetry = $this->findUnusedSuccessor($user, $refreshToken) !== null;

            if (! $isRetry) {
                $this->rejectReusedToken($user, $tokenVersion, $sessionId, $refreshToken);
            }
        }

        if (! $isRetry && TokenHelper::isBlacklisted($payload)) {
            throw new SessionException('Invalid refresh token');
        }

        // This endpoint no longer sits behind auth:api, so EnsureUserIsActive
        // does not see the user unless a Bearer token is sent along.
        if ($user->status instanceof UserStatus && $user->status->isBlocked()) {
            $this->revokeAllSession($user);

            throw new AuthException('Akun Anda telah dinonaktifkan. Silakan hubungi dukungan.');
        }

        $tokens = DB::transaction(function () use ($user, $refreshToken, $tokenVersion, $sessionId, $userAgent) {
            // Lock order users -> user_seasons, as in rejectReusedToken(), startSession(), the
            // sign-outs and the credential changes. Re-checked under that lock: a reset that
            // bumped the version after the check above must not get a fresh token pair minted
            // from the old session, and neither must a sign-out that came in since.
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');
            if ((int) $current !== $tokenVersion) {
                $this->mainRepository->deleteByUserIdAndRefreshToken($user->id, $refreshToken);

                return false;
            }

            if ($this->mainRepository->isRevoked($user->id, $sessionId, $refreshToken)) {
                return false;
            }

            $rotatedAt = now();
            $session = $this->mainRepository->findByRefreshToken($user->id, $refreshToken);

            if (! $session || ! $this->mainRepository->deleteSession($session)) {
                // Rotated before, maybe by a request that came in at the same time. The client
                // that never got the answer starts over from here, and the session it missed
                // goes: only one of the two stays alive, so whoever presents the other one
                // later is found out as reuse.
                $session = $this->findUnusedSuccessor($user, $refreshToken);

                // Signing out does not take the users lock, so the successor can also go between
                // the read and the delete: that session must not come back as a new one.
                if (! $session || ! $this->mainRepository->deleteSession($session)) {
                    return null;
                }

                // Kept, so that trying again does not extend the grace period.
                $rotatedAt = $session->rotated_at;
                Log::info('Refresh token presented again within its grace period', ['user_id' => $user->id]);
            }

            return $this->storeSession($user, $session, $userAgent, [
                'previous_refresh_token' => $refreshToken,
                'rotated_at' => $rotatedAt,
            ]);
        });

        // Outside the transaction, so the revocation is never rolled back.
        if ($tokens === null) {
            $this->rejectReusedToken($user, $tokenVersion, $sessionId, $refreshToken);
        }

        if ($tokens === false) {
            // The credentials changed or the session was signed out mid-refresh.
            throw new SessionException('Invalid refresh token');
        }

        TokenHelper::invalidate($refreshToken);
        $this->invalidateOwnAccessToken($user, $accessToken);

        return $tokens;
    }

    public function useSession(User $user, string $sessionId): bool
    {
        $session = $this->mainRepository->findActiveBySessionId($user->id, $sessionId);

        if (! $session) {
            return false;
        }

        if (! $session->last_used_at || $session->last_used_at->lt(now()->subMinutes(self::LAST_USED_PRECISION_MINUTES))) {
            $this->mainRepository->markUsed($session);
        }

        return true;
    }

    public function listSessions(User $user): Collection
    {
        return $this->mainRepository->listActive($user->id);
    }

    public function signOutSession(User $user, string $sessionId): void
    {
        $this->underUserLock($user, function () use ($user, $sessionId) {
            $this->mainRepository->revokeSessions($user->id, only: $sessionId);
            $this->pinUnlockRepository->deleteForSession($user->id, $sessionId);
        });
    }

    public function signOutOtherSessions(User $user, string $currentSessionId): int
    {
        return $this->underUserLock($user, function () use ($user, $currentSessionId) {
            $this->pinUnlockRepository->deleteForOtherSessions($user->id, $currentSessionId);

            return $this->mainRepository->revokeSessions($user->id, except: $currentSessionId);
        });
    }

    public function signOutAllSessions(User $user): int
    {
        return $this->underUserLock($user, function () use ($user) {
            $this->pinUnlockRepository->deleteAllForUser($user->id);

            return $this->mainRepository->revokeSessions($user->id);
        });
    }

    /**
     * Issue the tokens of a session and store it.
     *
     * @param  UserSeasons|null  $previous  the consumed row of a session that goes on; null opens a new one
     * @param  array<string, mixed>  $rotation  the refresh token replaced, if one was
     * @return array{token: string, refresh_token: string}
     */
    private function storeSession(User $user, ?UserSeasons $previous, ?string $userAgent, array $rotation = []): array
    {
        $sessionId = $previous ? ($previous->session_id ?? $previous->id) : (string) Str::uuid();
        $device = DeviceLabel::from($userAgent);

        $tokens = [
            'token' => TokenHelper::generateAccessToken($user, $sessionId),
            'refresh_token' => TokenHelper::generateRefreshToken($user, $sessionId),
        ];

        $this->mainRepository->create([
            'users' => $user->id,
            'refresh_token' => $tokens['refresh_token'],
            'session_id' => $sessionId,
            'device_name' => $previous?->device_name ?? $device['name'],
            'device_type' => $previous?->device_type ?? $device['type'],
            'signed_in_at' => $previous?->signed_in_at ?? $previous?->created_at ?? now(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays((int) config('jwt.refresh_token_ttl_days')),
        ] + $rotation);

        return $tokens;
    }

    /**
     * Sign-outs take the users row lock that rotation takes, so that a refresh on its way
     * cannot store a successor the sign-out does not see.
     */
    private function underUserLock(User $user, callable $callback): mixed
    {
        return DB::transaction(function () use ($user, $callback) {
            DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');

            return $callback();
        });
    }

    /**
     * The session a rotated token was exchanged for, while the token may still be presented again:
     * shortly after the rotation, and only until that session is used, which proves that the client
     * got the answer. Null means the token was reused.
     */
    private function findUnusedSuccessor(User $user, #[SensitiveParameter] string $refreshToken): ?UserSeasons
    {
        $gracePeriod = (int) config('jwt.refresh_token_grace_seconds');

        if ($gracePeriod <= 0) {
            return null;
        }

        return $this->mainRepository->findUnusedSuccessor($user->id, $refreshToken, now()->subSeconds($gracePeriod));
    }

    /**
     * @throws SessionException always
     */
    private function rejectReusedToken(
        User $user,
        int $tokenVersion,
        ?string $sessionId,
        #[SensitiveParameter] string $refreshToken
    ): never {
        // A credential change can land between the version check and here: it drops this
        // session and the next login stores a new one. The missing row is then not reuse, and
        // revoking would sign out that new session. So the version is read again under the
        // users row lock, which credential changes, resets, sign-outs and session creation
        // all take: either the change has not committed yet (and will drop every session
        // itself), or it has, the version differs, and nothing is revoked. A sign-out that
        // landed meanwhile is told apart the same way.
        $revoked = DB::transaction(function () use ($user, $tokenVersion, $sessionId, $refreshToken) {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

            if ((int) $current !== $tokenVersion || $this->mainRepository->isRevoked($user->id, $sessionId, $refreshToken)) {
                return false;
            }

            $this->revokeAllSession($user);

            return true;
        });

        if ($revoked) {
            Log::warning('Refresh token reuse detected, revoking all sessions', ['user_id' => $user->id]);
        }

        throw new SessionException('Invalid refresh token');
    }

    /**
     * Blacklist the Bearer token sent along with a refresh, if it is a valid
     * access token of the same user. Anything else is ignored.
     */
    private function invalidateOwnAccessToken(User $user, #[SensitiveParameter] ?string $accessToken): void
    {
        if (! $accessToken) {
            return;
        }

        try {
            $payload = TokenHelper::decode($accessToken, TokenType::Access);

            if ($payload->get('sub') === $user->id) {
                TokenHelper::invalidate($accessToken);
            }
        } catch (JWTException) {
            // Expired or garbage: nothing left to revoke.
        }
    }

    /**
     * Revoke all sessions for a user.
     *
     * @return void
     */
    public function revokeAllSession(User $user)
    {
        $this->mainRepository->deleteAllSession($user->id);
    }
}
