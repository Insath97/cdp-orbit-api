<?php

use App\Models\User;
use App\Models\Employee;
use App\Models\SystemSetting;
use App\Models\Lead;
use App\Models\Branch;
use App\Models\Country;
use App\Models\Province;
use App\Models\Zonal;
use App\Models\Region;
use App\Models\Status;
use App\Models\LeadStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Reset cached roles and permissions
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Seed settings
    SystemSetting::updateOrCreate(['key' => 'daily_lead_count_target'], ['value' => '2']);
    SystemSetting::updateOrCreate(['key' => 'points_for_target_achievement'], ['value' => '2']);
    SystemSetting::updateOrCreate(['key' => 'points_for_half_achievement'], ['value' => '0.5']);
    SystemSetting::updateOrCreate(['key' => 'minus_points_for_no_leads'], ['value' => '-1']);

    // Seed permission
    Permission::firstOrCreate([
        'name' => 'Report Points Achievement Matrix',
        'guard_name' => 'api',
        'group_name' => 'Report Management Permissions'
    ]);
});

function createTestBranch($name) {
    $country = Country::create(['name' => 'Test Country', 'code' => 'TC' . rand(0, 9999)]);
    $province = Province::create(['name' => 'Test Province', 'code' => 'TP' . rand(0, 9999), 'country_id' => $country->id]);
    $zonal = Zonal::create(['name' => 'Test Zonal', 'code' => 'TZ' . rand(0, 9999), 'province_id' => $province->id]);
    $region = Region::create(['name' => 'Test Region', 'code' => 'TR' . rand(0, 9999), 'zonal_id' => $zonal->id]);
    
    return Branch::create([
        'name' => $name,
        'code' => 'BR' . rand(0, 9999),
        'province_id' => $province->id,
        'zone_id' => $zonal->id,
        'region_id' => $region->id,
        'address_line1' => '123 Test St',
        'city' => 'Test City',
        'phone_primary' => '1234567890',
        'opening_date' => '2026-01-01',
        'branch_type' => 'main',
        'is_active' => true,
    ]);
}

function getTestStatus() {
    $stage = LeadStage::first() ?? LeadStage::create(['name' => 'Stage 1', 'sort_order' => 1]);
    return Status::first() ?? Status::create([
        'name' => 'New Status',
        'lead_stage_id' => $stage->id,
        'sort_order' => 1,
        'color_code' => '#123456'
    ]);
}

