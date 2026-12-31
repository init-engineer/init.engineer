<?php

namespace Tests\Feature;

use App\Domains\Companie\Models\Companies;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompanieMemberAboutTest extends TestCase
{
    public function test_about_defaults_only_when_omitted_and_preserves_explicit_text(): void
    {
        $user = $this->getMasterAdmin();
        $owner = ['model_type' => $user->getMorphClass(), 'model_id' => $user->getKey()];
        $company = Companies::create($owner + [
            'name' => 'Example',
            'area' => '臺北市',
            'address' => 'Example address',
            'email' => 'company@example.test',
        ]);
        $member = $owner + ['name' => 'Member', 'office' => 'Engineer'];

        // Exercise the database default independently of Eloquent attributes.
        $id = DB::table('companie_members')->insertGetId($member + [
            'companie_id' => $company->getKey(),
            'picture' => '{}',
        ]);
        $this->assertSame('Undefined.', $company->members()->findOrFail($id)->about);

        foreach (['', str_repeat('工程師', 8000)] as $about) {
            $saved = $company->members()->create($member + ['about' => $about]);
            $this->assertSame($about, $saved->refresh()->about);
        }

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');
        $company->members()->create($member + ['about' => null]);
    }
}
