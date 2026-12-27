<?php

namespace App\Services\UserSession;

use App\Enums\TokenType;
use App\Enums\UserStatus;
use App\Exceptions\AuthException;
use App\Exceptions\SessionException;
use App\Exceptions\SessionOwnershipException;
use App\Helpers\TokenHelper;
use App\Models\User;
use App\Models\UserKey;
use App\Models\UserSeasons;
use App\Repositories\User\UserRepository;
use App\Repositories\UserSession\UserSessionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelEasyRepository\Service;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPOpenSourceSaver\JWTAuth\Token;
use SensitiveParameter;

class UserSessionServiceImplement extends Service implements UserSessionService
{
    /**
     * don't change $this->mainRepository variable name
     * because used in extends service class
     */
    protected UserSessionRepository $mainRepository;

    protected UserRepository $userRepository;

    public const CREDENTIALS_CHANGED_MESSAGE = 'Credentials changed, please log in again';

    public function __construct(
        UserSessionRepository $mainRepository,
        UserRepository $userRepository
    ) {
        $this->mainRepository = $mainRepository;
        $this->userRepository = $userRepository;
    }

    /**
     * Store a session. A refresh session is only stored while the token's `tv` claim still
     * matches users.token_version: a login that raced a credential change or reset (which bump
     * the version and then delete every session) must not leave a session behind. The user row
     * is locked, so the check and the insert cannot interleave with the version bump.
     *
     * Only login and register get here, so the password was just proven: that lifts the block that
     * too many wrong PINs put on the account, together with the session or not at all.
     *
     * @throws AuthException the credentials changed after the token was issued
     */
    public function create($data)
    {
        if (! isset($data['refresh_token'])) {
            return parent::create($data);
        }

        // Only the version is read here; the token type is enforced when the session is redeemed.
        $tokenVersion = JWTAuth::manager()->decode(new Token($data['refresh_token']), false)->get('tv');

        return DB::transaction(function () use ($data, $tokenVersion) {
            $current = DB::table('users')->where('id', $data['users'])->lockForUpdate()->value('token_version');

            if (! is_int($tokenVersion) || $current === null || (int) $current !== $tokenVersion) {
                throw new AuthException(self::CREDENTIALS_CHANGED_MESSAGE);
            }

            UserKey::where('users', $data['users'])->where('pin_failed_attempts', '>', 0)->update(['pin_failed_attempts' => 0]);

            return $this->mainRepository->create($data);
        });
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
        #[SensitiveParameter] ?string $accessToken = null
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

        // Must run before the blacklist check: a rotated token is both
        // blacklisted and gone from the database.
        $isRetry = false;
        if (! $this->mainRepository->isRefreshTokenExist($refreshToken)) {
            $isRetry = $this->findUnusedSuccessor($user, $refreshToken) !== null;

            if (! $isRetry) {
                $this->rejectReusedToken($user, $tokenVersion);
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

        $tokens = DB::transaction(function () use ($user, $refreshToken, $tokenVersion) {
            // Lock order users -> user_seasons, as in rejectReusedToken(), create() and the
            // credential changes. Re-checked under that lock: a reset that bumped the version
            // after the check above must not get a fresh token pair minted from the old session.
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');
            if ((int) $current !== $tokenVersion) {
                $this->mainRepository->deleteByUserIdAndRefreshToken($user->id, $refreshToken);

                return false;
            }

            $rotatedAt = now();
            if (! $this->mainRepository->deleteByUserIdAndRefreshToken($user->id, $refreshToken)) {
                // Rotated before, maybe by a request that came in at the same time. The client
                // that never got the answer starts over from here, and the session it missed
                // goes: only one of the two stays alive, so whoever presents the other one
                // later is found out as reuse.
                $successor = $this->findUnusedSuccessor($user, $refreshToken);

                // Signing out does not take the users lock, so the successor can also go between
                // the read and the delete: that session must not come back as a new one.
                if (! $successor || ! $this->mainRepository->deleteSession($successor)) {
                    return null;
                }

                // Kept, so that trying again does not extend the grace period.
                $rotatedAt = $successor->rotated_at;
                Log::info('Refresh token presented again within its grace period', ['user_id' => $user->id]);
            }

            $tokens = [
                'token' => JWTAuth::fromUser($user),
                'refresh_token' => TokenHelper::generateRefreshToken($user),
            ];

            $this->mainRepository->create([
                'users' => $user->id,
                'refresh_token' => $tokens['refresh_token'],
                'previous_refresh_token' => $refreshToken,
                'rotated_at' => $rotatedAt,
            ]);

            return $tokens;
        });

        // Outside the transaction, so the revocation is never rolled back.
        if ($tokens === null) {
            $this->rejectReusedToken($user, $tokenVersion);
        }

        if ($tokens === false) {
            // The credentials changed mid-refresh: the consumed session stays consumed.
            throw new SessionException('Invalid refresh token');
        }

        TokenHelper::invalidate($refreshToken);
        $this->invalidateOwnAccessToken($user, $accessToken);

        return $tokens;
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
    private function rejectReusedToken(User $user, int $tokenVersion): never
    {
        // A credential change can land between the version check and here: it drops this
        // session and the next login stores a new one. The missing row is then not reuse, and
        // revoking would sign out that new session. So the version is read again under the
        // users row lock, which credential changes, resets and session creation (create())
        // all take: either the change has not committed yet (and will drop every session
        // itself), or it has, the version differs, and nothing is revoked.
        $revoked = DB::transaction(function () use ($user, $tokenVersion) {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->value('token_version');

            if ((int) $current !== $tokenVersion) {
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