it('calculates points and matrix statuses correctly based on daily leads entered', function () {
    // Create admin user and assign permission
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'adminuser',
    ]);
    $admin->givePermissionTo('Report Points Achievement Matrix');

    $token = auth('api')->login($admin);

    $branch = createTestBranch('Main Branch');

    $employee = Employee::create([
        'f_name' => 'John',
        'l_name' => 'Doe',
        'full_name' => 'John Doe',
        'employee_code' => 'EMP100',
        'email' => 'john.doe@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    $staffUser = User::create([
        'name' => 'John Doe',
        'username' => 'johndoe',
        'email' => 'john.doe@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $status = getTestStatus();

    // Create leads for specific days
    // Day 1 (2026-07-01): 2 leads -> Achieved (+2 points)
    $lead1 = new Lead(['name' => 'Lead 1', 'status_id' => $status->id, 'created_by' => $staffUser->id]);
    $lead1->created_at = '2026-07-01 10:00:00';
    $lead1->save();

    $lead2 = new Lead(['name' => 'Lead 2', 'status_id' => $status->id, 'created_by' => $staffUser->id]);
    $lead2->created_at = '2026-07-01 14:00:00';
    $lead2->save();

    // Day 2 (2026-07-02): 1 lead -> Half Achieved (+0.5 points)
    $lead3 = new Lead(['name' => 'Lead 3', 'status_id' => $status->id, 'created_by' => $staffUser->id]);
    $lead3->created_at = '2026-07-02 11:00:00';
    $lead3->save();

    // Day 3 (2026-07-03): 0 leads -> Not Achieved (-1 point)

    // Call report endpoint
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/points-achievement-matrix?start_date=2026-07-01&end_date=2026-07-03');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.0.employee_name', 'John Doe')
        ->assertJsonPath('data.0.total_completed_leads', 3)
        // Total points should be: 2.0 (Day 1) + 0.5 (Day 2) - 1.0 (Day 3) = 1.5
        ->assertJsonPath('data.0.total_points', 1.5)
        ->assertJsonPath('data.0.days_achieved', 1)
        ->assertJsonPath('data.0.days_half_achieved', 1)
        ->assertJsonPath('data.0.days_not_achieved', 1);

    // Verify matrix details
    $matrix = $response->json('data.0.matrix');
    expect($matrix['2026-07-01']['completed_leads'])->toBe(2);
    expect($matrix['2026-07-01']['status'])->toBe('Achieved');
    expect((float)$matrix['2026-07-01']['points'])->toBe(2.0);

    expect($matrix['2026-07-02']['completed_leads'])->toBe(1);
    expect($matrix['2026-07-02']['status'])->toBe('Half Achieved');
    expect((float)$matrix['2026-07-02']['points'])->toBe(0.5);

    expect($matrix['2026-07-03']['completed_leads'])->toBe(0);
    expect($matrix['2026-07-03']['status'])->toBe('Not Achieved');
    expect((float)$matrix['2026-07-03']['points'])->toBe(-1.0);
});

it('filters by branch correctly', function () {
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'adminuser',
    ]);
    $admin->givePermissionTo('Report Points Achievement Matrix');
    $token = auth('api')->login($admin);

    $branchA = createTestBranch('Branch A');
    $branchB = createTestBranch('Branch B');

    $empA = Employee::create([
        'f_name' => 'Alice',
        'l_name' => 'Smith',
        'full_name' => 'Alice Smith',
        'employee_code' => 'EMPA',
        'email' => 'alice@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branchA->id,
    ]);
    User::create([
        'name' => 'Alice Smith',
        'username' => 'alice',
        'email' => 'alice@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $empA->id,
    ]);

    $empB = Employee::create([
        'f_name' => 'Bob',
        'l_name' => 'Jones',
        'full_name' => 'Bob Jones',
        'employee_code' => 'EMPB',
        'email' => 'bob@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branchB->id,
    ]);
    User::create([
        'name' => 'Bob Jones',
        'username' => 'bob',
        'email' => 'bob@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $empB->id,
    ]);

    // Request with branch filter for Branch A
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson("/api/v1/reports/points-achievement-matrix?start_date=2026-07-01&end_date=2026-07-02&branch_id={$branchA->id}");

    $response->assertStatus(200);
    $data = $response->json('data');
    expect(count($data))->toBe(1);
    expect($data[0]['employee_name'])->toBe('Alice Smith');
});

it('denies access if user lacks permission', function () {
    $branch = createTestBranch('Main Branch');

    $employee = Employee::create([
        'f_name' => 'No',
        'l_name' => 'Permission',
        'full_name' => 'No Permission',
        'employee_code' => 'EMPNOP',
        'email' => 'noperm@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    $unauthorizedUser = User::create([
        'name' => 'No Permission',
        'username' => 'no_permission_user',
        'email' => 'noperm@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = auth('api')->login($unauthorizedUser);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/points-achievement-matrix?start_date=2026-07-01&end_date=2026-07-02');

    if ($response->status() !== 403) {
        dump($response->status(), $response->json());
    }

    $response->assertStatus(403);
});

it('defaults to current date if start_date and end_date are not provided', function () {
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'adminuser',
    ]);
    $admin->givePermissionTo('Report Points Achievement Matrix');
    $token = auth('api')->login($admin);

    $branch = createTestBranch('Main Branch');

    $employee = Employee::create([
        'f_name' => 'John',
        'l_name' => 'Doe',
        'full_name' => 'John Doe',
        'employee_code' => 'EMP100',
        'email' => 'john.doe@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    $staffUser = User::create([
        'name' => 'John Doe',
        'username' => 'johndoe',
        'email' => 'john.doe@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $status = getTestStatus();

    // Create a lead for today
    $lead = new Lead(['name' => 'Today Lead', 'status_id' => $status->id, 'created_by' => $staffUser->id]);
    $lead->created_at = Carbon::now()->format('Y-m-d H:i:s');
    $lead->save();

    // Call report endpoint without start_date and end_date
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/points-achievement-matrix');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success');

    // The response matrix should contain the current date
    $matrix = $response->json('data.0.matrix');
    $expectedDate = Carbon::now()->format('Y-m-d');
    expect(array_key_exists($expectedDate, $matrix))->toBeTrue();
});

