<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\User;
use App\Domains\Companie\Models\Companies;
use App\Domains\Companie\Models\CompanieJobs;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyManagementTest extends TestCase
{
    private const COMPANY = [
        'name' => 'Example', 'area' => '臺北市', 'address' => 'Example address',
        'email' => 'hr@example.test', 'contents' => ['公司介紹' => 'Example intro'],
    ];

    private const JOB = [
        'name' => 'Example engineer', 'type' => CompanieJobs::JOB_FULL_TIME,
        'content' => ['scope' => 'Testing', 'remote' => 'Hybrid'],
        'pay' => ['type' => 'Monthly', 'amount' => ['min' => 40000, 'max' => 60000]],
    ];

    private function company(): Companies
    {
        return Companies::create([
            'model_type' => User::class, 'model_id' => $this->loginAsAdmin()->id,
            'name' => 'Owner company', 'active' => true, 'area' => '海外', 'address' => 'Example', 'email' => 'owner@example.test',
        ]);
    }

    public function test_member_can_save_and_edit_without_losing_existing_fields(): void
    {
        Storage::fake('public');
        $owner = User::factory()->user()->create(['email_verified_at' => now()]);
        $this->actingAs($owner)->postJson('/api/companies', self::COMPANY + [
            'model_id' => 1, 'pictures' => [UploadedFile::fake()->image('sample.png')],
        ])->assertCreated()->assertJsonStructure(['data' => ['uuid']]);
        $company = Companies::sole();
        $this->assertSame($owner->id, $company->model_id);
        $this->postJson('/api/jobs', ['companie_id' => $company->id] + self::JOB)->assertCreated();
        $this->assertSame($owner->id, $company->jobs()->sole()->model_id);
        $pictures = $company->pictures;
        Storage::disk('public')->assertExists($pictures[0]['storage']);
        $company->update(['active' => false]);
        $url = '/companie/'.$company->uuid;
        $this->get($url.'/edit')->assertOk()->assertSee('儲存變更');
        $this->patch($url, ['name' => 'Updated', 'model_id' => 1, 'active' => true, 'tax' => '12345678'] + self::COMPANY)
            ->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Updated')->assertSee('Example intro')->assertSee('12345678');
        $this->assertSame($pictures, $company->refresh()->pictures);
        $this->assertFalse((bool) $company->active);
        $this->assertSame($owner->id, $company->model_id);
    }

    public function test_jobs_are_saved_as_private_drafts_and_scoped_to_company(): void
    {
        $company = $this->company();
        $url = '/companie/'.$company->uuid.'/jobs';
        $this->get($url)->assertOk()->assertSee('尚無職缺');
        $this->get($url.'/create')->assertOk()->assertSee('儲存草稿');
        $this->postJson('/api/jobs', self::JOB + [
            'companie_id' => $company->id, 'publish' => true, 'model_id' => 999,
        ])->assertCreated();
        $job = $company->jobs()->sole();
        $this->assertFalse($job->publish);
        $this->assertSame($company->model_id, $job->model_id);
        $this->assertSame('Testing', $job->content['scope']);
        $this->assertSame(40000, $job->pay['amount']['min']);
        $this->get($url)->assertSee('Example engineer')->assertSee('Testing');
        $this->get('/companie/'.$this->company()->uuid.'/jobs')->assertDontSee('Example engineer');
        $this->get($url.'/'.$job->uuid.'/edit')->assertNotFound();
        $this->delete($url.'/'.$job->uuid)->assertNotFound();
        $this->logout();
        $this->get('/companie/'.$company->uuid)->assertDontSee('Example engineer');
        $this->get('/jobs')->assertNotFound();
    }

    public function test_invalid_data_is_rejected_before_writing(): void
    {
        $company = $this->company();
        $this->postJson('/api/companies', ['contents' => ['bad' => ['nested']], 'pictures' => 'bad'] + self::COMPANY)
            ->assertUnprocessable();
        $this->patchJson('/companie/'.$company->uuid, ['area' => 'bad'] + self::COMPANY)->assertUnprocessable();
        $this->patchJson('/companie/'.$company->uuid, ['pictures' => [UploadedFile::fake()->image('test.png')]] + self::COMPANY)
            ->assertUnprocessable()->assertJsonValidationErrors('pictures');
        $this->postJson('/api/companies', ['description' => str_repeat('a', 192)] + self::COMPANY)
            ->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->postJson('/api/jobs', ['companie_id' => $company->id, 'title' => 'Incomplete'])->assertUnprocessable();
        $this->postJson('/api/jobs', ['companie_id' => $company->id, 'pay' => ['amount' => ['min' => 10, 'max' => 2]]] + self::JOB)
            ->assertUnprocessable();
        $this->assertDatabaseCount('companies', 1);
        $this->assertSame('Owner company', $company->refresh()->name);
        $this->assertDatabaseCount('companie_jobs', 0);
    }

    public function test_failed_writes_never_return_success_or_leave_new_images(): void
    {
        Storage::fake('public');
        $company = $this->company();
        Companies::creating(fn () => false);
        $this->postJson('/api/companies', self::COMPANY + ['pictures' => [UploadedFile::fake()->image('test.png')]])
            ->assertServerError();
        $this->assertSame([], Storage::disk('public')->allFiles());
        CompanieJobs::creating(fn () => false);
        $this->postJson('/api/jobs', ['companie_id' => $company->id] + self::JOB)->assertServerError();
        $this->assertDatabaseCount('companies', 1);
        $this->assertDatabaseCount('companie_jobs', 0);
    }

    public function test_missing_inactive_and_mismatched_owners_are_rejected(): void
    {
        $company = $this->company();
        $job = ['companie_id' => $company->id] + self::JOB;
        $this->get('/companie/unknown/jobs')->assertNotFound();
        $this->postJson('/api/jobs', ['companie_id' => $company->id + 1] + self::JOB)->assertNotFound();
        $company->update(['active' => false]);
        $this->postJson('/api/jobs', $job)->assertForbidden();
        $company->update(['active' => true, 'model_type' => Companies::class]);
        $this->postJson('/api/jobs', $job)->assertForbidden();
        $this->patchJson('/companie/'.$company->uuid, self::COMPANY)->assertForbidden();
        $this->assertDatabaseCount('companie_jobs', 0);
    }

    public function test_unauthorized_users_cannot_write(): void
    {
        $company = $this->company();
        $url = '/companie/'.$company->uuid;
        $job = ['companie_id' => $company->id] + self::JOB;
        $this->logout();
        $this->postJson('/api/companies', self::COMPANY)->assertUnauthorized();
        $this->postJson('/api/jobs', $job)->assertUnauthorized();
        $this->actingAs(User::factory()->user()->unconfirmed()->create())
            ->postJson('/api/companies', self::COMPANY)->assertForbidden();
        $this->actingAs(User::factory()->user()->create(['email_verified_at' => now()]));
        $this->get($url.'/jobs')->assertRedirect();
        $this->get($url.'/jobs/create')->assertRedirect();
        $this->patchJson($url, self::COMPANY)->assertForbidden();
        $this->postJson('/api/jobs', $job)->assertForbidden();
        $this->loginAsAdmin();
        $company->update(['blockade' => true]);
        $this->postJson('/api/jobs', $job)->assertForbidden();
        $this->patchJson($url, self::COMPANY)->assertForbidden();
        $this->assertSame('Owner company', $company->refresh()->name);
        $this->assertDatabaseCount('companies', 1);
        $this->assertDatabaseCount('companie_jobs', 0);
    }
}
