<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AgentIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatUsageTest extends TestCase
{
    use RefreshDatabase;

    private function payload(): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'status' => 'completed',
            'openai_calls' => 2, 'openai_failed' => 0, 'openai_missing_usage' => 0,
            'input_tokens' => 25, 'output_tokens' => 5, 'cached_input_tokens' => 3,
            'serpapi_calls' => 4, 'serpapi_failed' => 1,
        ];
    }

    private function headers(User $user): array
    {
        return ['X-Internal-Token' => 'test-token', 'X-Agent-Identity' => AgentIdentity::issue($user->id)];
    }

    public function test_records_only_counts_for_verified_user_and_rejects_bad_data(): void
    {
        $user = User::factory()->create();
        $payload = $this->payload();
        $this->postJson('/api/internal/usage', $payload)->assertUnauthorized();
        $this->postJson('/api/internal/usage', [...$payload, 'serpapi_failed' => 5], $this->headers($user))
            ->assertUnprocessable();
        $this->postJson('/api/internal/usage', [...$payload, 'user_id' => 999, 'content' => 'secret'], $this->headers($user))
            ->assertCreated();
        $this->assertDatabaseHas('chat_usage', ['user_id' => $user->id, 'request_id' => $payload['request_id'], 'serpapi_calls' => 4]);
        $this->assertDatabaseCount('chat_usage', 1);
        $user->delete();
        $this->assertDatabaseCount('chat_usage', 0);
    }

    public function test_report_and_retention_use_30_days(): void
    {
        $user = User::factory()->create();
        $headers = $this->headers($user);
        $payload = $this->payload();
        $this->postJson('/api/internal/usage', $payload, $headers)->assertCreated();
        DB::table('chat_usage')->where('request_id', $payload['request_id'])->update(['created_at' => now()->subDays(31)]);
        $latest = $this->payload();
        $this->postJson('/api/internal/usage', $latest, $headers)->assertCreated();
        $this->assertDatabaseCount('chat_usage', 1);
        $this->artisan('usage:report', ['--user' => $user->id])->expectsOutputToContain('Conteggi osservati')->assertSuccessful();
        $this->artisan('usage:report', ['--user' => $user->id, '--details' => true])
            ->expectsOutputToContain($latest['request_id'])->assertSuccessful();
        DB::table('chat_usage')->update(['created_at' => now()->subDays(31)]);
        $this->artisan('usage:prune')->assertSuccessful();
        $this->assertDatabaseCount('chat_usage', 0);
    }
}