it('excludes inactive employees from the report', function () {
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'adminuser',
    ]);
    $admin->givePermissionTo('Report Points Achievement Matrix');
    $token = auth('api')->login($admin);

    $branch = createTestBranch('Main Branch');

    // Create an active employee
    $activeEmployee = Employee::create([
        'f_name' => 'Active',
        'l_name' => 'Employee',
        'full_name' => 'Active Employee',
        'employee_code' => 'EMP100',
        'email' => 'active@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    User::create([
        'name' => 'Active Employee',
        'username' => 'active_emp',
        'email' => 'active@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $activeEmployee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Create an inactive employee
    $inactiveEmployee = Employee::create([
        'f_name' => 'Inactive',
        'l_name' => 'Employee',
        'full_name' => 'Inactive Employee',
        'employee_code' => 'EMP200',
        'email' => 'inactive@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => false,
        'branch_id' => $branch->id,
    ]);

    User::create([
        'name' => 'Inactive Employee',
        'username' => 'inactive_emp',
        'email' => 'inactive@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $inactiveEmployee->id,
        'is_active' => false,
        'can_login' => false,
    ]);

    // Call report endpoint
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/points-achievement-matrix');

    $response->assertStatus(200);
    $data = $response->json('data');

    // Should only contain the active employee
    expect(count($data))->toBe(1);
    expect($data[0]['employee_name'])->toBe('Active Employee');
});

it('returns a hierarchical tree with nested subordinates for staff users', function () {
    $branch = createTestBranch('Main Branch');

    // Create manager employee (root for the staff login)
    $managerEmployee = Employee::create([
        'f_name' => 'Manager',
        'l_name' => 'User',
        'full_name' => 'Manager User',
        'employee_code' => 'MGR001',
        'email' => 'manager@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    $managerUser = User::create([
        'name' => 'Manager User',
        'username' => 'manageruser',
        'email' => 'manager@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $managerEmployee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $managerUser->givePermissionTo('Report Points Achievement Matrix');

    $token = auth('api')->login($managerUser);

    // Create subordinate employee reporting to the manager
    $subordinateEmployee = Employee::create([
        'f_name' => 'Subordinate',
        'l_name' => 'User',
        'full_name' => 'Subordinate User',
        'employee_code' => 'SUB001',
        'reporting_manager_id' => $managerEmployee->id,
        'email' => 'subordinate@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
        'branch_id' => $branch->id,
    ]);

    User::create([
        'name' => 'Subordinate User',
        'username' => 'subordinateuser',
        'email' => 'subordinate@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $subordinateEmployee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Call report endpoint
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/points-achievement-matrix');

    $response->assertStatus(200);
    $data = $response->json('data');

    // Root should be the manager employee
    expect(count($data))->toBe(1);
    expect($data[0]['employee_name'])->toBe('Manager User');

    // The subordinate employee should be nested inside children
    expect(count($data[0]['children']))->toBe(1);
    expect($data[0]['children'][0]['employee_name'])->toBe('Subordinate User');
});
