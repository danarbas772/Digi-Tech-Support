<?php

namespace Tests\Feature;

use App\Models\AgentShortcut;
use App\Models\CutiKuota;
use App\Models\OperationalTemplate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlotingAndResignTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['Admin', 'SPV', 'DC', 'TS', 'Agent'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'sanctum']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_naker_import_tracks_layanan_without_overwriting_credentials_shortcuts_or_templates(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Asia/Jakarta'));

        $admin = User::factory()->create(['name' => 'Admin Tester', 'email' => 'admin.plot@ts.internal']);
        $admin->assignRole('Admin');

        $agent = User::factory()->create([
            'name'     => 'Budi Santoso',
            'email'    => 'budi.kustom@iconnet.id',
            'password' => Hash::make('rahasia99'),
            'gender'   => 'PRIA',
            'jabatan'  => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        AgentShortcut::create([
            'user_id'  => $agent->id,
            'name'     => 'Form Eskalasi Pribadi',
            'url'      => 'https://forms.example.com/eskalasi',
            'category' => 'Eskalasi',
        ]);
        OperationalTemplate::create([
            'user_id'   => $agent->id,
            'title'     => 'Template Eskalasi',
            'category'  => 'Teknis',
            'content'   => '<p>Halo NOC</p>',
            'is_shared' => false,
        ]);

        // Upload plotting bulanan baru tanpa kolom SIP/email asli (hanya nama & layanan baru)
        $res = $this->actingAs($admin, 'sanctum')->postJson('/api/users/import', [
            'users' => [
                [
                    'name'        => 'Budi Santoso',
                    'email'       => 'budi.santoso@ts.internal', // email auto-generated yg berbeda
                    'gender'      => 'PRIA',
                    'jabatan'     => 'CSO BACK OFFICE',
                    'role'        => 'Agent',
                    'team_leader' => 'TL ALPHA',
                    'password'    => '12345',
                ],
            ],
        ]);
        $res->assertStatus(200)->assertJsonPath('mutated_count', 1);

        $agent->refresh();
        // Kredensial login lama wajib tetap utuh
        $this->assertEquals('budi.kustom@iconnet.id', $agent->email);
        $this->assertTrue(Hash::check('rahasia99', $agent->password));
        // Layanan & TL terupdate dan masuk ke ploting_history
        $this->assertEquals('CSO BACK OFFICE', $agent->jabatan);
        $this->assertEquals('TL ALPHA', $agent->team_leader);
        $this->assertNotEmpty($agent->ploting_history);
        $lastHist = collect($agent->ploting_history)->last();
        $this->assertEquals('layanan_changed', $lastHist['event_type']);
        $this->assertEquals('CSO INBOUND', $lastHist['from_jabatan']);
        $this->assertEquals('CSO BACK OFFICE', $lastHist['to_jabatan']);
        $this->assertEquals('import_naker', $lastHist['source']);

        // Login menggunakan kredensial lama tetap berhasil & Link Eskalasi + Template tetap utuh
        $this->postJson('/api/login', [
            'email'    => 'budi.kustom@iconnet.id',
            'password' => 'rahasia99',
        ])->assertStatus(200);

        $this->assertDatabaseHas('agent_shortcuts', [
            'user_id' => $agent->id,
            'name'    => 'Form Eskalasi Pribadi',
        ]);
        $this->assertDatabaseHas('operational_templates', [
            'user_id' => $agent->id,
            'title'   => 'Template Eskalasi',
        ]);
    }

    public function test_resign_eliminated_next_month_and_schedule_change_history_tracked(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Monitor',
            'email'   => 'dc.mon@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $budi = User::factory()->create([
            'name'      => 'Budi Santoso',
            'email'     => 'budi.santoso@ts.internal',
            'password'  => Hash::make('pass1234'),
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $budi->assignRole('Agent');

        $diaz = User::factory()->create([
            'name'      => 'Diaz Febyana',
            'email'     => 'diaz.febyana@ts.internal',
            'password'  => Hash::make('pass1234'),
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $diaz->assignRole('Agent');

        // 1. Upload Jadwal Final Desember 2026: Diaz ditandai RESIGN seluruh hari, Budi aktif di CSO INBOUND
        $csvDec = "NAMA,LAYANAN,TEAM LEADER,2026-12-01,2026-12-02,2026-12-03,2026-12-04,2026-12-05,2026-12-06,2026-12-07\r\n"
            . "Budi Santoso,CSO INBOUND,TL SATU,P,L,A,P,P,L,A\r\n"
            . "Diaz Febyana,CSO INBOUND,TL SATU,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN\r\n";
        $fileDec = UploadedFile::fake()->createWithContent('jadwal_des_2026.csv', $csvDec);

        $upDec = $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules', [
            'file'               => $fileDec,
            'tahun'              => 2026,
            'bulan'              => 12,
            'auto_detect_period' => 1,
        ], ['Accept' => 'application/json']);
        $upDec->assertStatus(201)->assertJsonPath('data.change_summary.resign_count', 1);

        $diaz->refresh();
        $this->assertEquals(2026, $diaz->resigned_year);
        $this->assertEquals(12, $diaz->resigned_month);

        // Di Desember 2026, Diaz masih tampil pada arsip Desember 2026 sebagai RESIGN
        $matrixDec = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/final-schedules/matrix?year=2026&month=12');
        $matrixDec->assertStatus(200);
        $this->assertCount(2, $matrixDec->json('nakers'));

        // Rekap 2027 & pengajuan Jan 2027 sudah mengeliminasi Diaz karena efektif resign mulai Januari 2027
        $rekap2027 = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap?tahun=2027');
        $rekap2027->assertStatus(200)->assertJsonPath('summary.resigned_count', 1);
        $activeNames2027 = collect($rekap2027->json('data'))->pluck('nama')->all();
        $this->assertNotContains('Diaz Febyana', $activeNames2027);
        $this->assertContains('Budi Santoso', $activeNames2027);

        // Filter eligibility=resigned menampilkan Diaz untuk audit DC
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/rekap?tahun=2027&eligibility=resigned')
            ->assertStatus(200)
            ->assertJsonPath('data.0.nama', 'Diaz Febyana');

        // 2. Pindah ke Januari 2027 (bulan selanjutnya):
        Carbon::setTestNow(Carbon::create(2027, 1, 6, 10, 0, 0, 'Asia/Jakarta'));

        // Login akun Diaz ditolak (403) karena sudah tereliminasi mulai Januari 2027
        $this->postJson('/api/login', [
            'email'    => 'diaz.febyana@ts.internal',
            'password' => 'pass1234',
        ])->assertStatus(403);

        // Diaz tidak dapat mengajukan cuti / req off untuk Januari 2027
        $this->actingAs($diaz, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Diaz Febyana',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-02-05',
            'end_date'        => '2027-02-05',
            'dates_requested' => ['2027-02-05'],
            'total_days'      => 1,
            'alasan'          => 'Test post resign',
        ])->assertStatus(422);

        // Budi pindah layanan ke CSO BACK OFFICE saat plotting data naker Januari
        $this->actingAs($dc, 'sanctum')->postJson('/api/users/import', [
            'users' => [
                [
                    'name'        => 'Budi Santoso',
                    'email'       => 'budi.santoso@ts.internal',
                    'jabatan'     => 'CSO BACK OFFICE',
                    'role'        => 'Agent',
                    'team_leader' => 'TL DUA',
                ],
            ],
        ])->assertStatus(200);

        // Upload Jadwal Final Januari 2027 (meski file masih membawa baris RESIGN Diaz, otomatis tereliminasi!)
        $csvJan = "NAMA,LAYANAN,TEAM LEADER,2027-01-01,2027-01-02,2027-01-03,2027-01-04,2027-01-05,2027-01-06,2027-01-07\r\n"
            . "Budi Santoso,CSO BACK OFFICE,TL DUA,A,L,P,A,A,L,P\r\n"
            . "Diaz Febyana,CSO INBOUND,TL SATU,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN,RESIGN\r\n";
        $fileJanPreview = UploadedFile::fake()->createWithContent('jadwal_jan_2027.csv', $csvJan);

        $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules/preview', [
            'file'  => $fileJanPreview,
            'tahun' => 2027,
            'bulan' => 1,
        ], ['Accept' => 'application/json'])
            ->assertStatus(200)
            ->assertJsonPath('change_summary.eliminated_resign_count', 1)
            ->assertJsonPath('change_summary.layanan_changed_count', 1)
            ->assertJsonPath('nakers_count', 1);

        $fileJanStore = UploadedFile::fake()->createWithContent('jadwal_jan_2027.csv', $csvJan);
        $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules', [
            'file'  => $fileJanStore,
            'tahun' => 2027,
            'bulan' => 1,
        ], ['Accept' => 'application/json'])
            ->assertStatus(201)
            ->assertJsonPath('data.imported_nakers_count', 1)
            ->assertJsonPath('data.change_summary.eliminated_resign_count', 1);

        // Matriks Januari 2027 hanya menampilkan Budi Santoso (Diaz sudah tereliminasi)
        $matrixJan = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/final-schedules/matrix?year=2027&month=1');
        $matrixJan->assertStatus(200);
        $this->assertCount(1, $matrixJan->json('nakers'));
        $this->assertEquals('Budi Santoso', $matrixJan->json('nakers.0.nama'));
        $this->assertEquals('pindah_layanan', $matrixJan->json('nakers.0.change_status'));
        $this->assertEquals('CSO INBOUND', $matrixJan->json('nakers.0.prev_layanan'));

        // 3. Cek Monitoring Perubahan DC & Profil History Layanan/Jadwal Naker
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/monitoring-changes')
            ->assertStatus(200)
            ->assertJsonPath('summary.resign_count', 1)
            ->assertJsonPath('summary.pindah_layanan_count', 1);

        // Agent non-DC dilarang mengakses monitoring perubahan global
        $this->actingAs($budi, 'sanctum')
            ->getJson('/api/cuti/monitoring-changes')
            ->assertStatus(403);

        // Budi dapat melihat profile history layanan & seluruh jadwal terupload miliknya sendiri (bahkan jika minta nama orang lain)
        $budiHist = $this->actingAs($budi, 'sanctum')
            ->getJson('/api/cuti/naker-history?nama=Diaz+Febyana');
        $budiHist->assertStatus(200)
            ->assertJsonPath('profile.nama', 'Budi Santoso')
            ->assertJsonPath('profile.layanan', 'CSO BACK OFFICE');
        $this->assertCount(2, $budiHist->json('schedule_history'));

        // DC mengaktifkan kembali akun resign jika diperlukan
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'user_id'    => $diaz->id,
            'nama'       => 'Diaz Febyana',
            'layanan'    => 'CSO INBOUND',
            'reactivate' => true,
        ])->assertStatus(200);

        $diaz->refresh();
        $this->assertNull($diaz->resigned_year);
        $this->postJson('/api/login', [
            'email'    => 'diaz.febyana@ts.internal',
            'password' => 'pass1234',
        ])->assertStatus(200);
    }

    private function createTestUser(string $name, string $email, string $role, string $jabatan, ?string $tl = null): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'email'       => $email,
            'password'    => Hash::make('pass1234'),
            'jabatan'     => $jabatan,
            'team_leader' => $tl,
            'join_date'   => '2024-01-01',
        ]);
        $user->assignRole($role);
        return $user;
    }

    public function test_dc_can_assign_sudah_resign_akan_resign_and_pemutusan_mendadak_from_list(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 19, 14, 0, 0, 'Asia/Jakarta'));

        $dc = $this->createTestUser('DC Management', 'dc.list@ts.internal', 'DC', 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL');
        $agentSudah = $this->createTestUser('Agent Sudah', 'sudah@ts.internal', 'Agent', 'CSO INBOUND', 'TL SATU');
        $agentAkan = $this->createTestUser('Agent Akan', 'akan@ts.internal', 'Agent', 'CSO BACK OFFICE', 'TL DUA');
        $agentPhk = $this->createTestUser('Agent Phk', 'phk@ts.internal', 'Agent', 'CSO INBOUND', 'TL SATU');

        // Agent non-DC ditolak mengakses endpoint pemilihan resign/pemutusan
        $this->actingAs($agentSudah, 'sanctum')
            ->postJson('/api/cuti/naker-resign-status', [
                'action'      => 'set_resign',
                'resign_type' => 'sudah_resign',
                'nakers'      => [['user_id' => $agentAkan->id, 'nama' => $agentAkan->name]],
            ])->assertStatus(403);

        // 1. Sudah Resign efektif bulan berjalan (Desember 2026) -> langsung nonaktif & token dicabut
        $agentSudah->createToken('test-session');
        $this->assertEquals(1, $agentSudah->tokens()->count());

        $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/naker-resign-status', [
                'action'          => 'set_resign',
                'resign_type'     => 'sudah_resign',
                'effective_year'  => 2026,
                'effective_month' => 12,
                'reason'          => 'Resign resmi selesai Desember 2026',
                'nakers'          => [[
                    'user_id' => $agentSudah->id,
                    'nama'    => $agentSudah->name,
                    'layanan' => $agentSudah->jabatan,
                ]],
            ])
            ->assertStatus(200)
            ->assertJsonPath('affected_count', 1);

        $agentSudah->refresh();
        $this->assertEquals(2026, $agentSudah->resigned_year);
        $this->assertEquals(11, $agentSudah->resigned_month);
        $this->assertEquals('Desember 2026', $agentSudah->resignEffectiveLabel());
        $this->assertEquals(0, $agentSudah->tokens()->count());
        $this->postJson('/api/login', ['email' => 'sudah@ts.internal', 'password' => 'pass1234'])->assertStatus(403);

        // 2. Akan Resign efektif Februari 2027 -> Desember 2026 masih aktif dan bisa login
        $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/naker-resign-status', [
                'action'          => 'set_resign',
                'resign_type'     => 'akan_resign',
                'effective_year'  => 2027,
                'effective_month' => 2,
                'nakers'          => [[
                    'user_id' => $agentAkan->id,
                    'nama'    => $agentAkan->name,
                    'layanan' => $agentAkan->jabatan,
                ]],
            ])
            ->assertStatus(200)
            ->assertJsonPath('affected_count', 1);

        $agentAkan->refresh();
        $this->assertEquals(2027, $agentAkan->resigned_year);
        $this->assertEquals(1, $agentAkan->resigned_month);
        $this->assertEquals('Februari 2027', $agentAkan->resignEffectiveLabel());
        $this->postJson('/api/login', ['email' => 'akan@ts.internal', 'password' => 'pass1234'])->assertStatus(200);

        // 3. Pemutusan Mendadak oleh Perusahaan -> langsung nonaktif seketika, tercatat sebagai pemutusan_mendadak
        $agentPhk->createToken('test-phk-session');
        $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/naker-resign-status', [
                'action'          => 'set_resign',
                'resign_type'     => 'pemutusan_mendadak',
                'effective_date'  => '2026-12-19',
                'reason'          => 'Pemutusan mendadak oleh perusahaan per 19 Des 2026',
                'nakers'          => [[
                    'user_id' => $agentPhk->id,
                    'nama'    => $agentPhk->name,
                    'layanan' => $agentPhk->jabatan,
                ]],
            ])
            ->assertStatus(200)
            ->assertJsonPath('affected_count', 1);

        $agentPhk->refresh();
        $this->assertEquals(2026, $agentPhk->resigned_year);
        $this->assertEquals(11, $agentPhk->resigned_month);
        $this->assertEquals(0, $agentPhk->tokens()->count());
        $this->postJson('/api/login', ['email' => 'phk@ts.internal', 'password' => 'pass1234'])->assertStatus(403);

        // Monitoring changes merangkum ketiga status dengan metadata kategori tepat
        $changesRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/monitoring-changes?change_type=resign');
        $changesRes->assertStatus(200)->assertJsonPath('summary.resign_count', 3);

        $rekapDec = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap?tahun=2026&per_page=100');
        $rekapDec->assertStatus(200);
        $akanRow = collect($rekapDec->json('data'))->firstWhere('nama', $agentAkan->name);
        $this->assertNotNull($akanRow);
        $this->assertEquals('akan_resign', $akanRow['resign_category']);
        $this->assertFalse($akanRow['eliminated_now']);

        // Saat memasuki Februari 2027, akun Akan Resign ikut tereliminasi
        Carbon::setTestNow(Carbon::create(2027, 2, 1, 9, 0, 0, 'Asia/Jakarta'));
        $this->postJson('/api/login', ['email' => 'akan@ts.internal', 'password' => 'pass1234'])->assertStatus(403);

        // DC dapat mengaktifkan kembali akun dari daftar yang dipilih
        $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/naker-resign-status', [
                'action' => 'reactivate',
                'nakers' => [[
                    'user_id' => $agentPhk->id,
                    'nama'    => $agentPhk->name,
                    'layanan' => $agentPhk->jabatan,
                ]],
            ])
            ->assertStatus(200)
            ->assertJsonPath('affected_count', 1);

        $agentPhk->refresh();
        $this->assertNull($agentPhk->resigned_year);
        $this->postJson('/api/login', ['email' => 'phk@ts.internal', 'password' => 'pass1234'])->assertStatus(200);
    }
}
