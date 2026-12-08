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

class CommunityHealthServicesApiTest extends TestCase
{
    private ?Cookie $sessionCookie = null;

    private string $csrfToken = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    public function test_bhw_can_register_existing_patients_and_crud_records_for_each_service(): void
    {
        $user = $this->createUser();
        $purokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-1', 'name' => 'Purok 1']);
        DB::table('bhw_puroks')->insert(['bhw_id' => $user->id, 'purok_id' => $purokId]);
        $patients = [];
        foreach (['Tuli Patient', 'Dental Patient', 'Donor Patient', 'Medicine Patient', 'Family Planning Patient'] as $index => $name) {
            $isDonor = $name === 'Donor Patient';
            $patients[] = DB::table('patients')->insertGetId([
                'patient_code' => 'SERVICE-'.($index + 1),
                'full_name' => $name,
                'sex' => $isDonor ? 'Female' : 'Male',
                'birth_date' => $isDonor ? '1994-03-27' : null,
                'address' => $isDonor ? 'Purok 1, Sample Address' : null,
                'purok_id' => $purokId,
            ]);
        }
        $outsidePurokId = DB::table('puroks')->insertGetId(['purok_key' => 'outside', 'name' => 'Outside']);
        $outsidePatientId = DB::table('patients')->insertGetId([
            'patient_code' => 'SERVICE-OUT',
            'full_name' => 'Outside Patient',
            'purok_id' => $outsidePurokId,
        ]);
        $this->login($user);

        $beneficiaryIds = [];
        foreach ([
            'tuli' => 0,
            'dental' => 1,
            'blood-letting' => 2,
            'free-medicine' => 3,
            'family-planning' => 4,
        ] as $service => $patientIndex) {
            $response = $this->apiPost("/api/community-services/$service/beneficiaries", [
                'patient_id' => $patients[$patientIndex],
            ])->assertCreated();
            $beneficiaryIds[$service] = $response->json('data.id');

            $this->apiPost("/api/community-services/$service/beneficiaries", [
                'patient_id' => $patients[$patientIndex],
            ])->assertStatus(409)->assertJsonPath('error.code', 'DUPLICATE');

            $this->apiGet("/api/community-services/$service/beneficiaries?q=".urlencode($name = [
                'tuli' => 'Tuli Patient',
                'dental' => 'Dental Patient',
                'blood-letting' => 'Donor Patient',
                'free-medicine' => 'Medicine Patient',
                'family-planning' => 'Family Planning Patient',
            ][$service]))->assertOk()->assertJsonPath('meta.total', 1);
        }
        $this->apiPost('/api/community-services/tuli/beneficiaries', [
            'patient_id' => $outsidePatientId,
        ])->assertForbidden();

        $lotId = $this->createMedicineStock();
        $recordPayloads = [
            'tuli' => [
                'beneficiary_id' => $beneficiaryIds['tuli'],
                'service_date' => '2026-12-03',
                'location' => 'Barangay Health Center',
                'status' => 'scheduled',
                'procedure_notes' => 'Scheduled service',
            ],
            'dental' => [
                'beneficiary_id' => $beneficiaryIds['dental'],
                'service_date' => '2026-12-03',
                'location' => 'Barangay Health Center',
                'procedure_name' => 'Dental checkup',
                'status' => 'scheduled',
                'treatment_notes' => 'Initial assessment',
            ],
            'blood-letting' => [
                'beneficiary_id' => $beneficiaryIds['blood-letting'],
                'donation_date' => '2026-12-03',
                'location' => 'Barangay Hall',
                'status' => 'donated',
                'blood_group' => 'O+',
                'donated_ml' => 450,
            ],
            'free-medicine' => [
                'beneficiary_id' => $beneficiaryIds['free-medicine'],
                'inventory_lot_id' => $lotId,
                'quantity' => 5,
                'distribution_date' => '2026-12-03',
                'location' => 'Barangay Health Center',
                'notes' => 'Distribution entry',
            ],
            'family-planning' => [
                'beneficiary_id' => $beneficiaryIds['family-planning'],
                'service_date' => '2026-12-03',
                'method' => 'Oral contraceptive pills',
                'status' => 'completed',
                'quantity' => 3,
                'location' => 'Barangay Health Center',
                'notes' => 'Initial family planning visit',
            ],
        ];
        $recordIds = [];
        foreach ($recordPayloads as $service => $payload) {
            $response = $this->apiPost("/api/community-services/$service/records", $payload)->assertCreated();
            if ($service === 'blood-letting') {
                $response->assertJsonPath('data.sex', 'Female')
                    ->assertJsonPath('data.age', 32)
                    ->assertJsonPath('data.address', 'Purok 1, Sample Address');
            }
            $recordIds[$service] = $response->json('data.id');
            $this->apiGet("/api/community-services/$service/records?q=".urlencode($response->json('data.patient_name') ?? ''))
                ->assertOk()->assertJsonPath('meta.total', 1);
        }

        $this->apiPut('/api/community-services/tuli/records/'.$recordIds['tuli'], [
            'status' => 'completed',
            'procedure_notes' => 'Service completed',
        ])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->apiPut('/api/community-services/dental/records/'.$recordIds['dental'], [
            'procedure_name' => 'Cleaning',
            'status' => 'completed',
        ])->assertOk()->assertJsonPath('data.procedure_name', 'Cleaning');
        $this->apiPut('/api/community-services/blood-letting/records/'.$recordIds['blood-letting'], [
            'status' => 'deferred',
            'donated_ml' => null,
        ])->assertOk()->assertJsonPath('data.status', 'deferred');
        $this->apiPut('/api/community-services/free-medicine/records/'.$recordIds['free-medicine'], [
            'location' => 'Purok 1 Health Station',
        ])->assertOk()->assertJsonPath('data.location', 'Purok 1 Health Station');
        $this->apiPut('/api/community-services/family-planning/records/'.$recordIds['family-planning'], [
            'method' => 'Condoms',
            'quantity' => 12,
        ])->assertOk()->assertJsonPath('data.method', 'Condoms');

        foreach ($recordIds as $service => $id) {
            $this->apiDelete("/api/community-services/$service/records/$id", [
                'reason' => 'Correction entered by mistake',
            ])->assertOk()->assertJsonPath('data.status', $service === 'free-medicine' ? 'reversed' : 'voided');
        }
        $this->assertSame(50.0, (float) DB::table('inventory_lots')->where('id', $lotId)->value('on_hand_units'));
        $this->assertDatabaseHas('audit_logs', ['entity_type' => 'medicine_distribution_records', 'action' => 'reverse']);

        foreach ($beneficiaryIds as $service => $id) {
            $this->apiPut("/api/community-services/$service/beneficiaries/$id", [
                'status' => 'inactive',
            ])->assertOk()->assertJsonPath('data.status', 'inactive');
            $this->apiDelete("/api/community-services/$service/beneficiaries/$id")
                ->assertOk()->assertJsonPath('data.status', 'withdrawn');
        }
        $this->assertSame(6, DB::table('patients')->count());
    }

