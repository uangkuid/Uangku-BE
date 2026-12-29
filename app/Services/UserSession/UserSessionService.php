<?php

namespace App\Services\UserSession;

use App\Exceptions\AuthException;
use App\Exceptions\SessionException;
use App\Exceptions\SessionOwnershipException;
use App\Models\User;
use App\Models\UserSeasons;
use Illuminate\Support\Collection;
use LaravelEasyRepository\BaseService;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use SensitiveParameter;

/**
 * A session is one signed-in device. Its access and refresh tokens carry its id as `sid`, and
 * both stop working once it is signed out.
 */
interface UserSessionService extends BaseService
{
    /**
     * Open a session for a user who just proved their password, and issue its tokens. The
     * password lifts the block that too many wrong PINs put on the account.
     *
     * @param  string|null  $userAgent  names the device, see App\Helpers\DeviceLabel
     * @param  string|null  $continueRefreshToken  the refresh token this device still holds; when it
     *                                             is an active session of this user, that session
     *                                             goes on instead of a second one being added
     * @return array{token: string, refresh_token: string}
     *
     * @throws AuthException the credentials changed since the user was loaded
     */
    public function startSession(
        User $user,
        ?string $userAgent = null,
        #[SensitiveParameter] ?string $continueRefreshToken = null
    ): array;

    /**
     * Revoke one of the user's own sessions by refresh token.
     *
     * @param  User  $user  the user authenticated by the access token
     *
     * @throws JWTException bad signature, expired, or not a refresh token
     * @throws SessionOwnershipException the token belongs to another user; nothing is revoked
     * @throws SessionException revoked or unknown token
     */
    public function revokeSession(User $user, #[SensitiveParameter] string $refreshToken): void;

    /**
     * Exchange a refresh token for a new access + refresh token pair.
     *
     * The old refresh token is replaced and blacklisted; the session keeps its id. A
     * correctly signed refresh token that has no session left is treated as
     * stolen: every session of that user is revoked. A token issued before the
     * last credential change or reset (`tv` older than users.token_version) is
     * rejected and its session dropped. A token of a signed-out session is only rejected.
     *
     * @param  string|null  $accessToken  optional Bearer token, blacklisted too when it is a valid access token of the same user
     * @return array{token: string, refresh_token: string}
     *
     * @throws JWTException bad signature, expired, or not a refresh token
     * @throws SessionException unknown user, revoked, signed-out or reused token
     * @throws AuthException the account is suspended or banned
     */
    public function rotateSession(
        #[SensitiveParameter] string $refreshToken,
        #[SensitiveParameter] ?string $accessToken = null,
        ?string $userAgent = null
    ): array;

    /**
     * Whether an access token of this session may still be used. Also records that it was.
     */
    public function useSession(User $user, string $sessionId): bool;

    /**
     * The devices signed in to the account, the most recently used first.
     *
     * @return Collection<int, UserSeasons>
     */
    public function listSessions(User $user): Collection;

    /**
     * Sign one of the user's devices out: its tokens stop working and it can no longer unlock
     * with the PIN. Does nothing for an id that is not an active session of this user.
     */
    public function signOutSession(User $user, string $sessionId): void;

    /**
     * Sign out every device but this one.
     *
     * @return int how many were signed out
     */
    public function signOutOtherSessions(User $user, string $currentSessionId): int;

    /**
     * Sign out every device, for an administrator.
     *
     * @return int how many were signed out
     */
    public function signOutAllSessions(User $user): int;

    /**
     * Delete all sessions for a user, for when nothing may tell their tokens apart from
     * stolen ones.
     *
     * @return void
     */
    public function revokeAllSession(User $user);
}
