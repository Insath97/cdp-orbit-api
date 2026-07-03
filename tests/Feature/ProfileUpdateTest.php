<?php

use App\Models\User;
use App\Models\Employee;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Seed the default system setting
    SystemSetting::updateOrCreate(
        ['key' => 'staff_password_change_limit'],
        ['value' => '3']
    );
});

it('allows admin user to update profile details', function () {
    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'testadmin',
        'email' => 'admin@test.com',
        'password' => Hash::make('old_password'),
    ]);

    $token = auth('api')->login($admin);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'name' => 'New Admin Name',
            'username' => 'newadmin',
            'email' => 'newadmin@test.com',
            'password' => 'new_password123',
            'password_confirmation' => 'new_password123',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.user.name', 'New Admin Name')
        ->assertJsonPath('data.user.username', 'newadmin')
        ->assertJsonPath('data.user.email', 'newadmin@test.com');

    $admin->refresh();
    expect(Hash::check('new_password123', $admin->password))->toBeTrue();
});

it('restricts admin from updating duplicate username or email', function () {
    User::factory()->create([
        'username' => 'existinguser',
        'email' => 'existing@test.com',
    ]);

    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'testadmin',
        'email' => 'admin@test.com',
    ]);

    $token = auth('api')->login($admin);

    // Try duplicate username
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'username' => 'existinguser',
        ]);
    $response->assertStatus(422);

    // Try duplicate email
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'email' => 'existing@test.com',
        ]);
    $response->assertStatus(422);
});

it('allows staff user to update personal details and syncs names and email', function () {
    $employee = Employee::create([
        'f_name' => 'John',
        'l_name' => 'Doe',
        'full_name' => 'John Doe',
        'email' => 'john@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'id_number' => '123456789V',
        'is_active' => true,
    ]);

    $staff = User::create([
        'name' => 'John Doe',
        'username' => 'johnstaff',
        'email' => 'john@test.com',
        'password' => Hash::make('password'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = auth('api')->login($staff);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'f_name' => 'Johnny',
            'l_name' => 'Smith',
            'email' => 'johnny@test.com',
            'phone_primary' => '0771234567',
            'have_whatsapp' => true,
            'whatsapp_number' => '0771234567',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success');

    $staff->refresh();
    $employee->refresh();

    // Verify employee values updated
    expect($employee->f_name)->toBe('Johnny');
    expect($employee->l_name)->toBe('Smith');
    expect($employee->full_name)->toBe('Johnny Smith');
    expect($employee->email)->toBe('johnny@test.com');
    expect($employee->phone_primary)->toBe('0771234567');
    expect($employee->have_whatsapp)->toBeTrue();
    expect($employee->whatsapp_number)->toBe('0771234567');

    // Verify user values synced
    expect($staff->name)->toBe('Johnny Smith');
    expect($staff->email)->toBe('johnny@test.com');
});

it('limits staff user password changes to configured limit', function () {
    $employee = Employee::create([
        'f_name' => 'John',
        'l_name' => 'Doe',
        'full_name' => 'John Doe',
        'email' => 'john@test.com',
        'employee_type' => 'permanent',
        'id_type' => 'nic',
        'is_active' => true,
    ]);

    $staff = User::create([
        'name' => 'John Doe',
        'username' => 'johnstaff',
        'email' => 'john@test.com',
        'password' => Hash::make('password123'),
        'user_type' => 'staff',
        'employee_id' => $employee->id,
        'password_changes_count' => 0,
        'is_active' => true,
        'can_login' => true,
    ]);

    $token = auth('api')->login($staff);

    // Password change 1
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'password' => 'newpassword1',
            'password_confirmation' => 'newpassword1',
        ]);
    $response->assertStatus(200);
    $staff->refresh();
    expect($staff->password_changes_count)->toBe(1);

    // Password change 2
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'password' => 'newpassword2',
            'password_confirmation' => 'newpassword2',
        ]);
    $response->assertStatus(200);
    $staff->refresh();
    expect($staff->password_changes_count)->toBe(2);

    // Password change 3
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'password' => 'newpassword3',
            'password_confirmation' => 'newpassword3',
        ]);
    $response->assertStatus(200);
    $staff->refresh();
    expect($staff->password_changes_count)->toBe(3);

    // Password change 4 (should be blocked)
    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->patchJson('/api/v1/me', [
            'password' => 'newpassword4',
            'password_confirmation' => 'newpassword4',
        ]);
    $response->assertStatus(422)
        ->assertJsonPath('errors.0.field', 'password');
    
    $staff->refresh();
    expect($staff->password_changes_count)->toBe(3);
    expect(Hash::check('newpassword3', $staff->password))->toBeTrue();
});
