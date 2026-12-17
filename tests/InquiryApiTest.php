<?php

namespace Tests;

use App\Models\Inquiry;
use App\Models\Role;
use App\Models\User;
use Laravel\Lumen\Testing\DatabaseTransactions;

class InquiryApiTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $roleType, string $roleName): User
    {
        $role = Role::firstOrCreate(
            ['role_name' => $roleName],
            ['role_type' => $roleType, 'description' => $roleName]
        );

        return User::create([
            'name' => $roleName.' Test User',
            'email' => uniqid('test_', true).'@example.com',
            'phone' => '9999999999',
            'password' => password_hash('secret123', PASSWORD_BCRYPT),
            'role_id' => $role->id,
            'status' => 'active',
        ]);
    }

    public function test_unauthenticated_cannot_access_inquiries(): void
    {
        $this->get('/api/v1/inquiries');
        $this->assertResponseStatus(401);
    }

    public function test_therapist_cannot_access_admin_inquiries(): void
    {
        $therapist = $this->makeUser('therapist', 'Therapist');
        $this->actingAs($therapist);

        $this->get('/api/v1/inquiries');
        $this->assertResponseStatus(403);
    }

    public function test_admin_can_crud_inquiries_and_validation_enforced(): void
    {
        $admin = $this->makeUser('admin', 'Admin');
        $this->actingAs($admin);

        // Validation error on empty payload
        $this->post('/api/v1/inquiries', []);
        $this->assertResponseStatus(422);

        // Create inquiry with all patient-info fields
        $payload = [
            'patient_name' => 'Aarav Patel',
            'guardian_name' => 'Rohan Patel',
            'phone' => '9876543210',
            'email' => 'rohan@example.com',
            'dob' => '2020-05-14',
            'joining_date' => '2026-12-17',
            'gender' => 'male',
            'status' => 'new',
            'address' => '123 Clinic Road, Ahmedabad',
            'notes' => 'Needs speech therapy consultation',
            'referred_by' => 'Dr. Mehta',
            'referral_percentage' => 10,
            'schedule_type' => 'custom',
            'selected_days' => ['Mon', 'Wed', 'Fri'],
        ];

        $this->post('/api/v1/inquiries', $payload);
        $this->assertResponseStatus(201);
        $created = json_decode($this->response->getContent(), true);
        $this->assertTrue($created['success']);
        $id = $created['data']['id'];
        $this->assertSame('Aarav Patel', $created['data']['patient_name']);
        $this->assertSame(['Mon', 'Wed', 'Fri'], $created['data']['selected_days']);

        // List with stats & search
        $this->get('/api/v1/inquiries?include_stats=1&search=Aarav');
        $this->assertResponseStatus(200);
        $listed = json_decode($this->response->getContent(), true);
        $this->assertSame(1, count($listed['data']));
        $this->assertGreaterThanOrEqual(1, $listed['meta']['stats']['total']);

        // Show
        $this->get("/api/v1/inquiries/{$id}");
        $this->assertResponseStatus(200);

        // Update status
        $this->put("/api/v1/inquiries/{$id}", ['status' => 'follow_up', 'notes' => 'Called parent']);
        $this->assertResponseStatus(200);
        $updated = json_decode($this->response->getContent(), true);
        $this->assertSame('follow_up', $updated['data']['status']);
        $this->assertSame('Called parent', $updated['data']['notes']);

        // Delete
        $this->delete("/api/v1/inquiries/{$id}");
        $this->assertResponseStatus(200);
        $this->assertNull(Inquiry::find($id));
    }
}
