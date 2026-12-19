<?php

namespace Tests\Feature;

use App\Models\AgentShortcut;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AgentShortcutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RoleSeeder::class);
    }

    public function test_user_can_crud_agent_shortcuts_and_persist_across_sessions(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('Agent');

        // Sesi 1 (mis. browser A): tambah shortcut link eskalasi
        Sanctum::actingAs($agent);

        $createRes = $this->postJson('/api/agent-shortcuts', [
            'name'        => 'Form Eskalasi Core Network',
            'url'         => 'forms.gle/abc123',
            'category'    => 'Eskalasi',
            'description' => 'Form eskalasi tim NOC pusat',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Form Eskalasi Core Network')
            ->assertJsonPath('data.url', 'https://forms.gle/abc123')
            ->assertJsonPath('data.user_id', $agent->id);

        $shortcutId = $createRes->json('data.id');
        $this->assertDatabaseHas('agent_shortcuts', [
            'id'      => $shortcutId,
            'user_id' => $agent->id,
            'name'    => 'Form Eskalasi Core Network',
            'url'     => 'https://forms.gle/abc123',
        ]);

        // Sesi 2 (simulasi cek di browser lain dengan akun sama via token baru)
        $freshToken = $agent->createToken('browser-b')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $listRes = $this->withHeader('Authorization', 'Bearer ' . $freshToken)
            ->getJson('/api/agent-shortcuts');

        $listRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $shortcutId)
            ->assertJsonPath('data.0.url', 'https://forms.gle/abc123');

        // Update & delete
        Sanctum::actingAs($agent);
        $this->putJson("/api/agent-shortcuts/{$shortcutId}", [
            'name'        => 'Portal Eskalasi NOC',
            'url'         => 'https://noc.iconnet.id/eskalasi',
            'category'    => 'Portal',
            'description' => 'Update portal',
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Portal Eskalasi NOC')
            ->assertJsonPath('data.category', 'Portal');

        $this->deleteJson("/api/agent-shortcuts/{$shortcutId}")
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('agent_shortcuts', ['id' => $shortcutId]);
    }

    public function test_shortcuts_are_isolated_per_user_account(): void
    {
        $agent1 = User::factory()->create();
        $agent1->assignRole('Agent');

        $agent2 = User::factory()->create();
        $agent2->assignRole('Agent');

        $owned = AgentShortcut::create([
            'user_id'  => $agent1->id,
            'name'     => 'Link Pribadi Agent 1',
            'url'      => 'https://portal1.example.com',
            'category' => 'Eskalasi',
        ]);

        // Agent 2 tidak boleh melihat, mengubah, atau menghapus milik Agent 1
        Sanctum::actingAs($agent2);

        $this->getJson('/api/agent-shortcuts')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->putJson("/api/agent-shortcuts/{$owned->id}", [
            'name' => 'Hack',
            'url'  => 'https://evil.example.com',
        ])->assertStatus(403);

        $this->deleteJson("/api/agent-shortcuts/{$owned->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('agent_shortcuts', ['id' => $owned->id]);
    }

    public function test_invalid_or_unsafe_url_is_rejected_and_sync_deduplicates(): void
    {
        $this->getJson('/api/agent-shortcuts')->assertStatus(401);

        $agent = User::factory()->create();
        $agent->assignRole('Agent');
        Sanctum::actingAs($agent);

        $this->postJson('/api/agent-shortcuts', [
            'name' => 'XSS Link',
            'url'  => 'javascript:alert(1)',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['url']);

        AgentShortcut::create([
            'user_id'  => $agent->id,
            'name'     => 'Existing Portal',
            'url'      => 'https://portal.example.com',
            'category' => 'Portal',
        ]);

        $syncRes = $this->postJson('/api/agent-shortcuts/sync', [
            'items' => [
                [
                    'name'     => 'Duplicate Portal',
                    'url'      => 'https://portal.example.com',
                    'category' => 'Portal',
                ],
                [
                    'name'        => 'Sheet Eskalasi',
                    'url'         => 'docs.google.com/spreadsheets/d/123',
                    'category'    => 'Spreadsheet',
                    'description' => 'Rekap harian',
                ],
            ],
        ]);

        $syncRes->assertStatus(200)
            ->assertJsonPath('imported_count', 1)
            ->assertJsonCount(2, 'data');

        // Pencarian & filter kategori
        $this->getJson('/api/agent-shortcuts?category=Spreadsheet&search=Rekap')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Sheet Eskalasi');
    }
}
