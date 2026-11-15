<?php

namespace Tests\Feature\Api;

use App\Models\ActivityLog;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * "Ask HR to reset my password": the sign-in page sends an email; only a matching account
 * creates a request and notifies HR; the answer is the same either way. HR gives a temporary
 * password (shown once) and the person must choose their own before using the app.
 */
class PasswordResetRequestApiTest extends TestCase
{
    use RefreshDatabase;

    private const SAME_ANSWER = 'If this email belongs to an account, HR has been notified.';

    private function ask(string $email)
    {
        return $this->postJson('/api/auth/reset-requests', ['email' => $email]);
    }

    public function test_a_matching_email_creates_one_request_and_notifies_hr_and_admin(): void
    {
        $staff = $this->makeEmployee();
        $hr = User::factory()->create(['role' => 'hr']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->ask($staff->user->email)->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, self::SAME_ANSWER));
        $this->ask($staff->user->email)->assertOk(); // asking again: still one request, no second bell

        $this->assertSame(1, PasswordResetRequest::where('user_id', $staff->user_id)->where('status', 'pending')->count());
        foreach ([$hr, $admin] as $user) {
            $this->assertSame(1, $user->notifications()->count());
            $this->assertSame('password_reset_requested', $user->notifications()->first()->data['event']);
        }
        $this->assertSame(0, $staff->user->notifications()->count());
    }

    public function test_an_unknown_email_gets_the_same_answer_and_is_only_logged(): void
    {
        $hr = User::factory()->create(['role' => 'hr']);

        $this->ask('nobody@example.com')->assertOk()->assertJsonPath('message', fn ($m) => str_starts_with($m, self::SAME_ANSWER));

        $this->assertSame(0, PasswordResetRequest::count());
        $this->assertSame(0, $hr->notifications()->count());
        $this->assertTrue(ActivityLog::where('description', 'like', '%unknown email: nobody@example.com%')->exists());
    }

    public function test_removed_accounts_do_not_match_and_bad_input_is_refused(): void
    {
        $gone = $this->makeEmployee();
        $gone->user->delete();

        $this->ask($gone->user->email)->assertOk();
        $this->assertSame(0, PasswordResetRequest::count());

        $this->ask('not-an-email')->assertStatus(422)->assertJsonPath('code', 'validation_error');
    }

    public function test_asking_is_rate_limited(): void
    {
        foreach (range(1, 3) as $i) {
            $this->ask("x{$i}@example.com")->assertOk();
        }
        $this->ask('x4@example.com')->assertStatus(429);
    }

    public function test_hr_resets_it_and_the_person_must_choose_a_new_password(): void
    {
        $staff = $this->makeEmployee();
        $hr = User::factory()->create(['role' => 'hr']);
        $this->ask($staff->user->email);
        $request = PasswordResetRequest::first();

        Sanctum::actingAs($hr);
        $this->getJson('/api/password-requests')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.user.email', $staff->user->email);

        $res = $this->postJson("/api/password-requests/{$request->id}/reset")->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.handled_by', $hr->name);
        $temporary = $res->json('temporary_password');
        $this->assertSame(10, strlen($temporary));

        $user = $staff->user->fresh();
        $this->assertTrue(Hash::check($temporary, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(ActivityLog::where('description', 'like', "Reset the password of {$user->name}%")->exists());
        $this->assertFalse(ActivityLog::where('description', 'like', "%{$temporary}%")->exists()); // never logged

        // Handled: can't be handled again.
        $this->postJson("/api/password-requests/{$request->id}/dismiss")->assertStatus(422)->assertJsonPath('code', 'wrong_stage');
    }

    public function test_after_a_reset_only_changing_the_password_works(): void
    {
        $user = $this->makeEmployee()->user;
        $temporary = app(PasswordResetService::class)->reset(User::factory()->create(['role' => 'hr']), $user);

        // Signed in with the temporary password (as the SPA does): only changing it works.
        $this->withHeader('Origin', 'http://localhost')->postJson('/api/auth/login', ['email' => $user->email, 'password' => $temporary])->assertOk()
            ->assertJsonPath('data.user.must_change_password', true);
        $this->getJson('/api/dashboard')->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->getJson('/api/auth/me')->assertOk();
        $this->getJson('/api/notifications/unread-count')->assertOk();

        $this->putJson('/api/profile/password', ['current_password' => $temporary, 'password' => $temporary, 'password_confirmation' => $temporary])
            ->assertStatus(422)->assertJsonValidationErrors('password'); // must be a new one
        $this->putJson('/api/profile/password', ['current_password' => $temporary, 'password' => 'my-own-pass-1', 'password_confirmation' => 'my-own-pass-1'])
            ->assertOk();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->getJson('/api/dashboard')->assertOk();
    }

    public function test_hr_can_dismiss_a_request(): void
    {
        $staff = $this->makeEmployee();
        $this->ask($staff->user->email);
        $request = PasswordResetRequest::first();
        $oldHash = $staff->user->fresh()->password;

        Sanctum::actingAs(User::factory()->create(['role' => 'hr']));
        $this->postJson("/api/password-requests/{$request->id}/dismiss")->assertOk()->assertJsonPath('data.status', 'dismissed');

        $this->assertSame($oldHash, $staff->user->fresh()->password);
        $this->assertFalse($staff->user->fresh()->must_change_password);
    }

    public function test_hr_can_reset_straight_from_the_employee_page_and_open_requests_close(): void
    {
        $staff = $this->makeEmployee();
        $this->ask($staff->user->email);

        Sanctum::actingAs(User::factory()->create(['role' => 'hr']));
        $temporary = $this->postJson("/api/employees/{$staff->id}/reset-password")->assertOk()->json('temporary_password');

        $this->assertTrue(Hash::check($temporary, $staff->user->fresh()->password));
        $this->assertSame('done', PasswordResetRequest::first()->status);
    }

    public function test_only_an_admin_handles_an_admins_password(): void
    {
        $admin = $this->makeEmployee(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $hr = User::factory()->create(['role' => 'hr']);

        $this->ask($admin->user->email);
        $this->assertSame(0, $hr->notifications()->count()); // only Admins are told
        $this->assertSame(1, $otherAdmin->notifications()->count());
        $request = PasswordResetRequest::first();

        Sanctum::actingAs($hr);
        $this->getJson('/api/password-requests')->assertJsonPath('meta.total', 0);
        $this->postJson("/api/password-requests/{$request->id}/reset")->assertForbidden();
        $this->postJson("/api/employees/{$admin->id}/reset-password")->assertForbidden();

        Sanctum::actingAs($otherAdmin);
        $this->postJson("/api/password-requests/{$request->id}/reset")->assertOk();
    }

    public function test_nobody_resets_their_own_and_employees_cannot_reset_at_all(): void
    {
        $hrEmployee = $this->makeEmployee(['role' => 'hr']);
        $staff = $this->makeEmployee();

        Sanctum::actingAs($hrEmployee->user);
        $this->postJson("/api/employees/{$hrEmployee->id}/reset-password")->assertStatus(422)->assertJsonPath('code', 'own_account');

        Sanctum::actingAs($staff->user);
        $this->getJson('/api/password-requests')->assertForbidden();
        $this->postJson("/api/employees/{$hrEmployee->id}/reset-password")->assertForbidden();
    }

    public function test_temporary_passwords_avoid_look_alike_characters(): void
    {
        foreach (range(1, 20) as $i) {
            $this->assertMatchesRegularExpression('/^[a-km-np-zA-HJ-NP-Z2-9]{10}$/', PasswordResetService::temporaryPassword());
        }
    }
}
