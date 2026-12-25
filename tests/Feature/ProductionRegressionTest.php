<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AiTransactionParserService;
use App\Services\InsightService;
use App\Services\TransactionParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ProductionRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\CategorySeeder::class);
        config(['jwt.secret' => str_repeat('a', 64)]);
        $this->user = $this->makeUser(100000);
        $this->headers = $this->auth($this->user);
    }

    private function makeUser(int $balance): User
    {
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance_cents' => $balance, 'status' => Wallet::STATUS_ACTIVE]);

        return $user;
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user), 'Accept' => 'application/json'];
    }

    private function balance(): int
    {
        return (int) Wallet::where('user_id', $this->user->id)->value('balance_cents');
    }

    private function addTransaction(string $type, int $amount, array $extra = []): int
    {
        return $this->postJson('/api/v1/transactions', $extra + [
            'type' => $type, 'amount' => $amount, 'description' => 'Tes',
            'category' => $type === 'income' ? 'GAJI' : 'MAKANAN',
        ], $this->headers)->assertCreated()->json('data.id');
    }

    public function test_api_errors_never_expose_internals_even_in_debug(): void
    {
        config(['app.debug' => true]);
        $this->mock(InsightService::class)->shouldReceive('getInsights')->andThrow(new \RuntimeException('secret /home/path'));
        $token = ['Authorization' => $this->headers['Authorization']];

        foreach (['/api/v1/insights' => 500, '/api/v1/dashboard' => 401, '/api/v1/none' => 404] as $url => $status) {
            // Without an Accept header, as a browser would send it.
            $response = $this->get($url, $status === 401 ? ['Authorization' => ''] : $token)->assertStatus($status)->assertJsonPath('success', false);
            $this->assertSame(['success', 'status', 'data', 'message'], array_keys($response->json()));
            $this->assertStringNotContainsString('secret', $response->content());
        }
    }

    public function test_token_stops_working_after_password_change(): void
    {
        $this->getJson('/api/v1/auth/me', $this->headers)->assertOk();
        $this->user->forceFill(['password_changed_at' => now()->addMinute()])->save();
        $this->getJson('/api/v1/auth/me', $this->headers)->assertUnauthorized();
    }

    public function test_logout_works_and_revokes_the_token(): void
    {
        $this->postJson('/api/v1/auth/logout', [], $this->headers)->assertOk()->assertCookieExpired('token');
        $this->getJson('/api/v1/auth/me', $this->headers)->assertUnauthorized();
    }

    public function test_refresh_issues_a_working_token(): void
    {
        $token = $this->postJson('/api/v1/auth/refresh', [], $this->headers)->assertOk()->json('data.access_token');
        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertOk();
    }

    public function test_auth_cookie_is_http_only_and_same_site_lax(): void
    {
        $user = User::factory()->create(['password' => 'password123', 'is_verified' => true]);
        $cookie = $this->postJson('https://api-zaku.abysoft.my.id/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])
            ->assertOk()->headers->getCookies()[0];

        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertTrue($cookie->isHttpOnly() && $cookie->isSecure());
        $this->assertSame('.abysoft.my.id', $cookie->getDomain());
    }

    public function test_login_is_rate_limited(): void
    {
        $body = ['email' => 'x@example.com', 'password' => 'wrong'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', $body)->assertUnauthorized();
        }
        $this->postJson('/api/v1/auth/login', $body)->assertStatus(429)->assertJsonPath('success', false);
    }

    public function test_users_behind_one_ip_do_not_block_each_other(): void
    {
        config(['security.rate_limits.api' => 2]);
        $other = $this->auth($this->makeUser(0));
        $this->getJson('/api/v1/categories', $this->headers)->assertOk();
        $this->getJson('/api/v1/categories', $this->headers)->assertOk();
        $this->getJson('/api/v1/categories', $this->headers)->assertStatus(429);
        $this->getJson('/api/v1/categories', $other)->assertOk();
    }

    public function test_monthly_budget_repeats_and_counts_the_whole_month(): void
    {
        $user = $this->makeUser(0);
        $this->travelTo('2026-11-20 10:00:00');
        $this->headers = $this->auth($user);
        $this->addTransaction('expense', 30000, ['transaction_date' => '2026-11-05 10:00:00']);
        $this->postJson('/api/v1/budgets', ['category' => 'MAKANAN', 'amount' => 50000, 'period' => 'monthly'], $this->headers)->assertCreated();
        $this->getJson('/api/v1/budgets/progress', $this->headers)->assertJsonPath('data.0.spent', 30000);

        $this->travelTo('2026-12-10 10:00:00');
        $this->headers = $this->auth($user);
        $this->getJson('/api/v1/budgets/progress', $this->headers)->assertJsonPath('data.0.spent', 0);
        $this->addTransaction('expense', 25000, ['transaction_date' => '2026-12-10 09:00:00']);
        $this->getJson('/api/v1/budgets/progress', $this->headers)
            ->assertJsonPath('data.0.spent', 25000)
            ->assertJsonPath('data.0.period_end', '2026-12-31');
        // 55.000 over two months must not raise a 100% alert on a 50.000 monthly budget.
        $this->assertDatabaseMissing('notifications', ['type' => 'budget_risk']);
    }

    public function test_long_user_agent_is_truncated(): void
    {
        $this->withHeaders(['User-Agent' => str_repeat('a', 600)]);
        $this->addTransaction('income', 1000);
        $this->assertSame(255, strlen(DB::table('activity_logs')->latest('id')->value('user_agent')));
    }

    public function test_cors_allows_only_the_frontend(): void
    {
        $origin = fn (string $o) => $this->getJson('/api/v1/health', ['Origin' => $o])->headers->get('Access-Control-Allow-Origin');
        $this->assertSame('https://zaku.abysoft.my.id', $origin('https://zaku.abysoft.my.id'));
        $this->assertNull($origin('http://evil.abysoft.my.id'));
    }

    public function test_only_admins_can_post_changelogs(): void
    {
        $this->postJson('/api/v1/changelogs', ['title' => 'x'], $this->headers)->assertForbidden();
        $this->user->forceFill(['role' => 'admin'])->save();
        $this->postJson('/api/v1/changelogs', ['title' => 'x'], $this->headers)->assertCreated();
    }

    public function test_admin_can_delete_category(): void
    {
        $this->user->forceFill(['role' => 'admin'])->save();
        $id = Category::where('name', 'HIBURAN')->value('id');
        $this->deleteJson("/api/v1/categories/{$id}", [], $this->headers)->assertOk();
    }

    public function test_balance_may_go_negative(): void
    {
        $this->addTransaction('expense', 150000);
        $this->assertSame(-50000, $this->balance());

        $id = $this->addTransaction('income', 60000);
        $this->putJson("/api/v1/transactions/{$id}", ['amount' => 70000], $this->headers)->assertOk();
        $this->assertSame(20000, $this->balance());

        $this->deleteJson("/api/v1/transactions/{$id}", [], $this->headers)->assertOk()->assertJsonPath('data.balance', -50000);
    }

    public function test_detail_returns_the_transaction_date(): void
    {
        $id = $this->addTransaction('income', 1000, ['transaction_date' => '2026-01-15']);
        $date = $this->getJson("/api/v1/transactions/{$id}", $this->headers)->assertOk()->json('data.transaction_date');
        $this->assertStringStartsWith('2026-01-15', $date);
    }

    public function test_csv_export(): void
    {
        $this->addTransaction('income', 25000, ['description' => '=1+1', 'transaction_date' => '2026-01-15']);
        $other = $this->makeUser(0);
        Transaction::create(['wallet_id' => $other->wallet->id, 'type' => 'income', 'amount' => 1, 'description' => 'RAHASIA', 'transaction_date' => now()]);

        $csv = $this->get('/api/v1/export/transactions-csv', $this->headers)->assertOk()->streamedContent();
        $this->assertStringContainsString("2026-01-15,Pemasukan,GAJI,25000,'=1+1,manual", $csv);
        $this->assertStringNotContainsString('RAHASIA', $csv);
    }

    public function test_monthly_budget_change_shows_on_dashboard_immediately(): void
    {
        $this->getJson('/api/v1/dashboard', $this->headers)->assertOk();
        $this->putJson('/api/v1/user/budget', ['monthly_budget' => 777000, 'amount' => 777000], $this->headers)->assertOk();
        $this->getJson('/api/v1/dashboard', $this->headers)->assertJsonPath('data.monthly_budget', 777000);
    }

    public function test_onboarding_completes(): void
    {
        $this->postJson('/api/v1/onboarding/step1', ['full_name' => 'Budi'], $this->headers)->assertOk();
        $this->postJson('/api/v1/onboarding/step2', ['monthly_budget' => 1000000, 'theme_preference' => 'system'], $this->headers)->assertOk();
        $this->postJson('/api/v1/onboarding/step3', ['initial_balance' => 5000], $this->headers)->assertOk();
        $this->assertSame(105000, $this->balance());
    }

    public function test_resumed_recurring_does_not_backfill(): void
    {
        $recurring = RecurringTransaction::create([
            'user_id' => $this->user->id, 'wallet_id' => $this->user->wallet->id, 'type' => 'expense', 'amount_cents' => 1000,
            'description' => 'Kopi', 'frequency' => 'daily', 'interval_value' => 1, 'start_date' => today()->subDays(10),
            'next_execution_date' => today()->subDays(5), 'end_date' => today()->addYear(), 'status' => 'paused',
        ]);

        $this->putJson("/api/v1/recurring-transactions/{$recurring->id}", ['status' => 'active', 'end_date' => null], $this->headers)
            ->assertOk()
            ->assertJsonPath('data.next_execution_date', today()->toDateString())
            ->assertJsonPath('data.end_date', null);
    }

    public function test_forgot_password_sends_a_link_and_survives_mail_failure(): void
    {
        config(['app.frontend_url' => 'https://zaku.test']);
        Mail::shouldReceive('raw')->once()->withArgs(fn ($body) => str_contains($body, 'https://zaku.test/reset-password#email='));
        $first = $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->user->email])->assertOk();

        Mail::shouldReceive('raw')->andThrow(new \RuntimeException('smtp down'));
        $this->postJson('/api/v1/auth/forgot-password', ['email' => $this->user->email])->assertOk();

        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'none@example.com'])->assertOk();
        $this->assertSame($first->json('message'), $unknown->json('message'));
    }

    public function test_email_verification_flow_when_enabled(): void
    {
        config(['app.feature_email_verification' => true]);
        Mail::fake();
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Baru', 'email' => 'baru@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated()->assertJsonPath('data.token', null);

        $user = User::where('email', 'baru@example.com')->first();
        $this->postJson('/api/v1/auth/verify-email', ['email' => $user->email, 'code' => $user->verification_code])->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password123'])->assertOk();
    }

    public function test_ai_chat_records_several_transactions(): void
    {
        $food = Category::where('name', 'MAKANAN')->first();
        $ai = Mockery::mock(AiTransactionParserService::class);
        $ai->shouldReceive('parse')->andReturn(['provider' => 'groq', 'response' => null, 'transactions' => [
            ['description' => 'Kopi', 'amount' => 10000, 'category' => $food, 'type' => 'expense'],
            ['description' => 'Roti', 'amount' => 5000, 'category' => $food, 'type' => 'expense'],
        ]]);
        $this->app->instance(AiTransactionParserService::class, $ai);

        $this->postJson('/api/v1/ai/chat', ['message' => 'kopi 10rb dan roti 5rb'], $this->headers)
            ->assertCreated()->assertJsonPath('data.count', 2);
        $this->assertSame(85000, $this->balance());
    }

    public function test_parser_edge_cases(): void
    {
        $cases = [
            ['Beli coffee 20rb', 20000, 'expense'],
            ['Beli 2 kopi 25000', 25000, 'expense'],
            ['Gajian 1.5jt', 1500000, 'income'],
            ['Bayar kos 1,25 juta', 1250000, 'expense'],
            ['Belanja 1.500 ribu', 1500000, 'expense'],
            ['Bayar listrik Rp 250.000', 250000, 'expense'],
        ];
        foreach ($cases as [$message, $amount, $type]) {
            $parsed = app(TransactionParserService::class)->parse($message);
            $this->assertSame([$amount, $type], [$parsed['amount'], $parsed['type']], $message);
        }
    }
}
