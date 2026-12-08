<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class VaccineInventoryApiTest extends TestCase
{
    private ?Cookie $sessionCookie = null;

    private string $csrfToken = '';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 10:00:00');
        $this->dropSchema();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_admin_configures_stock_and_bhw_administration_is_atomic_and_reversible(): void
    {
        $admin = $this->createUser('vaccine-admin', 'admin');
        $bhw = $this->createUser('vaccine-bhw', 'bhw');
        $purokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-1', 'name' => 'Purok 1']);
        DB::table('bhw_puroks')->insert(['bhw_id' => $bhw->id, 'purok_id' => $purokId]);
        $patientId = DB::table('patients')->insertGetId([
            'patient_code' => 'CHILD-1',
            'full_name' => 'Test Child',
        ]);
        $childId = DB::table('children')->insertGetId([
            'patient_id' => $patientId,
            'purok_id' => $purokId,
            'birth_date' => '2025-12-06',
        ]);

        $this->login($admin);
        $item = $this->apiPost('/api/vaccine-inventory/items', [
            'item_code' => 'VAX-A',
            'name' => 'Vaccine A',
            'doses_per_vial' => 10,
            'low_stock_threshold_doses' => 2,
            'safety_stock_doses' => 1,
            'wastage_allowance_pct' => 10,
        ])->assertCreated()->json('data');
        $this->apiPost('/api/vaccine-inventory/schedule-rules', [
            'inventory_item_id' => $item['id'],
            'dose_number' => 1,
            'minimum_age_days' => 300,
            'target_age_days' => 365,
            'interval_after_previous_days' => null,
            'effective_from' => '2020-01-01',
            'effective_to' => null,
        ])->assertCreated();
        $this->apiPost('/api/vaccine-inventory/schedule-rules', [
            'inventory_item_id' => $item['id'],
            'dose_number' => 2,
            'minimum_age_days' => 365,
            'target_age_days' => 395,
            'interval_after_previous_days' => 30,
            'effective_from' => '2020-01-01',
            'effective_to' => null,
        ])->assertCreated();
        $lot = $this->apiPost('/api/vaccine-inventory/lots', [
            'item_id' => $item['id'],
            'batch_code' => 'LOT-A-1',
            'received_date' => '2026-12-06',
            'expiry_date' => '2027-12-31',
            'vials_received' => 2,
            'doses_per_vial' => 10,
        ])->assertCreated()->json('data');
        $this->apiPost('/api/vaccine-inventory/lots/'.$lot['id'].'/movements', [
            'movement_type' => 'wasted',
            'quantity_doses' => 3,
            'moved_date' => '2026-12-06',
            'notes' => 'Open-vial wastage',
        ])->assertCreated();

        $this->login($bhw);
        $this->apiPost('/api/vaccine-inventory/items', [
            'item_code' => 'NOT-ALLOWED',
            'name' => 'No permission',
            'doses_per_vial' => 1,
        ])->assertForbidden();

        $administered = $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $childId,
            'item_id' => $item['id'],
            'inventory_lot_id' => $lot['id'],
            'dose' => 1,
            'scheduled_date' => '2026-12-06',
            'administered_date' => '2026-12-06',
        ])->assertCreated()->json('data');
        $recordId = $administered['id'];
        self::assertSame(16.0, (float) DB::table('inventory_lots')->where('id', $lot['id'])->value('on_hand_units'));
        self::assertSame(2.0, (float) DB::table('inventory_movements')->where('item_id', $item['id'])->where('movement_type', 'received')->value('package_quantity'));

        $report = $this->apiGet('/api/vaccine-inventory?month=2026-12')
            ->assertOk()
            ->json('data.vaccines.0');
        self::assertSame(1, $report['eligible_children']);
        self::assertSame(1, $report['vaccinated_children']);
        self::assertSame(1, $report['doses_administered']);
        self::assertSame(20.0, (float) $report['doses_received']);
        self::assertSame(3.0, (float) $report['doses_wasted']);

        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $childId,
            'item_id' => $item['id'],
            'inventory_lot_id' => $lot['id'],
            'dose' => 2,
            'administered_date' => '2026-12-06',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'DOSE_INTERVAL_NOT_MET');

        $this->apiPut('/api/immunizations/'.$recordId, ['status' => 'scheduled'])
            ->assertOk();
        self::assertSame(17.0, (float) DB::table('inventory_lots')->where('id', $lot['id'])->value('on_hand_units'));
        self::assertSame(1, DB::table('inventory_movements')->where('reference_code', 'like', 'REV-%')->count());

        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $childId,
            'item_id' => $item['id'],
            'inventory_lot_id' => $lot['id'],
            'dose' => 1,
            'administered_date' => '2026-12-06',
        ])->assertCreated();
        self::assertSame(16.0, (float) DB::table('inventory_lots')->where('id', $lot['id'])->value('on_hand_units'));
        $movementCount = DB::table('inventory_movements')->count();
        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $childId,
            'item_id' => $item['id'],
            'inventory_lot_id' => $lot['id'],
            'dose' => 1,
            'administered_date' => '2026-12-06',
        ])->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_ADMINISTERED');
        self::assertSame($movementCount, DB::table('inventory_movements')->count());

        $this->apiDelete('/api/immunizations/'.$recordId)
            ->assertOk()
            ->assertJsonPath('data.deleted', false)
            ->assertJsonPath('data.reversed', true);
        self::assertSame(17.0, (float) DB::table('inventory_lots')->where('id', $lot['id'])->value('on_hand_units'));
        self::assertDatabaseHas('immunization_records', ['id' => $recordId, 'status' => 'missed', 'administered_date' => null]);
    }

    public function test_expired_lots_and_out_of_scope_children_cannot_be_administered(): void
    {
        $admin = $this->createUser('vaccine-admin', 'admin');
        $bhw = $this->createUser('vaccine-bhw', 'bhw');
        $purokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-1', 'name' => 'Purok 1']);
        $outsidePurokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-2', 'name' => 'Purok 2']);
        DB::table('bhw_puroks')->insert(['bhw_id' => $bhw->id, 'purok_id' => $purokId]);
        $insidePatientId = DB::table('patients')->insertGetId(['patient_code' => 'IN-1', 'full_name' => 'Inside Child']);
        $insideChildId = DB::table('children')->insertGetId([
            'patient_id' => $insidePatientId,
            'purok_id' => $purokId,
            'birth_date' => '2025-01-01',
        ]);
        $outsidePatientId = DB::table('patients')->insertGetId(['patient_code' => 'OUT-1', 'full_name' => 'Outside Child']);
        $outsideChildId = DB::table('children')->insertGetId([
            'patient_id' => $outsidePatientId,
            'purok_id' => $outsidePurokId,
            'birth_date' => '2025-01-01',
        ]);

        $this->login($admin);
        $item = DB::table('inventory_items')->insertGetId([
            'item_code' => 'VAX-B',
            'category' => 'vaccine',
            'name' => 'Vaccine B',
            'stock_unit' => 'dose',
            'package_unit' => 'vial',
            'units_per_package' => 5,
            'low_stock_threshold_units' => 0,
            'safety_stock_units' => 0,
            'wastage_allowance_pct' => 0,
            'requires_expiry' => true,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        DB::table('vaccine_schedule_rules')->insert([
            'inventory_item_id' => $item,
            'dose_number' => 1,
            'minimum_age_days' => 0,
            'target_age_days' => 365,
            'effective_from' => '2020-01-01',
            'effective_to' => null,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);
        $expiredLot = DB::table('inventory_lots')->insertGetId([
            'item_id' => $item,
            'batch_code' => 'OLD-LOT',
            'received_date' => '2025-01-01',
            'expiry_date' => '2025-12-31',
            'packages_received' => 1,
            'units_per_package' => 5,
            'on_hand_units' => 5,
            'status' => 'active',
        ]);
        $emptyLot = DB::table('inventory_lots')->insertGetId([
            'item_id' => $item,
            'batch_code' => 'EMPTY-LOT',
            'received_date' => '2026-12-06',
            'expiry_date' => '2027-12-31',
            'packages_received' => 1,
            'units_per_package' => 5,
            'on_hand_units' => 0,
            'status' => 'active',
        ]);

        $this->login($bhw);
        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $insideChildId,
            'item_id' => $item,
            'inventory_lot_id' => $expiredLot,
            'dose' => 1,
            'administered_date' => '2026-12-06',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'VACCINE_LOT_EXPIRED');
        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $insideChildId,
            'item_id' => $item,
            'inventory_lot_id' => $emptyLot,
            'dose' => 1,
            'administered_date' => '2026-12-06',
        ])->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        $this->apiPost('/api/vaccine-inventory/administrations', [
            'child_id' => $outsideChildId,
            'item_id' => $item,
            'inventory_lot_id' => $expiredLot,
            'dose' => 1,
            'administered_date' => '2026-12-06',
        ])->assertForbidden();
        self::assertSame(5.0, (float) DB::table('inventory_lots')->where('id', $expiredLot)->value('on_hand_units'));
        self::assertSame(0, DB::table('immunization_records')->count());
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username', 64)->unique();
            $table->string('password_hash');
            $table->string('role', 32);
            $table->string('first_name', 100);
            $table->string('last_name', 100);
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
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('last_activity_at')->useCurrent();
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
            $table->timestamp('created_at')->useCurrent();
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
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('children', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('purok_id');
            $table->date('birth_date')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('immunization_records', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('child_id');
            $table->string('vaccine', 40);
            $table->unsignedSmallInteger('dose')->default(1);
            $table->date('scheduled_date')->nullable();
            $table->date('administered_date')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->string('notes', 255)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['child_id', 'vaccine', 'dose']);
        });
        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('item_code', 64)->unique();
            $table->string('category', 24);
            $table->string('name', 191);
            $table->string('stock_unit', 32);
            $table->string('package_unit', 32);
            $table->decimal('units_per_package', 12, 3);
            $table->decimal('low_stock_threshold_units', 14, 3)->default(0);
            $table->decimal('safety_stock_units', 14, 3)->default(0);
            $table->decimal('wastage_allowance_pct', 5, 2)->default(0);
            $table->boolean('requires_expiry')->default(true);
            $table->string('status', 16)->default('active');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('inventory_lots', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('item_id');
            $table->string('batch_code', 100);
            $table->date('received_date');
            $table->date('expiry_date')->nullable();
            $table->decimal('packages_received', 14, 3)->default(0);
            $table->decimal('units_per_package', 12, 3);
            $table->decimal('on_hand_units', 14, 3)->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamps();
            $table->unique(['item_id', 'batch_code']);
        });
        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('lot_id');
            $table->string('movement_type', 24);
            $table->decimal('quantity_delta', 14, 3);
            $table->decimal('package_quantity', 14, 3)->nullable();
            $table->unsignedInteger('immunization_record_id')->nullable()->index();
            $table->dateTime('moved_at');
            $table->string('reference_code', 100)->nullable();
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('vaccine_schedule_rules', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->unsignedSmallInteger('dose_number');
            $table->unsignedSmallInteger('minimum_age_days');
            $table->unsignedSmallInteger('target_age_days');
            $table->unsignedSmallInteger('interval_after_previous_days')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status', 16)->default('active');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    private function dropSchema(): void
    {
        foreach ([
            'vaccine_schedule_rules',
            'inventory_movements',
            'inventory_lots',
            'inventory_items',
            'immunization_records',
            'children',
            'patients',
            'bhw_puroks',
            'puroks',
            'audit_logs',
            'login_attempts',
            'user_sessions',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createUser(string $username, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'username' => $username,
            'password_hash' => Hash::make('test-password'),
            'role' => $role,
            'first_name' => 'Vaccine',
            'last_name' => 'Tester',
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
        $me = $this->withCredentials()->withCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/auth/me')
            ->assertOk();
        $this->sessionCookie = $cookie;
        $this->csrfToken = (string) $me->json('data.csrf');
    }

    private function apiGet(string $uri): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->requiredCookie()->getName(), $this->requiredCookie()->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->getJson($uri);
    }

    private function apiPost(string $uri, array $data = []): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->requiredCookie()->getName(), $this->requiredCookie()->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->postJson($uri, $data);
    }

    private function apiPut(string $uri, array $data = []): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->requiredCookie()->getName(), $this->requiredCookie()->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->putJson($uri, $data);
    }

    private function apiDelete(string $uri): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->requiredCookie()->getName(), $this->requiredCookie()->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->deleteJson($uri);
    }

    private function requiredCookie(): Cookie
    {
        if (! $this->sessionCookie) {
            throw new \LogicException('Log in before making authenticated API requests.');
        }

        return $this->sessionCookie;
    }
}
