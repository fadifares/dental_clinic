<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatientExportTest extends TestCase
{
    use RefreshDatabase;

    private Clinic $clinicA;

    private Clinic $clinicB;

    private User $userA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clinicA = Clinic::create([
            'name' => 'عيادة الأمل',
            'slug' => 'alamal-clinic',
            'status' => 'active',
            'max_users' => 20,
        ]);

        $this->clinicB = Clinic::create([
            'name' => 'عيادة النور',
            'slug' => 'alnoor-clinic',
            'status' => 'active',
            'max_users' => 20,
        ]);

        $this->userA = User::create([
            'clinic_id' => $this->clinicA->id,
            'name' => 'د. أحمد',
            'email' => 'ahmed@alamal.test',
            'role' => UserRole::Admin,
            'password' => bcrypt('Password123#'),
            'is_active' => true,
        ]);

        Patient::create([
            'clinic_id' => $this->clinicA->id,
            'file_number' => 'PT-101',
            'name' => 'محمد علي',
            'phone' => '0501111111',
            'gender' => 'male',
        ]);

        Patient::create([
            'clinic_id' => $this->clinicA->id,
            'file_number' => 'PT-102',
            'name' => 'سارة خالد',
            'phone' => '0502222222',
            'gender' => 'female',
        ]);

        Patient::create([
            'clinic_id' => $this->clinicA->id,
            'file_number' => 'PT-103',
            'name' => 'نورة سعد',
            'phone' => '0502222222',
            'gender' => 'female',
        ]);

        Patient::create([
            'clinic_id' => $this->clinicB->id,
            'file_number' => 'PT-201',
            'name' => 'مريض عيادة أخرى',
            'phone' => '0599999999',
            'gender' => 'male',
        ]);
    }

    public function test_patients_index_shows_export_and_copy_buttons_with_active_filters(): void
    {
        $response = $this->actingAs($this->userA)->get('/clinic/patients?gender=female&search=سارة');

        $response->assertOk();
        $response->assertSee('تصدير Excel / CSV');
        $response->assertSee('نسخ أرقام الجوالات');
        $response->assertSee(route('clinic.patients.export', ['search' => 'سارة', 'gender' => 'female']));
        $response->assertSee(route('clinic.patients.phones', ['search' => 'سارة', 'gender' => 'female']));
    }

    public function test_clinic_user_can_export_filtered_patients_csv_scoped_to_their_clinic(): void
    {
        $response = $this->actingAs($this->userA)->get('/clinic/patients/export?gender=female');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $content = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('سارة خالد', $content);
        $this->assertStringContainsString('0502222222', $content);
        $this->assertStringNotContainsString('محمد علي', $content);
        $this->assertStringNotContainsString('0599999999', $content);
    }

    public function test_clinic_user_can_fetch_unique_filtered_phone_numbers_scoped_to_their_clinic(): void
    {
        $response = $this->actingAs($this->userA)->getJson('/clinic/patients/phones?gender=female');

        $response->assertOk()
            ->assertJson([
                'count' => 1,
                'phones' => ['0502222222'],
            ]);
    }

    public function test_unauthenticated_user_cannot_export_or_fetch_patient_phones(): void
    {
        $this->get('/clinic/patients/export')->assertRedirect('/login');
        $this->get('/clinic/patients/phones')->assertRedirect('/login');
    }
}
