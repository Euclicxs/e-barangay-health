<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class ReportsApiTest extends TestCase
{
    private ?Cookie $sessionCookie = null;

    private string $csrfToken = '';

    private int $purokA;

    private int $purokB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->seedReportsData();
    }

    public function test_reports_endpoints_require_authentication(): void
    {
        $this->getJson('/api/analytics/overview')->assertStatus(401);
        $this->getJson('/api/reports/patients')->assertStatus(401);
    }

    public function test_admin_receives_database_backed_analytics_and_reports(): void
    {
        $this->login($this->createUser('reports-admin', 'admin'));

        $overview = $this->apiGet('/api/analytics/overview')->assertOk();
        $this->assertSame(3, $overview->json('data.totals.children'));
        $this->assertSame(2, $overview->json('data.totals.maternal_records'));
        $this->assertSame(16, $overview->json('data.totals.immunization_records'));
        $this->assertSame(1, $overview->json('data.totals.animal_bite_cases'));
        $this->assertSame(3, $overview->json('data.totals.referrals'));

        $puroks = $this->apiGet('/api/analytics/puroks')->assertOk();
        $this->assertCount(2, $puroks->json('data.puroks'));
        $this->assertSame('Purok A', $puroks->json('data.puroks.0.name'));

        $immunization = $this->apiGet('/api/analytics/immunization')->assertOk();
        $this->assertSame(1, $immunization->json('data.status.overdue'));
        $this->assertSame(2, $immunization->json('data.coverage.0.eligible_children'));
        $this->assertSame(1, $immunization->json('data.coverage.0.fully_covered_children'));
        $this->assertSame(1, $immunization->json('data.coverage.1.fully_covered_children'));

        $maternal = $this->apiGet('/api/analytics/maternal')->assertOk();
        $this->assertSame(1, $maternal->json('data.status.overdue'));
        $this->assertSame(1, $maternal->json('data.status.completed'));

        $bites = $this->apiGet('/api/analytics/animal-bite')->assertOk();
        $statuses = collect($bites->json('data.referral_status'))->keyBy('status');
        $this->assertSame(1, $statuses['Pending']['count']);
        $this->assertSame(1, $statuses['Received']['count']);
        $this->assertSame(1, $statuses['Unspecified']['count']);

        $report = $this->apiGet('/api/reports/patients')->assertOk();
        $this->assertSame('Patient Report', $report->json('data.title'));
        $this->assertCount(5, $report->json('data.rows'));

        $referrals = $this->apiGet('/api/reports/referrals')->assertOk();
        $this->assertCount(3, $referrals->json('data.rows'));
    }

    public function test_bhw_is_scoped_to_assigned_puroks_and_cannot_request_another_purok(): void
    {
        $bhw = $this->createUser('reports-bhw', 'bhw');
        DB::table('bhw_puroks')->insert(['bhw_id' => $bhw->id, 'purok_id' => $this->purokA]);
        $this->login($bhw);

        $overview = $this->apiGet('/api/analytics/overview')->assertOk();
        $this->assertSame(2, $overview->json('data.totals.children'));

        $puroks = $this->apiGet('/api/analytics/puroks')->assertOk();
        $this->assertCount(1, $puroks->json('data.puroks'));
        $this->assertSame($this->purokA, $puroks->json('data.puroks.0.id'));

        $this->apiGet('/api/analytics/overview?purok_id='.$this->purokB)->assertStatus(403);
        $this->apiGet('/api/reports/patients?purok_id='.$this->purokB)->assertStatus(403);

        $report = $this->apiGet('/api/reports/patients')->assertOk();
        $this->assertCount(3, $report->json('data.rows'));
    }

    public function test_drilldown_returns_child_level_vaccination_details(): void
    {
        $this->login($this->createUser('reports-admin-drilldown', 'admin'));

        $response = $this->apiGet('/api/analytics/drilldown?dimension=immunization_coverage&key='.$this->purokA)->assertOk();

        $this->assertSame(2, $response->json('data.summary.0.value'));
        $this->assertSame(1, $response->json('data.summary.1.value'));
        $this->assertSame(1, $response->json('data.summary.2.value'));
        $this->assertSame('Fully covered', $response->json('data.rows.0.coverage_status'));
        $this->assertSame('Partially covered', $response->json('data.rows.1.coverage_status'));
        $this->assertStringContainsString('MCV2', $response->json('data.rows.1.missing_vaccines'));
    }

    public function test_custom_ranges_are_validated_and_receiving_role_is_forbidden(): void
    {
        $this->login($this->createUser('reports-admin-range', 'admin'));

        $this->apiGet('/api/analytics/overview?period=custom&start_date=2026-01-01')->assertStatus(422);
        $this->apiGet('/api/analytics/overview?period=custom&start_date=2026-02-01&end_date=2026-01-01')->assertStatus(422);
        $this->apiGet('/api/analytics/overview?period=custom&start_date=2026-01-01&end_date=2026-12-31')->assertOk();

        $this->login($this->createUser('reports-receiving', 'receiving'));
        $this->apiGet('/api/analytics/overview')->assertStatus(403);
    }

    private function seedReportsData(): void
    {
        $this->purokA = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-a',
            'name' => 'Purok A',
            'households' => 10,
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00',
        ]);
        $this->purokB = DB::table('puroks')->insertGetId([
            'purok_key' => 'purok-b',
            'name' => 'Purok B',
            'households' => 8,
            'status' => 'active',
            'created_at' => '2026-01-01 00:00:00',
        ]);

        $childA1 = $this->createPatient('CHILD-A1', 'Child Alpha', 'Child', $this->purokA);
        $childA2 = $this->createPatient('CHILD-A2', 'Child Beta', 'Child', $this->purokA);
        $childB1 = $this->createPatient('CHILD-B1', 'Child Gamma', 'Child', $this->purokB);
        $motherA = $this->createPatient('MOTHER-A1', 'Mother Alpha', 'Mother', $this->purokA);
        $motherB = $this->createPatient('MOTHER-B1', 'Mother Beta', 'Mother', $this->purokB);

        $childA1Id = $this->createChild($childA1, $this->purokA, '2026-02-01');
        $childA2Id = $this->createChild($childA2, $this->purokA, '2026-02-02');
        $childB1Id = $this->createChild($childB1, $this->purokB, '2026-02-03');

        foreach (['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'] as $vaccine) {
            DB::table('immunization_records')->insert([
                'child_id' => $childA1Id,
                'vaccine' => $vaccine,
                'dose' => 1,
                'scheduled_date' => '2026-03-01',
                'administered_date' => '2026-03-01',
                'status' => 'administered',
                'created_at' => '2026-03-01 00:00:00',
            ]);
            DB::table('immunization_records')->insert([
                'child_id' => $childB1Id,
                'vaccine' => $vaccine,
                'dose' => 1,
                'scheduled_date' => '2026-03-01',
                'administered_date' => '2026-03-01',
                'status' => 'administered',
                'created_at' => '2026-03-01 00:00:00',
            ]);
        }

        DB::table('immunization_records')->insert([
            'child_id' => $childA2Id,
            'vaccine' => 'BCG',
            'dose' => 1,
            'scheduled_date' => '2026-03-01',
            'administered_date' => '2026-03-01',
            'status' => 'administered',
            'created_at' => '2026-03-01 00:00:00',
        ]);
        DB::table('immunization_records')->insert([
            'child_id' => $childA2Id,
            'vaccine' => 'OPV',
            'dose' => 1,
            'scheduled_date' => '2026-04-01',
            'administered_date' => null,
            'status' => 'scheduled',
            'created_at' => '2026-03-01 00:00:00',
        ]);

        $maternalAId = DB::table('maternal_records')->insertGetId([
            'patient_id' => $motherA,
            'maternal_code' => 'MAT-A1',
            'purok_id' => $this->purokA,
            'last_visit_date' => '2026-05-01',
            'next_visit_date' => '2026-06-01',
            'status' => 'Pending',
            'created_at' => '2026-02-01 00:00:00',
        ]);
        $maternalBId = DB::table('maternal_records')->insertGetId([
            'patient_id' => $motherB,
            'maternal_code' => 'MAT-B1',
            'purok_id' => $this->purokB,
            'last_visit_date' => '2026-05-01',
            'next_visit_date' => '2026-12-01',
            'status' => 'Completed',
            'created_at' => '2026-02-01 00:00:00',
        ]);

        DB::table('prenatal_visits')->insert([
            'maternal_record_id' => $maternalAId,
            'visit_date' => '2026-05-01',
            'bp_systolic' => 120,
            'bp_diastolic' => 80,
            'tt_dose' => 2,
            'iron' => 1,
        ]);
        DB::table('prenatal_visits')->insert([
            'maternal_record_id' => $maternalBId,
            'visit_date' => '2026-05-02',
            'bp_systolic' => 118,
            'bp_diastolic' => 76,
            'tt_dose' => 1,
            'iron' => 0,
        ]);

        DB::table('bp_records')->insert([
            'patient_id' => $motherA,
            'reading_date' => '2026-05-10',
            'systolic' => 150,
            'diastolic' => 95,
            'pulse' => 80,
        ]);

        DB::table('animal_bite_cases')->insert([
            'patient_id' => $childA1,
            'purok_id' => $this->purokA,
            'bite_date' => '2026-06-01',
            'animal_type' => 'Dog',
            'case_status' => 'Referred',
            'next_pep_date' => '2026-06-04',
        ]);

        DB::table('referrals')->insert([
            'patient_id' => $childA1,
            'purok_id' => $this->purokA,
            'referral_code' => 'REF-A1',
            'patient_type' => 'Child',
            'refer_date' => '2026-06-01',
            'facility' => 'Municipal Health Office',
            'reason' => 'Animal bite',
            'referral_status' => 'Pending',
        ]);
        DB::table('referrals')->insert([
            'patient_id' => $childB1,
            'purok_id' => $this->purokB,
            'referral_code' => 'REF-B1',
            'patient_type' => 'Child',
            'refer_date' => '2026-06-02',
            'facility' => 'Municipal Health Office',
            'reason' => 'Follow-up',
            'referral_status' => 'Received',
        ]);
        DB::table('referrals')->insert([
            'patient_id' => $childA2,
            'purok_id' => $this->purokA,
            'referral_code' => 'REF-A2',
            'patient_type' => 'Child',
            'refer_date' => '2026-06-03',
            'facility' => 'Municipal Health Office',
            'reason' => 'Follow-up',
            'referral_status' => null,
        ]);

        DB::table('follow_up_records')->insert([
            'patient_id' => $motherA,
            'purok_id' => $this->purokA,
            'category' => 'Maternal',
            'follow_up_date' => '2026-06-01',
            'reason' => 'Overdue prenatal visit',
            'status' => 'Scheduled',
        ]);
    }

    private function createPatient(string $code, string $name, string $type, int $purokId): int
    {
        return DB::table('patients')->insertGetId([
            'patient_code' => $code,
            'full_name' => $name,
            'patient_type' => $type,
            'sex' => 'Female',
            'birth_date' => '1995-01-01',
            'contact' => 'TEST-CONTACT',
            'address' => 'Purok address',
            'purok_id' => $purokId,
            'created_at' => '2026-01-15 00:00:00',
        ]);
    }

    private function createChild(int $patientId, int $purokId, string $createdAt): int
    {
        return DB::table('children')->insertGetId([
            'patient_id' => $patientId,
            'purok_id' => $purokId,
            'birth_date' => '2025-01-01',
            'sex' => 'Female',
            'next_visit_date' => '2026-12-01',
            'created_at' => $createdAt,
        ]);
    }

    private function createUser(string $username, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password_hash' => Hash::make('test-password'),
            'role' => $role,
            'first_name' => 'Reports',
            'last_name' => ucfirst($role),
            'status' => 'active',
            'must_change_password' => false,
        ]);
        $user->save();

        return $user;
    }

    private function login(User $user): void
    {
        $response = $this->postJson('/api/auth/login', [
            'username' => $user->username,
            'password' => 'test-password',
        ])->assertOk();

        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertInstanceOf(Cookie::class, $cookie);

        $me = $this->withCredentials()
            ->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->sessionCookie = $cookie;
        $this->csrfToken = (string) $me->json('data.csrf');
    }

    private function apiGet(string $uri): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->sessionCookie->getName(), $this->sessionCookie->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->getJson($uri);
    }

    private function createSchema(): void
    {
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
            $table->string('status', 16)->default('active');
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
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('puroks', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('purok_key', 64)->unique();
            $table->string('name', 120);
            $table->unsignedInteger('households')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamps();
        });
        Schema::create('bhw_puroks', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('bhw_id');
            $table->unsignedInteger('purok_id');
        });
        Schema::create('patients', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('patient_code', 32)->unique();
            $table->string('full_name', 191);
            $table->string('sex', 16)->nullable();
            $table->string('patient_type', 40)->default('General');
            $table->date('birth_date')->nullable();
            $table->string('contact', 30)->nullable();
            $table->string('address', 255)->nullable();
            $table->unsignedInteger('purok_id')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('children', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->date('birth_date')->nullable();
            $table->string('sex', 16)->nullable();
            $table->date('next_visit_date')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('immunization_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('child_id');
            $table->string('vaccine', 40);
            $table->unsignedInteger('dose')->nullable();
            $table->date('scheduled_date')->nullable();
            $table->date('administered_date')->nullable();
            $table->string('status', 20);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
        Schema::create('maternal_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->string('maternal_code', 32);
            $table->unsignedInteger('purok_id');
            $table->date('last_visit_date')->nullable();
            $table->date('next_visit_date')->nullable();
            $table->string('status', 40)->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('prenatal_visits', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('maternal_record_id');
            $table->date('visit_date')->nullable();
            $table->decimal('weight_kg', 6, 2)->nullable();
            $table->integer('bp_systolic')->nullable();
            $table->integer('bp_diastolic')->nullable();
            $table->integer('pulse_rate')->nullable();
            $table->decimal('temperature_c', 4, 1)->nullable();
            $table->integer('tt_dose')->nullable();
            $table->boolean('iron')->default(false);
        });
        Schema::create('bp_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->date('reading_date')->nullable();
            $table->integer('systolic')->nullable();
            $table->integer('diastolic')->nullable();
            $table->integer('pulse')->nullable();
            $table->string('notes', 255)->nullable();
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
            $table->string('case_status', 20)->nullable();
            $table->string('referred_to', 255)->nullable();
            $table->string('reason_for_referral', 255)->nullable();
            $table->unsignedInteger('referred_by_user_id')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('referrals', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->unsignedInteger('animal_bite_id')->nullable();
            $table->string('referral_code', 32);
            $table->string('patient_type', 40)->nullable();
            $table->date('refer_date')->nullable();
            $table->string('facility', 255)->nullable();
            $table->string('reason', 255)->nullable();
            $table->string('referral_status', 30)->nullable();
            $table->date('received_date')->nullable();
            $table->date('completed_date')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('follow_up_records', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->unsignedInteger('bhw_id')->nullable();
            $table->string('category', 30)->nullable();
            $table->string('reason', 255)->nullable();
            $table->date('follow_up_date')->nullable();
            $table->string('action_taken', 255)->nullable();
            $table->string('outcome', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->nullable();
            $table->timestamps();
        });
    }
}
