<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username', 64)->unique();
            $table->string('password_hash');
            $table->string('role', 32);
            $table->string('first_name', 100);
            $table->string('middle_initial', 10)->nullable();
            $table->string('last_name', 100);
            $table->string('contact', 30)->nullable();
            $table->date('dob')->nullable();
            $table->string('receiving_facility', 255)->nullable();
            $table->string('status', 16);
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_sessions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->char('session_id_hash', 64)->unique();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('last_activity_at');
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
        });

        Schema::create('login_attempts', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('username_attempted', 64);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('status', 16);
            $table->string('failure_reason', 120)->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('actor_role', 32)->nullable();
            $table->string('action', 60);
            $table->string('entity_type', 60);
            $table->unsignedInteger('entity_id')->nullable();
            $table->string('record_identifier', 128)->nullable();
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('puroks', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('purok_key', 64);
            $table->string('name', 120);
            $table->unsignedInteger('households')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->unique('purok_key');
        });

        Schema::create('bhw_puroks', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('bhw_id');
            $table->unsignedInteger('purok_id');
        });

        Schema::create('patients', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('patient_code', 32);
            $table->string('full_name', 191);
            $table->date('birth_date')->nullable();
            $table->string('sex', 16)->nullable();
            $table->string('contact', 30)->nullable();
            $table->string('address', 255)->nullable();
            $table->unsignedInteger('purok_id')->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Schema::create('children', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('guardian_patient_id')->nullable();
            $table->unsignedInteger('purok_id');
            $table->date('birth_date')->nullable();
            $table->string('sex', 16)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('contact', 30)->nullable();
            $table->date('last_visit_date')->nullable();
            $table->date('next_visit_date')->nullable();
            $table->decimal('weight_kg', 6, 2)->nullable();
            $table->decimal('height_cm', 6, 2)->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->integer('respiratory_rate')->nullable();
            $table->decimal('muac_cm', 5, 2)->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Schema::create('immunization_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('child_id');
            $table->string('vaccine', 40);
        });

        Schema::create('maternal_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->string('maternal_code', 32);
            $table->unsignedInteger('purok_id');
            $table->date('last_visit_date')->nullable();
            $table->date('next_visit_date')->nullable();
            $table->decimal('weight_kg', 6, 2)->nullable();
            $table->string('status', 40)->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Schema::create('prenatal_visits', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('maternal_record_id');
            $table->integer('bp_systolic')->nullable();
            $table->integer('bp_diastolic')->nullable();
            $table->integer('pulse_rate')->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->integer('tt_dose')->nullable();
            $table->boolean('iron')->default(false);
        });

        Schema::create('animal_bite_cases', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->date('bite_date')->nullable();
            $table->integer('age_years')->nullable();
            $table->string('animal_type', 40)->nullable();
            $table->string('animal_status', 40)->nullable();
            $table->boolean('animal_vaccinated')->default(false);
            $table->string('exposure_category', 40)->nullable();
            $table->string('wound_care', 255)->nullable();
            $table->boolean('rig_administered')->default(false);
            $table->date('next_pep_date')->nullable();
            $table->string('case_status', 40)->nullable();
            $table->string('referred_to', 255)->nullable();
            $table->string('reason_for_referral', 255)->nullable();
            $table->unsignedInteger('referred_by_user_id')->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Schema::create('pep_doses', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('animal_bite_id');
            $table->string('dose_code', 8);
        });

        Schema::create('referrals', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->string('referral_code', 32);
            $table->string('patient_type', 40)->nullable();
            $table->date('refer_date')->nullable();
            $table->string('facility', 255)->nullable();
            $table->string('reason', 255)->nullable();
            $table->string('referral_status', 40)->nullable();
            $table->date('received_date')->nullable();
            $table->date('completed_date')->nullable();
            $table->unsignedInteger('referred_by_user_id')->nullable();
            $table->dateTime('deleted_at')->nullable();
        });

        Route::get('/api/test/protected', fn () => response()->json(['ok' => true]))
            ->middleware(['web', \App\Http\Middleware\AuthenticateApiSession::class])
            ->name('api.test.protected');
    }

    public function test_login_creates_a_tracked_session_and_me_returns_user_and_csrf(): void
    {
        $user = $this->createUser();
        $purokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-1', 'name' => 'Purok 1']);
        DB::table('bhw_puroks')->insert(['bhw_id' => $user->id, 'purok_id' => $purokId]);

        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.fullName', 'Test BHW')
            ->assertJsonPath('data.mustChangePassword', false);

        $this->assertDatabaseHas('user_sessions', ['user_id' => $user->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('login_attempts', ['user_id' => $user->id, 'status' => 'success']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'login']);

        $cookie = $this->sessionCookie($login);
        $sessionId = $cookie->getValue();
        $this->assertSame(
            DB::table('user_sessions')->where('user_id', $user->id)->value('session_id_hash'),
            hash('sha256', $sessionId),
        );
        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me');
        $this->assertSame(200, $me->status(), $me->getContent());
        $me
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.assignedPuroks.0', 'purok-1');
        $this->assertSame(64, strlen($me->json('data.csrf')));
    }

    public function test_failed_login_is_recorded_and_limited_after_five_attempts(): void
    {
        $user = $this->createUser();

        $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'incorrect',
        ])->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->assertDatabaseHas('login_attempts', [
            'user_id' => $user->id,
            'status' => 'failed',
            'failure_reason' => 'bad_password',
        ]);

        DB::table('login_attempts')->insert(array_fill(0, 4, [
            'user_id' => $user->id,
            'username_attempted' => 'test-bhw',
            'ip' => '127.0.0.1',
            'status' => 'failed',
            'failure_reason' => 'bad_password',
            'created_at' => now(),
        ]));

        $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertStatus(429)
            ->assertJsonPath('error.code', 'RATE_LIMITED');
    }

    public function test_bootstrap_matches_legacy_shape_and_scopes_records_to_the_bhws_puroks(): void
    {
        $user = $this->createUser();
        $otherUser = $this->createUser(username: 'other-bhw');
        $localPurokId = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-local',
            'name' => 'Local Purok',
            'households' => 12,
        ]);
        $otherPurokId = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-other',
            'name' => 'Other Purok',
            'households' => 8,
        ]);
        DB::table('bhw_puroks')->insert([
            ['bhw_id' => $user->id, 'purok_id' => $localPurokId],
            ['bhw_id' => $otherUser->id, 'purok_id' => $otherPurokId],
        ]);

        $childPatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-CH-1',
            'full_name' => 'Local Child',
            'sex' => 'Female',
            'address' => 'Local address',
            'contact' => '09170000001',
        ]);
        $childId = DB::table('children')->insertGetId([
            'patient_id' => $childPatientId,
            'purok_id' => $localPurokId,
            'sex' => 'Female',
            'address' => 'Local address',
            'weight_kg' => 10.5,
        ]);
        DB::table('immunization_records')->insert([
            'child_id' => $childId,
            'vaccine' => 'BCG',
        ]);

        $outsidePatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-CH-2',
            'full_name' => 'Other Purok Child',
        ]);
        DB::table('children')->insert([
            'patient_id' => $outsidePatientId,
            'purok_id' => $otherPurokId,
        ]);

        $motherPatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-M-1',
            'full_name' => 'Local Mother',
            'birth_date' => '1995-03-10',
        ]);
        $maternalId = DB::table('maternal_records')->insertGetId([
            'patient_id' => $motherPatientId,
            'maternal_code' => 'M-1',
            'purok_id' => $localPurokId,
            'weight_kg' => 62.25,
        ]);
        DB::table('prenatal_visits')->insert([
            'maternal_record_id' => $maternalId,
            'bp_systolic' => 120,
            'bp_diastolic' => 80,
            'pulse_rate' => 72,
            'temperature_c' => 36.5,
            'tt_dose' => 2,
            'iron' => true,
        ]);

        $bitePatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-B-1',
            'full_name' => 'Local Bite Patient',
            'sex' => 'Male',
        ]);
        $biteId = DB::table('animal_bite_cases')->insertGetId([
            'patient_id' => $bitePatientId,
            'purok_id' => $localPurokId,
            'age_years' => 20,
            'animal_type' => 'Dog',
            'case_status' => 'On-going',
            'referred_by_user_id' => $user->id,
        ]);
        DB::table('pep_doses')->insert([
            ['animal_bite_id' => $biteId, 'dose_code' => 'D3'],
            ['animal_bite_id' => $biteId, 'dose_code' => 'D0'],
        ]);

        $referralPatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-R-1',
            'full_name' => 'Local Referral Patient',
        ]);
        DB::table('referrals')->insert([
            'patient_id' => $referralPatientId,
            'purok_id' => $localPurokId,
            'referral_code' => 'R-1',
            'patient_type' => 'Child',
            'facility' => 'Health Center',
            'referral_status' => 'Pending',
        ]);

        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);
        $response = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.user.assignedPuroks.0', 'purok-local')
            ->assertJsonPath('data.puroks.purok-local.households', 12)
            ->assertJsonPath('data.puroks.purok-local.bhws', 'Test BHW')
            ->assertJsonPath('data.admin', null)
            ->assertJsonPath('data.meta.purok_count', 1);

        $this->assertSame(['purok-local'], array_keys($response->json('data.puroks')));
        $records = $response->json('data.puroks.purok-local.records');
        $this->assertSame(
            ['Child', 'Mother', 'AnimalBite', 'Referral'],
            array_column($records, 'type'),
        );
        $this->assertSame(['BCG'], $records[0]['vaccines']);
        $this->assertSame('120/80', $records[1]['bp']);
        $this->assertTrue($records[1]['iron']);
        $this->assertSame(['D0', 'D3'], $records[2]['doses']);
        $this->assertSame('Test BHW', $records[2]['referredBy']);
        $this->assertSame('Pending', $records[3]['referralStatus']);
        $this->assertNotContains('Other Purok Child', array_column($records, 'name'));
        $this->assertSame('other-bhw', $response->json('data.users.0.id'));
        $this->assertArrayNotHasKey('password_hash', $response->json('data.users.0'));
    }

    public function test_admin_bootstrap_includes_all_puroks_and_requires_authentication(): void
    {
        DB::table('puroks')->insert([
            ['purok_key' => 'purok-a', 'name' => 'Purok A', 'households' => 1],
            ['purok_key' => 'purok-b', 'name' => 'Purok B', 'households' => 2],
        ]);

        $this->getJson('/api/bootstrap')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $admin = $this->createUser(username: 'admin-user', role: 'admin');
        $login = $this->postJson('/api/auth/login', [
            'username' => 'admin-user',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.user.id', $admin->id)
            ->assertJsonPath('data.meta.purok_count', 2)
            ->assertJsonPath('data.puroks.purok-a.id', 1)
            ->assertJsonPath('data.puroks.purok-b.id', 2)
            ->assertJsonPath('data.admin.username', 'admin');
    }

    public function test_password_change_clears_forced_change_flag_and_uses_csrf(): void
    {
        $user = $this->createUser(mustChangePassword: true);

        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);

        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();
        $csrf = $me->json('data.csrf');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/auth/change-password', [
                'current_password' => 'old-password',
                'new_password' => 'a-new-strong-password',
            ])->assertOk()
                ->assertJsonPath('data.changed', true);

        $user->refresh();
        $this->assertFalse($user->must_change_password);
        $this->assertTrue(Hash::check('a-new-strong-password', $user->password_hash));
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'change_password']);
    }

    public function test_forced_password_change_blocks_other_authenticated_routes(): void
    {
        $this->createUser(mustChangePassword: true);
        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/test/protected')
            ->assertForbidden()
            ->assertJsonPath('error.details.reason', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_idle_timeout_revokes_an_existing_session(): void
    {
        $user = $this->createUser();
        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);
        $sessionHash = DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->value('session_id_hash');

        DB::table('user_sessions')
            ->where('session_id_hash', $sessionHash)
            ->update(['last_activity_at' => now()->subSeconds(1801)]);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');

        $this->assertNotNull(
            DB::table('user_sessions')->where('session_id_hash', $sessionHash)->value('revoked_at'),
        );
    }

    public function test_logout_requires_csrf_and_revokes_the_registered_session(): void
    {
        $user = $this->createUser();
        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);
        $sessionHash = DB::table('user_sessions')->where('user_id', $user->id)->value('session_id_hash');

        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();
        $csrf = $me->json('data.csrf');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/api/auth/logout')
            ->assertForbidden();

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/auth/logout')
            ->assertOk()
            ->assertJsonPath('data.logged_out', true);

        $this->assertNotNull(DB::table('user_sessions')->where('session_id_hash', $sessionHash)->value('revoked_at'));
    }

    public function test_purok_reads_are_scoped_and_user_and_purok_writes_require_admin(): void
    {
        $bhw = $this->createUser();
        $localPurok = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-local',
            'name' => 'Local Purok',
        ]);
        $otherPurok = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-other',
            'name' => 'Other Purok',
        ]);
        DB::table('bhw_puroks')->insert([
            'bhw_id' => $bhw->id,
            'purok_id' => $localPurok,
        ]);

        $login = $this->postJson('/api/auth/login', [
            'username' => 'test-bhw',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);
        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();
        $csrf = $me->json('data.csrf');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/puroks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $localPurok)
            ->assertJsonPath('data.0.bhw_names', 'Test BHW')
            ->assertJsonPath('meta.total', 1);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/puroks/' . $otherPurok)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'FORBIDDEN');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/puroks/999')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/users')
            ->assertForbidden();

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/puroks', ['name' => 'Forbidden'])
            ->assertForbidden();
    }

    public function test_admin_can_create_update_and_delete_unlinked_puroks(): void
    {
        [$admin, $cookie, $csrf] = $this->adminSession();

        $created = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/puroks', [
                'name' => 'North Purok',
                'households' => 4,
            ])->assertCreated()
            ->assertJsonPath('data.purok_key', 'northpurok')
            ->assertJsonPath('data.households', 4);
        $purokId = $created->json('data.id');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/puroks', [
                'name' => 'Duplicate Purok',
                'purok_key' => 'northpurok',
            ])->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->putJson('/api/puroks/' . $purokId, [
                'name' => 'North Updated',
                'households' => 5,
                'status' => 'inactive',
            ])->assertOk()
            ->assertJsonPath('data.name', 'North Updated')
            ->assertJsonPath('data.households', 5)
            ->assertJsonPath('data.status', 'inactive');

        $patientId = DB::table('patients')->insertGetId([
            'patient_code' => 'P-LINKED',
            'full_name' => 'Linked Patient',
            'purok_id' => $purokId,
        ]);
        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->deleteJson('/api/puroks/' . $purokId)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE');

        DB::table('patients')->where('id', $patientId)->delete();
        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->deleteJson('/api/puroks/' . $purokId)
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'entity_type' => 'puroks',
            'action' => 'delete',
            'entity_id' => $purokId,
        ]);
    }

    public function test_admin_user_endpoints_persist_assignments_passwords_and_session_revocations(): void
    {
        [$admin, $cookie, $csrf] = $this->adminSession();
        $firstPurok = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-one',
            'name' => 'Purok One',
        ]);
        $secondPurok = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-two',
            'name' => 'Purok Two',
        ]);

        $created = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/users', [
                'firstName' => 'New',
                'lastName' => 'User',
                'assignedPuroks' => [$firstPurok],
            ])->assertCreated()
            ->assertJsonPath('data.username', 'newuser')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.assigned_puroks.0.purok_key', 'purok-one');
        $userId = $created->json('data.id');

        $userRow = DB::table('users')->where('id', $userId)->first();
        $this->assertTrue(password_verify('newuser123', $userRow->password_hash));
        $this->assertArrayNotHasKey('password_hash', $created->json('data'));

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/users', [
                'firstName' => 'New',
                'lastName' => 'User',
            ])->assertStatus(409)
            ->assertJsonPath('error.code', 'DUPLICATE');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/users', [
                'firstName' => 'Invalid',
                'lastName' => 'Assignment',
                'assignedPuroks' => [999],
            ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/users', [
                'firstName' => '漢',
                'lastName' => '字',
            ])->assertUnprocessable()
            ->assertJsonPath('error.details.username', 'A username must be provided when one cannot be generated from the name.');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/users?role=bhw&status=active&q=newuser')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $userId);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/users/999')
            ->assertNotFound();

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->putJson('/api/users/' . $userId, [
                'firstName' => 'Updated',
                'assignedPuroks' => [$secondPurok],
            ])->assertOk()
            ->assertJsonPath('data.first_name', 'Updated')
            ->assertJsonPath('data.assigned_puroks.0.purok_key', 'purok-two');

        $sessionHash = hash('sha256', 'user-session-to-revoke');
        DB::table('user_sessions')->insert([
            'user_id' => $userId,
            'session_id_hash' => $sessionHash,
            'created_at' => now(),
            'last_activity_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->putJson('/api/users/' . $userId . '/status', ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');
        $this->assertNotNull(DB::table('user_sessions')->where('session_id_hash', $sessionHash)->value('revoked_at'));

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->postJson('/api/users/' . $userId . '/reset-password', ['password' => 'replacement-password'])
            ->assertOk()
            ->assertJsonPath('data.must_change_password', true);
        $userRow = DB::table('users')->where('id', $userId)->first();
        $this->assertTrue(password_verify('replacement-password', $userRow->password_hash));

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->deleteJson('/api/users/' . $admin->id)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->withHeader('X-CSRF-Token', $csrf)
            ->deleteJson('/api/users/' . $userId)
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
        $this->assertDatabaseHas('users', [
            'id' => $userId,
            'status' => 'inactive',
        ]);
        $this->assertNotNull(DB::table('users')->where('id', $userId)->value('deleted_at'));
    }

    private function createUser(
        bool $mustChangePassword = false,
        string $username = 'test-bhw',
        string $role = 'bhw',
    ): User
    {
        $user = new User();
        $user->forceFill([
            'username' => $username,
            'password_hash' => Hash::make('old-password'),
            'role' => $role,
            'first_name' => 'Test',
            'last_name' => 'BHW',
            'status' => 'active',
            'must_change_password' => $mustChangePassword,
        ]);
        $user->save();

        return $user;
    }

    private function sessionCookie($response): Cookie
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    private function adminSession(): array
    {
        $admin = $this->createUser(username: 'admin-user', role: 'admin');
        $login = $this->postJson('/api/auth/login', [
            'username' => 'admin-user',
            'password' => 'old-password',
        ])->assertOk();
        $cookie = $this->sessionCookie($login);
        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();

        return [$admin, $cookie, $me->json('data.csrf')];
    }
}