    public function test_distribution_rejects_invalid_quantities_insufficient_stock_and_expired_lots(): void
    {
        $user = $this->createUser();
        $purokId = DB::table('puroks')->insertGetId(['purok_key' => 'purok-1', 'name' => 'Purok 1']);
        DB::table('bhw_puroks')->insert(['bhw_id' => $user->id, 'purok_id' => $purokId]);
        $patientId = DB::table('patients')->insertGetId([
            'patient_code' => 'MED-1',
            'full_name' => 'Medicine Patient',
            'purok_id' => $purokId,
        ]);
        $this->login($user);
        $beneficiaryId = $this->apiPost('/api/community-services/free-medicine/beneficiaries', [
            'patient_id' => $patientId,
        ])->assertCreated()->json('data.id');
        $lotId = $this->createMedicineStock(10);

        $this->apiPost('/api/community-services/free-medicine/records', [
            'beneficiary_id' => $beneficiaryId,
            'inventory_lot_id' => $lotId,
            'quantity' => 0,
            'distribution_date' => '2026-12-03',
            'location' => 'Barangay Hall',
        ])->assertStatus(422);
        $this->assertSame(10.0, (float) DB::table('inventory_lots')->where('id', $lotId)->value('on_hand_units'));
        $this->assertSame(0, DB::table('inventory_movements')->count());

        $this->apiPost('/api/community-services/free-medicine/records', [
            'beneficiary_id' => $beneficiaryId,
            'inventory_lot_id' => $lotId,
            'quantity' => 11,
            'distribution_date' => '2026-12-03',
            'location' => 'Barangay Hall',
        ])->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        $this->assertSame(10.0, (float) DB::table('inventory_lots')->where('id', $lotId)->value('on_hand_units'));
        $this->assertSame(0, DB::table('inventory_movements')->count());

        $expiredLotId = $this->createMedicineStock(10, '2026-12-02');
        $this->apiPost('/api/community-services/free-medicine/records', [
            'beneficiary_id' => $beneficiaryId,
            'inventory_lot_id' => $expiredLotId,
            'quantity' => 1,
            'distribution_date' => '2026-12-03',
            'location' => 'Barangay Hall',
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('inventory_movements')->count());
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
            $table->string('address', 255)->nullable();
            $table->unsignedInteger('purok_id')->nullable();
            $table->timestamps();
            $table->dateTime('deleted_at')->nullable();
        });
        Schema::create('community_service_beneficiaries', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->enum('service_type', ['tuli', 'dental', 'blood_donation', 'free_medicine', 'family_planning']);
            $table->unsignedInteger('patient_id');
            $table->unsignedInteger('registered_purok_id');
            $table->string('status', 16);
            $table->date('registered_at');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['service_type', 'patient_id']);
        });
        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('item_code', 64)->unique();
            $table->string('category', 24);
            $table->string('name', 191);
            $table->string('stock_unit', 32);
            $table->string('package_unit', 32);
            $table->decimal('units_per_package', 12, 3);
            $table->string('status', 16);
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
            $table->string('status', 16);
        });
        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('lot_id');
            $table->string('movement_type', 24);
            $table->decimal('quantity_delta', 14, 3);
            $table->decimal('package_quantity', 14, 3)->nullable();
            $table->unsignedInteger('immunization_record_id')->nullable()->unique();
            $table->dateTime('moved_at');
            $table->string('reference_code', 100)->nullable();
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        foreach ([
            'tuli_service_records' => ['service_date', 'tuli'],
            'dental_service_records' => ['service_date', 'dental'],
        ] as $tableName => [$dateColumn, $serviceType]) {
            Schema::create($tableName, function (Blueprint $table) use ($dateColumn, $serviceType): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('beneficiary_id');
                $table->string('service_type')->default($serviceType);
                $table->unsignedInteger('purok_id');
                $table->date($dateColumn)->nullable();
                $table->string('location', 191)->nullable();
                $table->string('status', 24);
                $table->text($serviceType === 'tuli' ? 'procedure_notes' : 'treatment_notes')->nullable();
                if ($serviceType === 'dental') {
                    $table->string('procedure_name', 120)->nullable();
                }
                $table->unsignedInteger('performed_by')->nullable();
                $table->string('void_reason', 500)->nullable();
                $table->dateTime('voided_at')->nullable();
                $table->unsignedInteger('voided_by')->nullable();
                $table->timestamps();
            });
        }
        Schema::create('blood_donation_records', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('beneficiary_id');
            $table->string('service_type')->default('blood_donation');
            $table->unsignedInteger('purok_id');
            $table->date('donation_date')->nullable();
            $table->string('location', 191)->nullable();
            $table->string('status', 24);
            $table->string('blood_group', 4)->nullable();
            $table->unsignedSmallInteger('donated_ml')->nullable();
            $table->unsignedInteger('recorded_by')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->unsignedInteger('voided_by')->nullable();
            $table->timestamps();
        });
        Schema::create('medicine_distribution_records', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('beneficiary_id');
            $table->string('service_type')->default('free_medicine');
            $table->unsignedInteger('purok_id');
            $table->unsignedBigInteger('inventory_movement_id')->unique();
            $table->date('distribution_date');
            $table->string('location', 191);
            $table->string('notes', 500)->nullable();
            $table->string('status', 16)->default('completed');
            $table->unsignedBigInteger('reversal_movement_id')->nullable()->unique();
            $table->string('void_reason', 500)->nullable();
            $table->dateTime('reversed_at')->nullable();
            $table->unsignedInteger('reversed_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('family_planning_records', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('beneficiary_id');
            $table->string('service_type')->default('family_planning');
            $table->unsignedInteger('purok_id');
            $table->string('method', 120);
            $table->date('service_date');
            $table->decimal('quantity', 14, 3)->nullable();
            $table->string('location', 191);
            $table->string('status', 24)->default('completed');
            $table->text('notes')->nullable();
            $table->unsignedInteger('recorded_by')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->unsignedInteger('voided_by')->nullable();
            $table->timestamps();
        });
    }

    private function createUser(): User
    {
        $user = new User;
        $user->forceFill([
            'username' => 'service-bhw',
            'password_hash' => Hash::make('test-password'),
            'role' => 'bhw',
            'first_name' => 'Service',
            'last_name' => 'BHW',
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

    private function apiDelete(string $uri, array $data = []): TestResponse
    {
        return $this->withCredentials()
            ->withCookie($this->requiredCookie()->getName(), $this->requiredCookie()->getValue())
            ->withHeader('X-CSRF-Token', $this->csrfToken)
            ->deleteJson($uri, $data);
    }

    private function requiredCookie(): Cookie
    {
        if (! $this->sessionCookie) {
            throw new \LogicException('Log in before making authenticated API requests.');
        }

        return $this->sessionCookie;
    }

    private function createMedicineStock(
        int $stock = 50,
        ?string $expiryDate = '2027-12-31',
    ): int {
        $itemId = DB::table('inventory_items')->insertGetId([
            'item_code' => 'MED-'.uniqid(),
            'category' => 'medicine',
            'name' => 'Paracetamol',
            'stock_unit' => 'tablet',
            'package_unit' => 'box',
            'units_per_package' => 100,
            'status' => 'active',
        ]);

        return (int) DB::table('inventory_lots')->insertGetId([
            'item_id' => $itemId,
            'batch_code' => 'BATCH-'.uniqid(),
            'received_date' => '2026-01-01',
            'expiry_date' => $expiryDate,
            'packages_received' => 1,
            'units_per_package' => 100,
            'on_hand_units' => $stock,
            'status' => 'active',
        ]);
    }
}
