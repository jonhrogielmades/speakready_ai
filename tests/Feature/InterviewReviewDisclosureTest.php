<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InterviewReviewDisclosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_and_mobile_setup_show_cv_upload_without_score_disclaimer(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'status' => 'active']);
        $mobileAgent = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1';

        foreach ([null, $mobileAgent] as $userAgent) {
            $client = $this->actingAs($user);
            if ($userAgent !== null) {
                $client = $client->withHeader('User-Agent', $userAgent);
            }

            $client->get(route('interview.setup'))
                ->assertOk()
                ->assertSee('enctype="multipart/form-data"', false)
                ->assertSee('name="resume_file"', false)
                ->assertSee('structured digital mock interview');

            $client->get(route('user.feedback'))
                ->assertOk()
                ->assertDontSee('Practice score only.')
                ->assertDontSee('does not predict or guarantee employment');
        }
    }
}
