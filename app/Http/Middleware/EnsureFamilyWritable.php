<?php

namespace App\Http\Middleware;

use App\Exceptions\FamilyRotationException;
use App\Http\Resources\BaseResponse;
use App\Models\Wallet;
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
 * wallet), `input-family` (`family_id` input) or `input-wallet` (`wallet` input). Requests about
 * personal data pass untouched.
 *
 * `versioned` routes write envelopes sealed to the family key. They must send `key_version`, the
 * family key version they sealed to, which must be the stored one (`409` + `data.key_version`
 * otherwise: the client still holds a rotated-out key). The check and the write share one database
 * transaction holding the family key row in share mode, so a rotation commit cannot land between
 * them.
 */
class EnsureFamilyWritable
{
    public function __construct(private readonly FamilyRotationService $familyRotationService) {}

    /**
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next, string $source, ?string $mode = null): Response
    {
        $familyId = $this->familyId($request, $source);

        if ($familyId === null) {
            return $next($request);
        }

        if ($mode !== 'versioned') {
            try {
                $this->familyRotationService->assertWritable($familyId);
            } catch (FamilyRotationException $e) {
                return $this->refuse($e);
            }

            return $next($request);
        }

        $keyVersion = $request->input('key_version');

        if (! is_int($keyVersion) && ! (is_string($keyVersion) && ctype_digit($keyVersion))) {
            return response()->json(new BaseResponse(400, 'The key_version of the family key is required', [
                'key_version' => ['The key_version field is required for family data.'],
            ]), 400);
        }

        try {
            return DB::transaction(function () use ($familyId, $keyVersion, $request, $next) {
                $this->familyRotationService->assertWritable($familyId, (int) $keyVersion);

                return $next($request);
            });
        } catch (FamilyRotationException $e) {
            return $this->refuse($e);
        }
    }

    private function familyId(Request $request, string $source): ?string
    {
        $value = match ($source) {
            'family' => $request->route('id'),
            'input-family' => $request->input('family_id'),
            'wallet' => $this->walletFamily($request->route('id')),
            'input-wallet' => $this->walletFamily($request->input('wallet')),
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
