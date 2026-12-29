<?php

namespace Tests\Feature\Api;

use App\Exceptions\FamilyConflictException;
use App\Exceptions\FamilyException;
use App\Exceptions\FamilyRotationException;
use App\Helpers\EncryptionHelper;
use App\Helpers\InviteTotp;
use App\Helpers\OtpAttempts;
use App\Models\FamilyAuditLog;
use App\Models\FamilyMember;
use App\Models\User;
use App\Repositories\FamilyMember\FamilyMemberRepository;
use App\Repositories\Redis\RedisRepository;
use App\Services\Family\FamilyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\BuildsFamilies;
use Tests\Concerns\CryptoFixtures;
use Tests\TestCase;

/**
 * Time-based family invitations (docs/encryption.md §9.3): a QR and a typed code that change every
 * 30 seconds, a sealed preview, and the unseal key handed only to the member who joins.
 */
class FamilyInviteTotpTest extends TestCase
{
    use BuildsFamilies, RefreshDatabase;
    use CryptoFixtures;

    private string $inviteSecret;

    private string $unsealKey;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFamily();
        $this->inviteSecret = random_bytes(32);
        $this->unsealKey = random_bytes(32);
    }

    /**
     * RFC 6238 Appendix B (SHA-256, 8 digits): the code keeps the RFC's HMAC and dynamic offset and
     * takes 40 bits instead of 31, so its top 32 bits give back the RFC's 8-digit value.
     */
    public function test_codes_follow_the_rfc_6238_hmac_and_truncation(): void
    {
        $seed = '12345678901234567890123456789012';

        foreach ([59 => 46119246, 1111111109 => 68084774, 1111111111 => 67062674, 1234567890 => 91819424, 2000000000 => 90698825, 20000000000 => 77737706] as $time => $expected) {
            $code = InviteTotp::code($seed, InviteTotp::step($time));

            $value = 0;
            foreach (str_split($code) as $char) {
                $value = ($value << 5) | strpos(InviteTotp::ALPHABET, $char);
            }

            $this->assertSame($expected, (($value >> 8) & 0x7FFFFFFF) % 100000000, "T = {$time}");
        }
    }

    public function test_typed_codes_are_normalized(): void
    {
        $this->assertSame('1100ABCD', InviteTotp::normalize(' il-o0 abcd '));
        $this->assertNull(InviteTotp::normalize('ABCDEFG'));
        $this->assertNull(InviteTotp::normalize('ABCDEFGU'));
        $this->assertNull(InviteTotp::normalize(12345678));
    }

    public function test_a_member_joins_with_the_current_code_and_gets_the_unseal_key(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.key_status', 'pending')
            ->assertJsonPath('data.unseal_key', base64_encode($this->unsealKey));

        // One person per invitation: the next one finds nothing.
        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_a_typed_code_alone_finds_its_invitation(): void
    {
        $this->invite();
        $code = $this->currentCode();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['code' => strtolower(substr($code, 0, 4).'-'.substr($code, 4))])
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.unseal_key', base64_encode($this->unsealKey));
    }

    public function test_a_code_from_an_earlier_window_is_refused(): void
    {
        $invitationId = $this->invite();
        $stale = InviteTotp::code($this->totpSeed(), InviteTotp::step(now()->getTimestamp()) - 3);

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $stale])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Join code not valid');
    }

    public function test_a_time_based_invitation_needs_a_code(): void
    {
        $invitationId = $this->invite();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'family_id' => $this->family->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'A join code is required for this invitation');
    }

    public function test_without_a_current_code_the_join_learns_nothing_about_a_rotation(): void
    {
        $invitationId = $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();
        $joiner = $this->createUser();

        // No 423 and no rotation deadline: the request is answered as a join with a wrong code.
        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => 'AAAAAAAA'])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Join code not valid');

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(423);
    }

    public function test_a_failed_publication_leaves_the_invitation_id_free(): void
    {
        $invitationId = (string) Str::uuid();

        // The audit insert fails after the invitation was published in Redis.
        $this->failAuditInserts(function () use ($invitationId) {
            $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
                ->assertStatus(500);
        });

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId);
    }

    /**
     * A failed top-level commit can leave the driver's transaction open while Laravel already counts
     * level 0 (SQLite, SQLITE_BUSY): the outcome is unknown, so no restore reads the open transaction.
     */
    public function test_an_open_driver_transaction_after_a_failed_commit_restores_nothing(): void
    {
        $connection = DB::connection();
        $level = new \ReflectionProperty($connection, 'transactions');
        $saved = $level->getValue($connection);
        $this->assertTrue($connection->getPdo()->inTransaction());

        $service = app(FamilyService::class);
        $membershipIsActive = new \ReflectionMethod($service, 'membershipIsActive');

        try {
            $level->setValue($connection, 0);
            $this->assertNull($membershipIsActive->invoke($service, $this->member->id, $this->family->id));
        } finally {
            $level->setValue($connection, $saved);
        }

        $this->assertTrue($membershipIsActive->invoke($service, $this->member->id, $this->family->id));
    }

    /** The generation bump fails: it runs before the id and the payload are written, so nothing is taken. */
    public function test_a_publication_failing_on_the_generation_reserves_no_id(): void
    {
        $invitationId = (string) Str::uuid();
        $generationKey = "family-invitation-gen:{$this->family->id}";
        Redis::set($generationKey, 'not a number');

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertStatus(500);

        $this->assertSame(0, (int) Redis::exists("family-invitation-id:{$invitationId}"));
        $this->assertSame(0, (int) Redis::exists("family-invitation:{$this->family->id}"));

        Redis::del($generationKey);
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId);
    }

    /** A wrong guess whose invitation a join consumed meanwhile counts nothing and is told it is gone. */
    public function test_a_wrong_guess_racing_a_claim_counts_nothing(): void
    {
        $this->invite();
        $key = "family-invitation:{$this->family->id}";
        $stored = (string) Redis::get($key);
        $slot = OtpAttempts::reserve(app(RedisRepository::class), $key, $stored);
        Redis::del($key);

        $service = app(FamilyService::class);

        try {
            (new \ReflectionMethod($service, 'refuseWrongCode'))->invoke($service, $key, $stored, $slot);
            $this->fail('A wrong guess was not refused.');
        } catch (FamilyException $e) {
            $this->assertSame('Family invitation not found', $e->getMessage());
        }

        $this->assertSame(0, (int) Redis::exists(OtpAttempts::key($key, $stored, 'wrong')));
    }

    /** The publish script fails on its first read: nothing of the attempt, the id included, is taken. */
    public function test_a_publication_failing_inside_the_script_reserves_no_id(): void
    {
        $invitationId = (string) Str::uuid();
        $invitationKey = "family-invitation:{$this->family->id}";
        Redis::rpush($invitationKey, 'not a string');

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertStatus(500);

        $this->assertSame(0, (int) Redis::exists("family-invitation-id:{$invitationId}"));

        Redis::del($invitationKey);
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId);
    }

    public function test_a_join_that_fails_to_record_keeps_the_invitation(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $this->failAuditInserts(function () use ($joiner, $invitationId) {
            $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
                ->assertStatus(500);
        });

        $this->assertDatabaseMissing('family_members', ['family' => $this->family->id, 'user' => $joiner->id]);

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertOk();
    }

    /** Whoever asks, a wrong code is answered first and spends an attempt: no status tells guesses apart for free. */
    public function test_wrong_codes_from_a_current_member_still_spend_the_attempts(): void
    {
        $invitationId = $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->asUser($this->member)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => 'AAAAAAAA'])
                ->assertStatus(400)
                ->assertJsonPath('message', $attempt < 5 ? 'Join code not valid' : 'Too many invalid join codes, ask for a new invitation');
        }

        $this->asUser($this->owner)->deleteJson("/api/family/{$this->family->id}/rotation")->assertOk();
        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400);
    }

    /** Without the route's lock (the code turned valid after the route looked): the service still gates. */
    public function test_a_join_with_a_valid_code_is_refused_during_a_rotation_by_the_service_itself(): void
    {
        $invitationId = $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();
        $joiner = $this->createUser();

        try {
            app(FamilyService::class)->responseInvitation(['invitation_id' => $invitationId, 'code' => $this->currentCode()], $this->tokenFor($joiner));
            $this->fail('A join went through during a rotation.');
        } catch (FamilyRotationException $e) {
            $this->assertSame(423, $e->status);
        }

        $this->asUser($this->owner)->deleteJson("/api/family/{$this->family->id}/rotation")->assertOk();
        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])->assertOk();
    }

    public function test_a_join_rolled_back_after_the_claim_gives_the_invitation_back(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $this->rolledBack(fn () => app(FamilyService::class)->responseInvitation(
            ['invitation_id' => $invitationId, 'code' => $this->currentCode()],
            $this->tokenFor($joiner),
        ));

        $this->assertDatabaseMissing('family_members', ['family' => $this->family->id, 'user' => $joiner->id]);
        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])->assertOk();
    }

    /** A departure that lands between the claim and the rollback keeps the invitation cancelled. */
    public function test_a_rolled_back_join_does_not_bring_back_an_invitation_a_departure_cancelled(): void
    {
        $invitationId = $this->invite();
        $joiner = $this->createUser();

        $ownerToken = $this->tokenFor($this->owner);
        $joinerToken = $this->tokenFor($joiner);

        $this->rolledBack(function () use ($invitationId, $joinerToken, $ownerToken) {
            // Registered first, so it runs after the join's writes are rolled back and before the
            // join's restore callback (rollback callbacks run in registration order): a real departure,
            // outside the rolled-back transaction, landing exactly in that window.
            DB::transaction(fn () => DB::afterRollBack(
                fn () => app(FamilyService::class)->revokeMember($this->family->id, $this->member->id, $ownerToken)
            ));

            app(FamilyService::class)->responseInvitation(['invitation_id' => $invitationId, 'code' => $this->currentCode()], $joinerToken);
        });

        $this->assertDatabaseHas('family_members', ['family' => $this->family->id, 'user' => $this->member->id, 'status' => 'Revoked']);

        $this->asUser($joiner)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_the_invitation_id_stays_reserved_until_the_join_commits(): void
    {
        $invitationId = $this->invite();
        $other = $this->createFamily($otherAdmin = $this->createUser());

        $this->rolledBack(function () use ($invitationId, $other, $otherAdmin) {
            app(FamilyService::class)->responseInvitation(['invitation_id' => $invitationId, 'code' => $this->currentCode()], $this->tokenFor($this->createUser()));

            try {
                app(FamilyService::class)->inviteMember($other->id, $this->tokenFor($otherAdmin), $this->inviteBody($invitationId));
                $this->fail('Another family took the id of an invitation a join had not committed yet.');
            } catch (FamilyConflictException $e) {
                $this->assertSame('invitation_id_taken', $e->data['reason']);
            }
        });

        $this->asUser($this->createUser())->getJson("/api/family/invite/{$invitationId}/preview")->assertOk();
    }

    public function test_a_failed_replacement_puts_the_previous_invitation_back(): void
    {
        $first = $this->invite();
        $second = (string) Str::uuid();

        $this->failAuditInserts(function () use ($second) {
            $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($second))
                ->assertStatus(500);
        });

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $first, 'code' => $this->currentCode()])
            ->assertOk();
    }

    /**
     * Requests that read the invitation before its budget ran out (concurrent guesses) still each take
     * an attempt before their code is compared: past the budget even a right code learns nothing.
     */
    public function test_past_the_attempt_budget_a_right_code_learns_nothing_about_a_rotation(): void
    {
        $invitationId = $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/rotation", ['key_version' => 2])->assertOk();

        // Five guesses in flight: every slot is taken, none answered yet, the invitation still stored.
        $key = "family-invitation:{$this->family->id}";
        $stored = (string) Redis::get($key);
        for ($i = 0; $i < OtpAttempts::MAX_FAILURES; $i++) {
            OtpAttempts::reserve(app(RedisRepository::class), $key, $stored);
        }

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Too many invalid join codes, ask for a new invitation');
    }

    /** A rollback callback runs even when a commit's outcome is unknown: the database decides. */
    public function test_a_departure_the_database_kept_does_not_get_its_invitation_back(): void
    {
        $invitationId = $this->invite();

        $this->rolledBack(function () {
            // Runs first among the rollback callbacks: the departure turns out to be in the database.
            // Registered in a nested transaction that commits first: Laravel runs the callbacks of
            // committed children in order, ahead of the service's own (also in a child).
            DB::transaction(fn () => DB::afterRollBack(
                fn () => FamilyMember::where('family', $this->family->id)->where('user', $this->member->id)->update(['status' => 'Revoked'])
            ));

            app(FamilyService::class)->revokeMember($this->family->id, $this->member->id, $this->tokenFor($this->owner));
        });

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_a_departure_rolled_back_keeps_the_invitation(): void
    {
        $invitationId = $this->invite();

        $this->rolledBack(fn () => app(FamilyService::class)->revokeMember($this->family->id, $this->member->id, $this->tokenFor($this->owner)));

        $this->assertDatabaseHas('family_members', ['family' => $this->family->id, 'user' => $this->member->id, 'status' => 'Active']);
        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])->assertOk();
    }

    public function test_an_invitation_rolled_back_is_withdrawn_and_its_id_freed(): void
    {
        $invitationId = (string) Str::uuid();

        $this->rolledBack(fn () => app(FamilyService::class)->inviteMember($this->family->id, $this->tokenFor($this->owner), $this->inviteBody($invitationId)));

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))->assertOk();
    }

    public function test_an_admin_demoted_after_the_route_check_cannot_invite(): void
    {
        try {
            app(FamilyService::class)->inviteMember($this->family->id, $this->tokenFor($this->member), $this->inviteBody((string) Str::uuid()));
            $this->fail('A non-admin published an invitation.');
        } catch (FamilyException $e) {
            $this->assertSame(403, $e->getCode());
        }
    }

    public function test_an_admin_demoted_after_the_route_check_cannot_promote(): void
    {
        try {
            app(FamilyService::class)->grantAdmin($this->family->id, $this->member->id, $this->tokenFor($this->member));
            $this->fail('A non-admin granted admin access.');
        } catch (FamilyException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $this->assertFalse(app(FamilyMemberRepository::class)->isHasAdmin($this->member->id, $this->family->id));
    }

    /** Wrong guesses made before a right code that was rolled back still count toward the budget. */
    public function test_a_restored_invitation_keeps_its_earlier_wrong_guesses(): void
    {
        $invitationId = $this->invite();
        $guesser = $this->createUser();
        $wrong = $this->currentCode() === 'AAAAAAAA' ? 'BBBBBBBB' : 'AAAAAAAA';

        for ($i = 0; $i < 2; $i++) {
            $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])->assertStatus(400);
        }

        $this->rolledBack(fn () => app(FamilyService::class)->responseInvitation(
            ['invitation_id' => $invitationId, 'code' => $this->currentCode()],
            $this->tokenFor($this->createUser()),
        ));

        for ($i = 0; $i < 2; $i++) {
            $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
                ->assertJsonPath('message', 'Join code not valid');
        }

        $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
            ->assertJsonPath('message', 'Too many invalid join codes, ask for a new invitation');
    }

    /** A guess still in flight (it may well be right) is not restored as a wrong one. */
    public function test_a_restored_invitation_does_not_count_guesses_in_flight_as_wrong(): void
    {
        $invitationId = $this->invite();
        $guesser = $this->createUser();
        $wrong = $this->currentCode() === 'AAAAAAAA' ? 'BBBBBBBB' : 'AAAAAAAA';

        $key = "family-invitation:{$this->family->id}";
        OtpAttempts::reserve(app(RedisRepository::class), $key, (string) Redis::get($key));

        $this->rolledBack(fn () => app(FamilyService::class)->responseInvitation(
            ['invitation_id' => $invitationId, 'code' => $this->currentCode()],
            $this->tokenFor($this->createUser()),
        ));

        for ($i = 1; $i < OtpAttempts::MAX_FAILURES; $i++) {
            $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
                ->assertJsonPath('message', 'Join code not valid');
        }

        $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
            ->assertJsonPath('message', 'Too many invalid join codes, ask for a new invitation');
    }

    /** An invitation issued (and used up) after a join took the old one keeps the old one from coming back. */
    public function test_a_rolled_back_join_does_not_bring_back_an_invitation_a_newer_one_replaced(): void
    {
        $invitationId = $this->invite();

        $this->rolledBack(function () use ($invitationId) {
            app(FamilyService::class)->responseInvitation(['invitation_id' => $invitationId, 'code' => $this->currentCode()], $this->tokenFor($this->createUser()));

            app(FamilyService::class)->inviteMember($this->family->id, $this->tokenFor($this->owner), $this->inviteBody((string) Str::uuid()));
            // The newer invitation is used up before the rollback: the family slot is empty again.
            Redis::del("family-invitation:{$this->family->id}");
        });

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_the_invitation_generation_never_expires(): void
    {
        $this->invite();
        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/member/{$this->member->id}/revoke")->assertOk();

        $this->assertSame(-1, (int) Redis::ttl("family-invitation-gen:{$this->family->id}"));
    }

    public function test_five_wrong_codes_burn_the_invitation(): void
    {
        $invitationId = $this->invite();
        $guesser = $this->createUser();
        $wrong = $this->currentCode() === 'AAAAAAAA' ? 'BBBBBBBB' : 'AAAAAAAA';

        for ($i = 1; $i < 5; $i++) {
            $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
                ->assertStatus(400)
                ->assertJsonPath('message', 'Join code not valid');
        }

        $this->asUser($guesser)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $wrong])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Too many invalid join codes, ask for a new invitation');

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Family invitation not found');
    }

    public function test_the_preview_is_sealed_and_lives_as_long_as_the_invitation(): void
    {
        $invitationId = $this->invite();
        $viewer = $this->createUser();

        $preview = $this->asUser($viewer)->getJson("/api/family/invite/{$invitationId}/preview")
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id)
            ->assertJsonPath('data.member_count', 2)
            ->json('data');

        $this->assertSame('{"family":"Keluarga","inviter":"Ayah"}', EncryptionHelper::aesGcmDecrypt(
            $preview['sealed_preview'],
            InviteTotp::previewKey($this->inviteSecret),
            InviteTotp::aad('preview', $invitationId),
        ));

        $this->asUser($viewer)->postJson('/api/family/join', ['invitation_id' => $invitationId, 'code' => $this->currentCode()])->assertOk();

        $this->asUser($this->createUser())->getJson("/api/family/invite/{$invitationId}/preview")->assertNotFound();
    }

    public function test_the_first_kind_of_invitation_has_no_preview_and_no_unseal_key(): void
    {
        $invitationId = $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite")
            ->assertOk()
            ->assertJsonPath('data.time_based', false)
            ->json('data.id');

        $this->asUser($this->member)->getJson("/api/family/invite/{$invitationId}/preview")->assertNotFound();

        $this->asUser($this->createUser())->postJson('/api/family/join', ['invitation_id' => $invitationId])
            ->assertOk()
            ->assertJsonMissingPath('data.unseal_key');
    }

    public function test_an_invitation_id_cannot_be_taken_from_another_family(): void
    {
        $invitationId = $this->invite();
        $otherOwner = $this->createUser();
        $other = $this->createFamily($otherOwner);

        $this->asUser($otherOwner)->postJson("/api/family/{$other->id}/invite", $this->inviteBody($invitationId))
            ->assertStatus(409)
            ->assertJsonPath('data.reason', 'invitation_id_taken');

        // The QR still leads to the family that made it.
        $this->asUser($this->createUser())->getJson("/api/family/invite/{$invitationId}/preview")
            ->assertOk()
            ->assertJsonPath('data.family', $this->family->id);
    }

    public function test_a_time_based_invitation_needs_all_its_parts(): void
    {
        $body = $this->inviteBody((string) Str::uuid());

        foreach (['id', 'unseal_key', 'sealed_preview'] as $missing) {
            $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", array_diff_key($body, [$missing => 0]))
                ->assertStatus(400)
                ->assertJsonStructure(['data' => [$missing]]);
        }

        $this->asUser($this->owner)->postJson("/api/family/{$this->family->id}/invite", ['totp_seed' => base64_encode('short')] + $body)
            ->assertStatus(400)
            ->assertJsonStructure(['data' => ['totp_seed']]);
    }

    private function invite(?User $admin = null): string
    {
        $invitationId = (string) Str::uuid();

        $this->asUser($admin ?? $this->owner)->postJson("/api/family/{$this->family->id}/invite", $this->inviteBody($invitationId))
            ->assertOk()
            ->assertJsonPath('data.id', $invitationId)
            ->assertJsonPath('data.time_based', true);

        return $invitationId;
    }

    /** @return array{id: string, totp_seed: string, unseal_key: string, sealed_preview: string} */
    private function inviteBody(string $invitationId): array
    {
        return [
            'id' => $invitationId,
            'totp_seed' => base64_encode($this->totpSeed()),
            'unseal_key' => base64_encode($this->unsealKey),
            'sealed_preview' => EncryptionHelper::aesGcmEncrypt(
                '{"family":"Keluarga","inviter":"Ayah"}',
                InviteTotp::previewKey($this->inviteSecret),
                InviteTotp::aad('preview', $invitationId),
            ),
        ];
    }

    /** Runs $request while every family audit insert throws, as a failing database would. */
    private function failAuditInserts(callable $request): void
    {
        FamilyAuditLog::creating(fn () => throw new RuntimeException('audit insert failed'));

        try {
            $request();
        } finally {
            FamilyAuditLog::flushEventListeners();
        }
    }

    /** Runs $work in a transaction that then rolls back, as a failing write after it would. */
    private function rolledBack(callable $work): void
    {
        try {
            DB::transaction(function () use ($work) {
                $work();

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('rolled back', $e->getMessage());
        }
    }

    /**
     * Signs $user in, as asUser() does, and returns the token: JWTAuth::user() in the service reads the
     * guard's user, so the guard must hold $user for a direct service call.
     */
    private function tokenFor(User $user): string
    {
        $this->app['auth']->forgetGuards();

        foreach (['auth.driver', 'tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.provider.auth'] as $binding) {
            $this->app->forgetInstance($binding);
        }

        Facade::clearResolvedInstances();

        return $this->actingWithToken($user);
    }

    private function totpSeed(): string
    {
        return InviteTotp::seed($this->inviteSecret);
    }

    private function currentCode(): string
    {
        return InviteTotp::code($this->totpSeed(), InviteTotp::step(now()->getTimestamp()));
    }
}
