<?php

use App\Models\User;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\Status;
use App\Models\LeadStage;
use App\Models\Designation;
use App\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Reset cached roles and permissions
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Create Report Hierarchy permission
    Permission::firstOrCreate([
        'name' => 'Report Hierarchy',
        'guard_name' => 'api',
        'group_name' => 'Report Management Permissions'
    ]);
});

function createTestStatusAndStageForReport()
{
    $stage = LeadStage::firstOrCreate(
        ['name' => 'Contacted'],
        ['sort_order' => 1, 'is_active' => true]
    );

    $status = Status::firstOrCreate(
        ['name' => 'New Status', 'lead_stage_id' => $stage->id],
        ['sort_order' => 1, 'color_code' => '#123456', 'is_active' => true]
    );

    return [$stage, $status];
}

it('denies employee hierarchy access to unauthenticated requests', function () {
    $response = $this->getJson('/api/v1/reports/employee-hierarchy');
    $response->assertStatus(401);
});

it('denies employee hierarchy access to users without permissions', function () {
    $employee = Employee::create([
        'f_name' => 'Staff',
        'l_name' => 'User',
        'full_name' => 'Staff User',
        'email' => 'staff@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);

    $staff = User::create([
        'name' => 'Staff User',
        'username' => 'staffuser',
        'email' => 'staff@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = auth('api')->login($staff);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/employee-hierarchy');

    $response->assertStatus(403);
});

it('calculates recursive counts correctly for the employee hierarchy report', function () {
    [$stage, $status] = createTestStatusAndStageForReport();

    // Create Admin user
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'admin_report',
        'is_active' => true,
    ]);
    $admin->givePermissionTo('Report Hierarchy');

    // Create Manager Employee and User
    $managerEmp = Employee::create([
        'f_name' => 'Manager',
        'l_name' => 'A',
        'full_name' => 'Manager A',
        'employee_code' => 'MGR_A',
        'email' => 'manager.a@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);
    $managerUser = User::create([
        'name' => 'Manager A',
        'username' => 'manager_a',
        'email' => 'manager.a@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $managerEmp->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Create Subordinate X Employee and User
    $subEmpX = Employee::create([
        'f_name' => 'Subordinate',
        'l_name' => 'X',
        'full_name' => 'Subordinate X',
        'employee_code' => 'SUB_X',
        'reporting_manager_id' => $managerEmp->id,
        'email' => 'sub.x@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);
    $subUserX = User::create([
        'name' => 'Subordinate X',
        'username' => 'sub_x',
        'email' => 'sub.x@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $subEmpX->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Create Subordinate Y Employee and User
    $subEmpY = Employee::create([
        'f_name' => 'Subordinate',
        'l_name' => 'Y',
        'full_name' => 'Subordinate Y',
        'employee_code' => 'SUB_Y',
        'reporting_manager_id' => $managerEmp->id,
        'email' => 'sub.y@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);
    $subUserY = User::create([
        'name' => 'Subordinate Y',
        'username' => 'sub_y',
        'email' => 'sub.y@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $subEmpY->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Seed Leads:
    // Manager A: 11 leads
    for ($i = 0; $i < 11; $i++) {
        Lead::create(['name' => "Lead A $i", 'status_id' => $status->id, 'created_by' => $managerUser->id]);
    }

    // Subordinate X: 12 leads
    for ($i = 0; $i < 12; $i++) {
        Lead::create(['name' => "Lead X $i", 'status_id' => $status->id, 'created_by' => $subUserX->id]);
    }

    // Subordinate Y: 10 leads
    for ($i = 0; $i < 10; $i++) {
        Lead::create(['name' => "Lead Y $i", 'status_id' => $status->id, 'created_by' => $subUserY->id]);
    }

    // Call API as admin
    $token = auth('api')->login($admin);
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/employee-hierarchy');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success');

    $data = $response->json('data');

    // Create maps for asserts
    $empMap = [];
    foreach ($data as $item) {
        $empMap[$item['employee_code']] = $item;
    }

    // Assert counts for Manager A
    expect($empMap)->toHaveKey('MGR_A');
    expect($empMap['MGR_A']['personal_leads_count'])->toBe(11);
    expect($empMap['MGR_A']['subordinate_leads_count'])->toBe(22); // 12 (X) + 10 (Y)
    expect($empMap['MGR_A']['leads_count'])->toBe(11);

    // Assert counts for Subordinate X
    expect($empMap)->toHaveKey('SUB_X');
    expect($empMap['SUB_X']['personal_leads_count'])->toBe(12);
    expect($empMap['SUB_X']['subordinate_leads_count'])->toBe(0);

    // Assert counts for Subordinate Y
    expect($empMap)->toHaveKey('SUB_Y');
    expect($empMap['SUB_Y']['personal_leads_count'])->toBe(10);
    expect($empMap['SUB_Y']['subordinate_leads_count'])->toBe(0);
});

it('verifies search and advanced filters for employee hierarchy report', function () {
    [$stage, $status] = createTestStatusAndStageForReport();

    // Create Admin user
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'admin_filter_test',
        'is_active' => true,
    ]);
    $admin->givePermissionTo('Report Hierarchy');

    // Create Department
    $dept = Department::create(['name' => 'Sales', 'code' => 'SALES', 'is_active' => true]);

    // Create two designations
    $desigSales = Designation::create([
        'name' => 'Sales Lead',
        'code' => 'SL',
        'department_id' => $dept->id,
        'level' => 'lead',
        'is_active' => true
    ]);
    $desigTech = Designation::create([
        'name' => 'Tech Expert',
        'code' => 'TE',
        'department_id' => $dept->id,
        'level' => 'lead',
        'is_active' => true
    ]);

    // Create Manager Employee (Sales)
    $empSales = Employee::create([
        'f_name' => 'Sales',
        'l_name' => 'User',
        'full_name' => 'Sales User',
        'employee_code' => 'EMP_SALES',
        'email' => 'sales@test.com',
        'designation_id' => $desigSales->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);
    $userSales = User::create([
        'name' => 'Sales User',
        'username' => 'sales_user',
        'email' => 'sales@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $empSales->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Create Subordinate Employee (Tech)
    $empTech = Employee::create([
        'f_name' => 'Tech',
        'l_name' => 'User',
        'full_name' => 'Tech User',
        'employee_code' => 'EMP_TECH',
        'email' => 'tech@test.com',
        'designation_id' => $desigTech->id,
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);
    $userTech = User::create([
        'name' => 'Tech User',
        'username' => 'tech_user',
        'email' => 'tech@test.com',
        'password' => bcrypt('password'),
        'user_type' => 'staff',
        'employee_id' => $empTech->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    // Create leads at different times
    $leadOld = new Lead(['name' => 'Old Lead', 'status_id' => $status->id, 'created_by' => $userSales->id]);
    $leadOld->created_at = Carbon::now()->subDays(5)->format('Y-m-d H:i:s');
    $leadOld->save();

    $leadNew = new Lead(['name' => 'New Lead', 'status_id' => $status->id, 'created_by' => $userSales->id]);
    $leadNew->created_at = Carbon::now()->format('Y-m-d H:i:s');
    $leadNew->save();

    $token = auth('api')->login($admin);

    // 1. Test Advanced Filter: designation_id
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson("/api/v1/reports/employee-hierarchy?designation_id={$desigSales->id}");
    $response->assertStatus(200);
    $data = $response->json('data');
    expect(count($data))->toBe(1);
    expect($data[0]['employee_code'])->toBe('EMP_SALES');

    // 2. Test Search Filter
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/reports/employee-hierarchy?search=TECH');
    $response->assertStatus(200);
    $data = $response->json('data');
    expect(count($data))->toBe(1);
    expect($data[0]['employee_code'])->toBe('EMP_TECH');

    // 3. Test Date Filter (start_date set to today)
    $todayStr = Carbon::now()->toDateString();
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson("/api/v1/reports/employee-hierarchy?designation_id={$desigSales->id}&start_date={$todayStr}");
    $response->assertStatus(200);
    $data = $response->json('data');
    expect(count($data))->toBe(1);
    expect($data[0]['personal_leads_count'])->toBe(1); // Only leadNew, leadOld is excluded
});
