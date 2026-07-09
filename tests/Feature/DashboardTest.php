<?php

use App\Models\User;
use App\Models\Lead;
use App\Models\Status;
use App\Models\LeadStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

function createTestStatusAndStage()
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

it('denies dashboard access to unauthenticated requests', function () {
    $response = $this->getJson('/api/v1/dashboard');
    $response->assertStatus(401);
});

it('returns full metrics for admin user including all leads', function () {
    [$stage, $status] = createTestStatusAndStage();

    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'admin_test',
        'is_active' => true,
    ]);

    $staff1 = User::factory()->create([
        'user_type' => 'staff',
        'username' => 'staff_1',
        'is_active' => true,
    ]);

    $staff2 = User::factory()->create([
        'user_type' => 'staff',
        'username' => 'staff_2',
        'is_active' => true,
    ]);

    // Create leads for different users
    Lead::create(['name' => 'Lead A', 'status_id' => $status->id, 'created_by' => $staff1->id]);
    Lead::create(['name' => 'Lead B', 'status_id' => $status->id, 'created_by' => $staff2->id]);

    $token = auth('api')->login($admin);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/dashboard');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.summary.total_leads', 2)
        ->assertJsonPath('data.summary.stage_wise_counts.0.stage_name', 'Contacted')
        ->assertJsonPath('data.summary.stage_wise_counts.0.lead_count', 2);
});

it('restricts dashboard metrics for staff user to their own leads', function () {
    [$stage, $status] = createTestStatusAndStage();

    $staff1 = User::factory()->create([
        'user_type' => 'staff',
        'username' => 'staff_1',
        'is_active' => true,
    ]);

    $staff2 = User::factory()->create([
        'user_type' => 'staff',
        'username' => 'staff_2',
        'is_active' => true,
    ]);

    // Create leads for different users
    Lead::create(['name' => 'Lead Staff 1', 'status_id' => $status->id, 'created_by' => $staff1->id]);
    Lead::create(['name' => 'Lead Staff 2', 'status_id' => $status->id, 'created_by' => $staff2->id]);

    $token = auth('api')->login($staff1);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/dashboard');

    $response->assertStatus(200)
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.summary.total_leads', 1)
        ->assertJsonPath('data.summary.stage_wise_counts.0.stage_name', 'Contacted')
        ->assertJsonPath('data.summary.stage_wise_counts.0.lead_count', 1);
});

it('verifies analytics lists are populated correctly by day, week, month, year', function () {
    [$stage, $status] = createTestStatusAndStage();

    $admin = User::factory()->create([
        'user_type' => 'admin',
        'username' => 'admin_test',
        'is_active' => true,
    ]);

    // Create lead created today
    $leadToday = new Lead(['name' => 'Lead Today', 'status_id' => $status->id, 'created_by' => $admin->id]);
    $leadToday->created_at = Carbon::now()->format('Y-m-d H:i:s');
    $leadToday->save();

    // Create lead created 10 days ago (belongs to current month / week / year groupings depending on date, but not today)
    $leadPast = new Lead(['name' => 'Lead Past', 'status_id' => $status->id, 'created_by' => $admin->id]);
    $leadPast->created_at = Carbon::now()->subDays(10)->format('Y-m-d H:i:s');
    $leadPast->save();

    $token = auth('api')->login($admin);

    $response = $this->withHeader('Authorization', 'Bearer ' . $token)
        ->getJson('/api/v1/dashboard');

    $response->assertStatus(200);

    // Verify analytics keys exist in the structure
    $analytics = $response->json('data.analytics');
    expect($analytics)->toHaveKeys(['day_wise', 'week_wise', 'monthly_wise', 'year_wise']);

    // The last element in day_wise represents today. It should have a count of at least 1.
    $todayAnalytics = end($analytics['day_wise']);
    expect($todayAnalytics['count'])->toBeGreaterThanOrEqual(1);
});
