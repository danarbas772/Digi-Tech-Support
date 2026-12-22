<?php

namespace Tests\Feature;

use App\Models\AgentShortcut;
use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\Gangguan;
use App\Models\OperationalTemplate;
use App\Models\User;
use App\Models\UserImportBatch;
use App\Models\UserImportItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserImportRollbackTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'SPV', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'DC', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Management', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'TS', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Agent', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Non-CSO', 'guard_name' => 'sanctum']);

        $this->admin = User::factory()->create([
            'name'     => 'Admin Rollback Test',
            'email'    => 'admin.rb@ts.internal',
            'jabatan'  => null,
        ]);
        $this->admin->assignRole('Admin');
    }

    public function test_preview_detects_period_creates_single_batch_across_chunks_and_archives_file(): void
    {
        Storage::fake('public');

        $csv = "NAMA,JK,LAYANAN,SIP\nANDI PRATAMA,L,CSO INBOUND,andi.pratama\nCICI LESTARI,P,CSO OUTBOUND,cici.lestari\n";
        $file = UploadedFile::fake()->createWithContent('PLOTINGAN_FEBRUARI_2026.csv', $csv);

        $previewRes = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/users/import/preview', ['file' => $file]);

        $previewRes->assertStatus(200)
            ->assertJsonPath('detected_tahun', 2026)
            ->assertJsonPath('detected_bulan', 2)
            ->assertJsonPath('detected_period_label', 'Februari 2026')
            ->assertJsonPath('total', 2);

        $startRes = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/users/import/batches', [
                'tahun'             => 2026,
                'bulan'             => 2,
                'notes'             => 'Plotingan awal Feb',
                'original_filename' => 'PLOTINGAN_FEBRUARI_2026.csv',
                'file'              => UploadedFile::fake()->createWithContent('PLOTINGAN_FEBRUARI_2026.csv', $csv),
            ]);

        $startRes->assertStatus(201);
        $batchId = $startRes->json('batch.id');

        $rows = $previewRes->json('data');

        // Kirim dalam 2 chunk terpisah ke 1 batch yang sama
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import', [
                'import_batch_id' => $batchId,
                'users'           => [$rows[0]],
            ])->assertStatus(200);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import', [
                'import_batch_id' => $batchId,
                'users'           => [$rows[1]],
            ])->assertStatus(200);

        $batch = UserImportBatch::findOrFail($batchId);
        $this->assertEquals(2, $batch->total_count);
        $this->assertEquals(2, $batch->inserted_count);
        $this->assertEquals('active', $batch->status);
        $this->assertNotNull($batch->file_path);
        Storage::disk('public')->assertExists($batch->file_path);

        // Download file arsip asli harus berhasil dan tidak mengubah isi
        $dlRes = $this->actingAs($this->admin, 'sanctum')
            ->get("/api/users/import/batches/{$batchId}/file");
        $dlRes->assertStatus(200);
    }

    public function test_rollback_february_restores_january_with_low_impact_on_relations(): void
    {
        // 1. Seed kondisi awal JANUARI 2026
        $janBatchRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import', [
                'tahun' => 2026,
                'bulan' => 1,
                'users' => [
                    [
                        'name'        => 'ANDI JANUARI',
                        'email'       => 'andi.januari@ts.internal',
                        'gender'      => 'PRIA',
                        'jabatan'     => 'CSO INBOUND',
                        'role'        => 'Agent',
                        'join_date'   => '2024-01-10',
                        'team_leader' => 'TL ALPHA',
                        'password'    => 'jan_secret',
                    ],
                    [
                        'name'        => 'DEDI AKTIF',
                        'email'       => 'dedi.aktif@ts.internal',
                        'gender'      => 'PRIA',
                        'jabatan'     => 'CSO OUTBOUND',
                        'role'        => 'Agent',
                        'join_date'   => '2024-02-01',
                        'team_leader' => 'TL ALPHA',
                    ],
                ],
            ]);
        $janBatchRes->assertStatus(200);
        $janBatchId = $janBatchRes->json('batch_id');

        $andi = User::where('email', 'andi.januari@ts.internal')->firstOrFail();
        $dedi = User::where('email', 'dedi.aktif@ts.internal')->firstOrFail();

        // Buat data operasional & pemakaian kuota pada Andi agar teruji low-impact mitigation
        $kuotaAndi = CutiKuota::where('user_id', $andi->id)->where('tahun', 2026)->firstOrFail();
        $kuotaAndi->update([
            'cuti_diambil'        => 2,
            'sisa_cuti'           => 10,
            'kehadiran_pct'       => 98.50,
            'ketepatan_hadir_pct' => 99.00,
        ]);

        Gangguan::create([
            'ticket_number' => 'TK-JAN-001',
            'judul'         => 'Tiket Andi Januari',
            'deskripsi'     => 'Detail',
            'status'        => 'open',
            'kategori'      => 'BOTIKA',
            'priority'      => 'medium',
            'created_by'    => $andi->id,
        ]);
        AgentShortcut::create([
            'user_id'  => $andi->id,
            'name'     => 'Link Eskalasi Andi',
            'url'      => 'https://example.com/andi',
            'category' => 'Eskalasi',
        ]);
        OperationalTemplate::create([
            'user_id'  => $andi->id,
            'title'    => 'Template Andi',
            'category' => 'Teknis',
            'content'  => '<p>Isi</p>',
        ]);
        CutiRequest::create([
            'user_id'         => $andi->id,
            'nama'            => $andi->name,
            'layanan'         => 'CSO INBOUND',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2026-02-10',
            'end_date'        => '2026-02-11',
            'dates_requested' => ['2026-02-10', '2026-02-11'],
            'total_days'      => 2,
            'status'          => 'APPROVED_SESUAI',
        ]);

        // 2. Upload FEBRUARI 2026 yang mengandung kesalahan:
        // - Andi salah mutasi ke Management / NON CSO - TEAM LEADER
        // - Dedi salah ditandai RESIGN
        // - Budi user baru tanpa relasi apa pun
        // - Sari user baru tapi sempat membuat tiket & cuti sebelum ditarik
        $febBatchRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import', [
                'tahun' => 2026,
                'bulan' => 2,
                'users' => [
                    [
                        'name'        => 'ANDI JANUARI',
                        'email'       => 'andi.januari@ts.internal',
                        'gender'      => 'PRIA',
                        'jabatan'     => 'NON CSO - MIDDLE MANAGEMENT TEAM LEADER',
                        'role'        => 'Management',
                        'team_leader' => 'TL SALAH',
                    ],
                    [
                        'name'          => 'DEDI AKTIF',
                        'email'         => 'dedi.aktif@ts.internal',
                        'gender'        => 'PRIA',
                        'jabatan'       => 'RESIGN',
                        'is_resign_row' => true,
                    ],
                    [
                        'name'    => 'BUDI BARU BERSIH',
                        'email'   => 'budi.baru@ts.internal',
                        'gender'  => 'PRIA',
                        'jabatan' => 'CSO INBOUND',
                        'role'    => 'Agent',
                    ],
                    [
                        'name'    => 'SARI BARU PUNYA TIKET',
                        'email'   => 'sari.baru@ts.internal',
                        'gender'  => 'WANITA',
                        'jabatan' => 'CSO INBOUND',
                        'role'    => 'Agent',
                    ],
                ],
            ]);
        $febBatchRes->assertStatus(200);
        $febBatchId = $febBatchRes->json('batch_id');

        $budi = User::where('email', 'budi.baru@ts.internal')->firstOrFail();
        $sari = User::where('email', 'sari.baru@ts.internal')->firstOrFail();

        // Sari membuat tiket & pengajuan cuti sebelum Februari ditarik
        Gangguan::create([
            'ticket_number' => 'TK-FEB-SARI',
            'judul'         => 'Tiket Sari Feb',
            'deskripsi'     => 'Detail',
            'status'        => 'open',
            'kategori'      => 'BOTIKA',
            'priority'      => 'medium',
            'created_by'    => $sari->id,
        ]);
        CutiRequest::create([
            'user_id'         => $sari->id,
            'nama'            => $sari->name,
            'layanan'         => 'CSO INBOUND',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2026-02-20',
            'end_date'        => '2026-02-20',
            'dates_requested' => ['2026-02-20'],
            'total_days'      => 1,
            'status'          => 'PENDING',
        ]);

        // 3. Cek Preview Mitigasi Rollback Februari
        $previewRb = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/users/import/batches/{$febBatchId}/rollback-preview");
        $previewRb->assertStatus(200)
            ->assertJsonPath('summary.will_restore', 2)
            ->assertJsonPath('summary.will_delete_safe', 1)
            ->assertJsonPath('summary.will_deactivate_preserve', 1)
            ->assertJsonPath('period_impact.cuti_requests_count', 2);

        // 4. Eksekusi Rollback Februari kembali ke Januari
        $rbRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/users/import/batches/{$febBatchId}/rollback", [
                'reason' => 'Kesalahan data plotingan Februari, kembali ke Januari',
            ]);
        $rbRes->assertStatus(200)
            ->assertJsonPath('summary.restored', 2)
            ->assertJsonPath('summary.deleted_safe', 1)
            ->assertJsonPath('summary.deactivated_preserve', 1);

        // Verifikasi batch Januari tetap aktif, batch Februari rolled_back
        $this->assertEquals('active', UserImportBatch::findOrFail($janBatchId)->status);
        $this->assertEquals('rolled_back', UserImportBatch::findOrFail($febBatchId)->status);

        // Andi kembali persis ke Januari & seluruh data operasional/kuota tetap utuh
        $andi->refresh();
        $this->assertEquals('CSO INBOUND', $andi->jabatan);
        $this->assertEquals('TL ALPHA', $andi->team_leader);
        $this->assertTrue($andi->hasRole('Agent', 'sanctum'));
        $this->assertFalse($andi->hasRole('Management', 'sanctum'));
        $this->assertTrue(Hash::check('jan_secret', $andi->password));

        $kuotaAndi->refresh();
        $this->assertEquals('CSO INBOUND', $kuotaAndi->layanan);
        $this->assertEquals(2, $kuotaAndi->cuti_diambil);
        $this->assertEquals(10, $kuotaAndi->sisa_cuti);
        $this->assertEquals(98.50, (float)$kuotaAndi->kehadiran_pct);

        $this->assertDatabaseHas('gangguans', ['ticket_number' => 'TK-JAN-001', 'created_by' => $andi->id]);
        $this->assertDatabaseHas('agent_shortcuts', ['user_id' => $andi->id, 'name' => 'Link Eskalasi Andi']);
        $this->assertDatabaseHas('operational_templates', ['user_id' => $andi->id, 'title' => 'Template Andi']);
        $this->assertTrue(CutiRequest::where('user_id', $andi->id)->whereDate('start_date', '2026-02-10')->exists());

        // Dedi batal resign & aktif kembali
        $dedi->refresh();
        $this->assertNull($dedi->resigned_year);
        $this->assertNull($dedi->resigned_month);
        $kuotaDedi = CutiKuota::where('user_id', $dedi->id)->firstOrFail();
        $this->assertFalse((bool)$kuotaDedi->is_resigned);

        // Budi (tanpa relasi) terhapus bersih
        $this->assertNull(User::find($budi->id));
        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $budi->id]);

        // Sari (punya tiket & cuti) TIDAK terhapus cascade; dinonaktifkan low-impact
        $sari->refresh();
        $this->assertNull($sari->jabatan);
        $this->assertEquals(2026, $sari->resigned_year);
        $this->assertEquals(1, $sari->resigned_month);
        $this->assertDatabaseHas('gangguans', ['ticket_number' => 'TK-FEB-SARI', 'created_by' => $sari->id]);
        $this->assertTrue(CutiRequest::where('user_id', $sari->id)->whereDate('start_date', '2026-02-20')->exists());

        // Double rollback pada batch yang sama ditolak
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/users/import/batches/{$febBatchId}/rollback")
            ->assertStatus(422);
    }

    public function test_rollback_period_and_skip_superseded_newer_month_uploads(): void
    {
        // Januari
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/users/import', [
            'tahun' => 2026,
            'bulan' => 1,
            'users' => [
                ['name' => 'ANDI MULTI', 'email' => 'andi.multi@ts.internal', 'jabatan' => 'CSO INBOUND', 'role' => 'Agent'],
                ['name' => 'CICI MULTI', 'email' => 'cici.multi@ts.internal', 'jabatan' => 'CSO OUTBOUND', 'role' => 'Agent'],
            ],
        ])->assertStatus(200);

        // Februari (2 kali upload pada bulan yang sama)
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/users/import', [
            'tahun' => 2026,
            'bulan' => 2,
            'users' => [
                ['name' => 'ANDI MULTI', 'email' => 'andi.multi@ts.internal', 'jabatan' => 'NON CSO - TECHNICAL SUPPORT', 'role' => 'TS'],
                ['name' => 'CICI MULTI', 'email' => 'cici.multi@ts.internal', 'jabatan' => 'CSO INBOUND', 'role' => 'Agent'],
            ],
        ])->assertStatus(200);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/users/import', [
            'tahun' => 2026,
            'bulan' => 2,
            'users' => [
                ['name' => 'CICI MULTI', 'email' => 'cici.multi@ts.internal', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL', 'role' => 'DC'],
            ],
        ])->assertStatus(200);

        // Maret hanya memperbarui Andi (Cici tidak disentuh di Maret)
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/users/import', [
            'tahun' => 2026,
            'bulan' => 3,
            'users' => [
                ['name' => 'ANDI MULTI', 'email' => 'andi.multi@ts.internal', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE', 'role' => 'Management'],
            ],
        ])->assertStatus(200);

        // Tarik semua plotingan bulan FEBRUARI 2026
        $rbPeriodRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import/batches/rollback-period', [
                'tahun'  => 2026,
                'bulan'  => 2,
                'reason' => 'Tarik semua batch Februari',
            ]);
        $rbPeriodRes->assertStatus(200)
            ->assertJsonPath('summary.batches_rolled_back', 2);

        $andi = User::where('email', 'andi.multi@ts.internal')->firstOrFail();
        $cici = User::where('email', 'cici.multi@ts.internal')->firstOrFail();

        // Andi sudah diperbarui di Maret, jadi Februari DILEWATI agar Maret tidak rusak!
        $this->assertEquals('NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE', $andi->jabatan);
        $this->assertTrue($andi->hasRole('Management', 'sanctum'));

        // Cici (2 upload di Februari, belum ada di Maret) mundur berurutan kembali ke Januari!
        $this->assertEquals('CSO OUTBOUND', $cici->jabatan);
        $this->assertTrue($cici->hasRole('Agent', 'sanctum'));

        // Cek daftar batches & detail perubahan bisa diakses untuk history
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/users/import/batches')
            ->assertStatus(200)
            ->assertJsonCount(4, 'data');

        $febBatch = UserImportBatch::where('tahun', 2026)->where('bulan', 2)->firstOrFail();
        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/users/import/batches/{$febBatch->id}")
            ->assertStatus(200)
            ->assertJsonPath('batch.status', 'rolled_back');
    }

    public function test_dc_can_delete_single_or_clear_testing_monitoring_change_logs_without_altering_users(): void
    {
        $agent = User::factory()->create([
            'name'    => 'AGENT LOG TEST',
            'email'   => 'agent.log@ts.internal',
            'jabatan' => 'CSO DIGILIVE CHAT - MY ICON+',
            'ploting_history' => [
                [
                    'event_type'   => 'baru',
                    'source'       => 'import_naker',
                    'to_jabatan'   => 'CSO INBOUND',
                    'period_label' => 'Januari 2026',
                    'changed_at'   => '2026-01-01T08:00:00+07:00',
                ],
                [
                    'event_type'   => 'layanan_changed',
                    'source'       => 'import_naker',
                    'from_jabatan' => 'CSO INBOUND',
                    'to_jabatan'   => 'CSO DIGILIVE CHAT - MY ICON+',
                    'period_label' => 'Februari 2026',
                    'changed_at'   => '2026-02-01T08:00:00+07:00',
                ],
            ],
        ]);
        $agent->assignRole('Agent');

        // Agent biasa dilarang menghapus log
        $this->actingAs($agent, 'sanctum')
            ->deleteJson('/api/cuti/monitoring-changes/item', ['user_id' => $agent->id])
            ->assertStatus(403);

        // 1. Ambil daftar perubahan dan hapus 1 entri saja (layanan_changed)
        $listRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/cuti/monitoring-changes')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_changes', 2);

        $firstRow = collect($listRes->json('data'))->firstWhere('event_type', 'layanan_changed');
        $this->assertNotNull($firstRow);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/cuti/monitoring-changes/item', $firstRow)
            ->assertStatus(200)
            ->assertJsonPath('removed_count', 1);

        // Tersisa 1 entri ('baru'), dan jabatan user aktif tetap utuh
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/cuti/monitoring-changes')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_changes', 1);

        $agent->refresh();
        $this->assertEquals('CSO DIGILIVE CHAT - MY ICON+', $agent->jabatan);

        // 2. Clear semua sisa log testing
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/cuti/monitoring-changes/clear', [
                'change_type' => 'all',
                'search'      => '',
            ])
            ->assertStatus(200)
            ->assertJsonPath('removed_count', 1);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/cuti/monitoring-changes')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_changes', 0);

        $agent->refresh();
        $this->assertEquals('CSO DIGILIVE CHAT - MY ICON+', $agent->jabatan);
        $this->assertEquals([], $agent->ploting_history);
    }

    public function test_same_layanan_with_format_alias_is_counted_as_tetap_not_mutasi(): void
    {
        // Naker eksisting berlayanan MYICON+ (ICHAT)
        $agent = User::factory()->create([
            'name'    => 'ANNISA APRILLIA CHUSNIA',
            'email'   => 'annisa.chusnia@ts.internal',
            'gender'  => 'WANITA',
            'jabatan' => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
        ]);
        $agent->assignRole('Agent');

        // Upload User Management dengan penulisan "CSO DIGILIVE CHAT - MY ICON+"
        $csv = "NAMA,JK,LAYANAN,SIP\nANNISA APRILLIA CHUSNIA,P,CSO DIGILIVE CHAT - MY ICON+,annisa.chusnia\n";
        $file = UploadedFile::fake()->createWithContent('PLOTINGAN_JANUARI_2026.csv', $csv);

        $previewRes = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/users/import/preview', ['file' => $file]);

        $previewRes->assertStatus(200)
            ->assertJsonPath('layanan_changed_count', 0)
            ->assertJsonPath('data.0.status', 'tetap')
            ->assertJsonPath('data.0.is_layanan_changed', false);

        $importRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/users/import', [
                'tahun' => 2026,
                'bulan' => 1,
                'users' => $previewRes->json('data'),
            ]);

        $importRes->assertStatus(200)
            ->assertJsonPath('mutated_count', 0);

        $agent->refresh();
        $this->assertEmpty($agent->ploting_history ?? []);

        // Uji juga upload Jadwal Final berurutan: Jan (CSO DIGILIVE CHAT - MY ICON+) -> Feb (CSO DIGILIVE CHAT - MYICON+ (ICHAT))
        $janCsv = "NAMA,LAYANAN,TEAM LEADER,2026-01-01,2026-01-02,2026-01-03,2026-01-04,2026-01-05,2026-01-06,2026-01-07\r\n"
            . "ANNISA APRILLIA CHUSNIA,CSO DIGILIVE CHAT - MY ICON+,TL A,P,P,L,P,P,L,P\r\n";
        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/cuti/final-schedules', [
                'tahun'              => 2026,
                'bulan'              => 1,
                'auto_detect_period' => 1,
                'title'              => 'Jadwal Jan',
                'file'               => UploadedFile::fake()->createWithContent('jadwal_jan_2026.csv', $janCsv),
            ], ['Accept' => 'application/json'])->assertStatus(201);

        $febCsv = "NAMA,LAYANAN,TEAM LEADER,2026-02-01,2026-02-02,2026-02-03,2026-02-04,2026-02-05,2026-02-06,2026-02-07\r\n"
            . "ANNISA APRILLIA CHUSNIA,CSO DIGILIVE CHAT - MYICON+ (ICHAT),TL A,S,S,L,S,S,L,S\r\n";
        $febPreview = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/cuti/final-schedules/preview', [
                'tahun' => 2026,
                'bulan' => 2,
                'file'  => UploadedFile::fake()->createWithContent('jadwal_feb_2026.csv', $febCsv),
            ], ['Accept' => 'application/json']);

        $febPreview->assertStatus(200)
            ->assertJsonPath('change_summary.layanan_changed_count', 0);

        // Bandingkan dengan mutasi nyata (CSO INBOUND -> CSO OUTBOUND) tetap terhitung pindah layanan
        $inboundUser = User::factory()->create([
            'name'    => 'BUDI PINDAH',
            'email'   => 'budi.pindah@ts.internal',
            'jabatan' => 'CSO INBOUND',
        ]);
        $inboundUser->assignRole('Agent');

        $csvDiff = "NAMA,JK,LAYANAN,SIP\nBUDI PINDAH,L,CSO OUTBOUND,budi.pindah\n";
        $diffPreview = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/users/import/preview', [
                'file' => UploadedFile::fake()->createWithContent('PLOTINGAN_FEB_2026.csv', $csvDiff),
            ]);

        $diffPreview->assertStatus(200)
            ->assertJsonPath('layanan_changed_count', 1)
            ->assertJsonPath('data.0.status', 'layanan_changed');
    }
}
