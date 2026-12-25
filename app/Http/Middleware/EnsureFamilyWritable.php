<?php

namespace App\Http\Middleware;

use App\Exceptions\FamilyRotationException;
use App\Exceptions\RefusedChange;
use App\Http\Resources\BaseResponse;
use App\Models\Wallet;
use App\Services\Family\FamilyService;
use App\Services\FamilyRotation\FamilyRotationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Write lock for family data during a key rotation (docs/encryption.md §9): `423` + `data.expires_at`
 * while the family's key is being rotated.
 *
 * Usage: `family.writable:{source}` or `family.writable:{source},versioned`, where the source names
 * where the family comes from: `family` (route `{id}` is the family), `wallet` (route `{id}` is a
 * wallet), `input-family` (`family_id` input), `input-wallet` (`wallet` input), `input-transfer` (the
 * family of `out.wallet` or `in.wallet`; the service refuses two families) or `invitation` (the
 * family of a valid invitation in the input; an invalid one passes untouched and the join refuses
 * it). Requests about personal data pass untouched.
 *
 * A third parameter `member` refuses (`403`) a caller who is not an active member of the family
 * before anything else is checked: routes whose family comes from the input use it.
 *
 * `versioned` routes write envelopes sealed to the family key. They must send `key_version`, the
 * family key version they sealed to, which must be the stored one (`409` + `data.key_version`
 * otherwise: the client still holds a rotated-out key). For every route the check and the write share
 * one database transaction holding the family key row (share mode for versioned writes, for update
 * otherwise), so a rotation cannot start or commit between them.
 *
 * `supersedes` routes (revoke, leave) are never refused: they drop the rotation in progress and make
 * their change in the same locked transaction, so an admin cannot stall them by starting rotations.
 * `supersedes,admin` also rechecks under that lock that the caller is still a family admin.
 */
class EnsureFamilyWritable
{
    public function __construct(
        private readonly FamilyRotationService $familyRotationService,
        private readonly FamilyService $familyService,
    ) {}

    /**
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next, string $source, ?string $mode = null, ?string $requirement = null): Response
    {
        $familyId = $this->familyId($request, $source);

        if ($familyId === null) {
            return $next($request);
        }

        // Checked before anything about the family is answered (key_version, 423, 409), so a caller
        // outside the family learns nothing about its key or a rotation in progress.
        if ($requirement === 'member' && ! $this->familyService->isHasAccess($familyId, (string) $request->bearerToken())) {
            return response()->json(new BaseResponse(403, 'You not have permission access on family!'), 403);
        }

        $keyVersion = null;

        if ($mode === 'versioned') {
            $keyVersion = $request->input('key_version');

            if (! is_int($keyVersion) && ! (is_string($keyVersion) && ctype_digit($keyVersion))) {
                return response()->json(new BaseResponse(400, 'The key_version of the family key is required', [
                    'key_version' => ['The key_version field is required for family data.'],
                ]), 400);
            }

            $keyVersion = (int) $keyVersion;
        }

        if ($mode === 'supersedes') {
            return $this->supersede($familyId, $request, $next, $requirement === 'admin');
        }

        try {
            return DB::transaction(function () use ($familyId, $keyVersion, $request, $next) {
                $this->familyRotationService->assertWritable($familyId, $keyVersion);

                return $next($request);
            });
        } catch (FamilyRotationException $e) {
            return $this->refuse($e);
        }
    }

    /**
     * Run a membership change that a rotation must not stall: drop the rotation and make the change in
     * one transaction under the family key lock. A refused change (non-2xx) rolls back, so the
     * rotation survives requests that change nothing.
     *
     * @param  Closure(Request):Response  $next
     */
    private function supersede(string $familyId, Request $request, Closure $next, bool $requiresAdmin): Response
    {
        // DB::transaction, not a hand-written begin/commit: a commit that fails then still runs the
        // rollback callbacks (an invitation a departure took is given back, FamilyService).
        try {
            return DB::transaction(function () use ($familyId, $request, $next, $requiresAdmin) {
                $this->familyRotationService->supersede($familyId);

                // Rechecked under the family key lock every supersede takes: a caller demoted by an
                // earlier revoke (which held this lock) can no longer demote anyone or drop a rotation.
                if ($requiresAdmin && ! $this->familyService->isHasAdminAccess($familyId, (string) $request->bearerToken())) {
                    throw new RefusedChange(response()->json(new BaseResponse(403, 'You not have permission admin access on family!'), 403));
                }

                $response = $next($request);

                if (! $response->isSuccessful()) {
                    throw new RefusedChange($response);
                }

                return $response;
            });
        } catch (RefusedChange $refused) {
            return $refused->response;
        }
    }

    private function familyId(Request $request, string $source): ?string
    {
        $value = match ($source) {
            'family' => $request->route('id'),
            'input-family' => $request->input('family_id'),
            'wallet' => $this->walletFamily($request->route('id')),
            'input-wallet' => $this->walletFamily($request->input('wallet')),
            'input-transfer' => $this->walletFamily($request->input('out.wallet')) ?? $this->walletFamily($request->input('in.wallet')),
            // Only a request holding a valid invitation is told about the family it leads to.
            'invitation' => $this->familyService->invitationFamily($request->only(['invitation_id', 'family_id', 'code'])),
        };

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function walletFamily(mixed $walletId): ?string
    {
        if (! is_string($walletId) || $walletId === '') {
            return null;
        }

        return Wallet::whereKey($walletId)->value('families');
    }

    private function refuse(FamilyRotationException $e): Response
    {
        return response()->json(new BaseResponse($e->status, $e->getMessage(), $e->data), $e->status);
    }
}
