<?php

namespace Tests\Feature;

use App\Models\CutiFinalSchedule;
use App\Models\CutiFinalScheduleEntry;
use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CutiMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'SPV', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'DC', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'TS', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'Agent', 'guard_name' => 'sanctum']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function nextSubmissionMonth(): Carbon
    {
        return Carbon::now('Asia/Jakarta')->startOfMonth()->addMonth();
    }

    public function test_can_get_cuti_rekap(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Agent');

        CutiKuota::create([
            'nama'        => 'Test Naker',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 4,
            'sisa_cuti'   => 8,
            'status_cuti' => 'SISA CUTI AMAN',
            'kehadiran_pct' => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes' => 0,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/rekap');
        $response->assertStatus(200)
            ->assertJsonStructure([
                'summary' => [
                    'total_naker',
                    'total_hak_cuti',
                    'total_cuti_diambil',
                    'total_sisa_cuti',
                ],
                'data',
            ]);
    }

    public function test_agent_can_submit_request_and_dc_can_approve_switch(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $agent = User::factory()->create(['name' => 'Budi Santoso']);
        $agent->assignRole('Agent');

        $dc = User::factory()->create(['name' => 'DC Officer']);
        $dc->assignRole('DC');

        $nextMonth = $this->nextSubmissionMonth();
        $targetYear = (int)$nextMonth->year;
        $d25 = $nextMonth->copy()->day(25)->format('Y-m-d');
        $d26 = $nextMonth->copy()->day(26)->format('Y-m-d');
        $d28 = $nextMonth->copy()->day(28)->format('Y-m-d');
        $d27or29 = $nextMonth->copy()->day(min(29, $nextMonth->daysInMonth))->format('Y-m-d');
        if ($d27or29 === $d28) {
            $d27or29 = $nextMonth->copy()->day(27)->format('Y-m-d');
        }
        $switchDates = [$d28, $d27or29];
        sort($switchDates);

        $kuota = CutiKuota::create([
            'nama'        => 'Budi Santoso',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => $targetYear,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 2,
            'sisa_cuti'   => 10,
            'status_cuti' => 'SISA CUTI AMAN',
            'kehadiran_pct' => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes' => 0,
        ]);

        // 1. Agent submits request cuti for next month
        $reqPayload = [
            'nama'         => 'Budi Santoso',
            'layanan'      => 'CSO INBOUND',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d25,
            'end_date'     => $d26,
            'total_days'   => 2,
            'alasan'       => 'Acara keluarga',
        ];

        $reqRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', $reqPayload);
        $reqRes->assertStatus(201);

        $createdReq = CutiRequest::where('nama', 'Budi Santoso')->first();
        $this->assertNotNull($createdReq);
        $this->assertEquals('PENDING', $createdReq->status);
        $this->assertEquals(100.00, $createdReq->kehadiran_pct);

        // 2. DC approves with switch
        $switchPayload = [
            'action'         => 'APPROVE_SWITCH',
            'dates_approved' => $switchDates,
            'switch_notes'   => 'Digeser karena kuota shift penuh',
        ];

        $appRes = $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$createdReq->id}/approve", $switchPayload);
        $appRes->assertStatus(200);

        $createdReq->refresh();
        $this->assertEquals('APPROVED_SWITCH', $createdReq->status);
        $this->assertEquals($switchDates, $createdReq->dates_approved);

        // Check kuota reduced for target year
        $kuota->refresh();
        $this->assertEquals(4, $kuota->cuti_diambil);
        $this->assertEquals(8, $kuota->sisa_cuti);
    }

    public function test_ctd_reduces_cuti_tahunan(): void
    {
        $dc = User::factory()->create(['name' => 'DC Officer']);
        $dc->assignRole('DC');

        $kuota = CutiKuota::create([
            'nama'        => 'Agus Pratama',
            'site'        => 'SMG',
            'layanan'     => 'CSO INBOUND',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'total_ctd'   => 0,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        $payload = [
            'nama'    => 'Agus Pratama',
            'tanggal' => '2026-11-20',
            'alasan'  => 'Sakit mendadak',
        ];

        $res = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', $payload);
        $res->assertStatus(201);

        $kuota->refresh();
        $this->assertEquals(1, $kuota->cuti_diambil);
        $this->assertEquals(11, $kuota->sisa_cuti);
        $this->assertEquals(1, $kuota->total_ctd);
    }

    public function test_can_get_schedule_matrix_with_pending_and_approved_filters(): void
    {
        $user = User::factory()->create();
        $user->assignRole('DC');

        // Create a pending request
        CutiRequest::create([
            'nama'            => 'Dewi Sri',
            'layanan'         => 'CSO DIGILIVE CHAT - DM',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2026-11-04',
            'end_date'        => '2026-11-05',
            'dates_requested' => ['2026-11-04', '2026-11-05'],
            'total_days'      => 2,
            'alasan'          => 'Libur',
            'status'          => 'PENDING',
        ]);

        // Create an approved request
        CutiRequest::create([
            'nama'            => 'Dewi Sri',
            'layanan'         => 'CSO DIGILIVE CHAT - DM',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2026-11-11',
            'end_date'        => '2026-11-12',
            'dates_requested' => ['2026-11-11', '2026-11-12'],
            'dates_approved'  => ['2026-11-11', '2026-11-12'],
            'total_days'      => 2,
            'alasan'          => 'Cuti',
            'status'          => 'APPROVED_SESUAI',
        ]);

        // Test PENDING filter
        $resPending = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING');
        $resPending->assertStatus(200)
            ->assertJsonStructure([
                'month', 'year', 'month_name', 'dates', 'nakers', 'daily_summary', 'summary'
            ]);
        $dataPending = $resPending->json();
        $this->assertCount(1, $dataPending['nakers']);
        $this->assertEquals('L', $dataPending['nakers'][0]['days'][4]['type']);

        // Test APPROVED filter
        $resApp = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=APPROVED');
        $resApp->assertStatus(200);
        $dataApp = $resApp->json();
        $this->assertCount(1, $dataApp['nakers']);
        $this->assertEquals('CUTI', $dataApp['nakers'][0]['days'][11]['type']);

        // Test SEARCH for naker without any request (should show row with empty calendar days)
        CutiKuota::create([
            'nama'        => 'Krisna Yudha Pratama',
            'site'        => 'SMG',
            'layanan'     => 'NON CSO - TECHNICAL SUPPORT',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        $resSearch = $this->actingAs($user, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING&only_requested=true&search=KRISNA');
        $resSearch->assertStatus(200);
        $dataSearch = $resSearch->json();
        $this->assertGreaterThanOrEqual(1, count($dataSearch['nakers']));
        $krisnaRow = collect($dataSearch['nakers'])->firstWhere('nama', 'Krisna Yudha Pratama');
        $this->assertNotNull($krisnaRow);
        $this->assertEquals(12, $krisnaRow['sisa_cuti']);
        $this->assertNull($krisnaRow['days'][1]); // Empty day
        $this->assertNull($krisnaRow['days'][15]); // Empty day
    }

    public function test_can_update_schedule_cell_directly_and_batch_approve_company(): void
    {
        $dc = User::factory()->create(['name' => 'DC Supervisor']);
        $dc->assignRole('DC');

        CutiKuota::create([
            'nama'        => 'Erica Pungki',
            'site'        => 'SMG',
            'layanan'     => 'CSO DIGILIVE CHAT - DM',
            'tahun'       => 2026,
            'hak_cuti'    => 12,
            'cuti_diambil'=> 0,
            'sisa_cuti'   => 12,
            'status_cuti' => 'SISA CUTI AMAN',
        ]);

        // 1. DC sets cell on date 2026-11-15 as FORECAST CUTI
        $setPayload = [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-15',
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
            'notes'           => 'Cuti tahunan diatur DC',
        ];
        $setRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', $setPayload);
        $setRes->assertStatus(200);

        $req = CutiRequest::where('nama', 'Erica Pungki')->first();
        $this->assertNotNull($req);
        $this->assertEquals('APPROVED_SESUAI', $req->status);
        $this->assertFalse($req->company_approved);

        // 2. DC batches approve to Company (Actual)
        $batchRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/batch-approve-company', [
            'month' => 11,
            'year'  => 2026,
        ]);
        $batchRes->assertStatus(200);

        $req->refresh();
        $this->assertTrue($req->company_approved);

        // 3. Test matrix filter with ACTUAL
        $matrixActualRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=ACTUAL');
        $matrixActualRes->assertStatus(200);
        $dataActual = $matrixActualRes->json();
        $this->assertCount(1, $dataActual['nakers']);
        $this->assertEquals('CUTI', $dataActual['nakers'][0]['days'][15]['type']);
        $this->assertTrue($dataActual['nakers'][0]['days'][15]['company_approved']);

        // 4. Test date range setting (multi-day easy use)
        $rangeRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-20',
            'end_date'        => '2026-11-22',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ]);
        $rangeRes->assertStatus(200);

        $rangeReq = CutiRequest::where('nama', 'Erica Pungki')->whereDate('start_date', '2026-11-20')->first();
        $this->assertNotNull($rangeReq);
        $this->assertEquals(3, $rangeReq->total_days);
        $this->assertEquals(['2026-11-20', '2026-11-21', '2026-11-22'], $rangeReq->dates_approved);

        // 5. Test clear cell range
        $clearRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'     => 'Erica Pungki',
            'date'     => '2026-11-20',
            'end_date' => '2026-11-22',
            'action'   => 'CLEAR',
        ]);
        $clearRes->assertStatus(200);

        $this->assertNull(CutiRequest::where('nama', 'Erica Pungki')->whereDate('start_date', '2026-11-20')->first());

        // Clear initial record on 2026-11-15
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-15',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        // 6. Test setting cell with PENDING status and verifying matrix returns it in PENDING view
        $pendingRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-03',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'PENDING',
        ]);
        $pendingRes->assertStatus(200);

        $matrixPendingRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=PENDING');
        $matrixPendingRes->assertStatus(200);
        $dataPendingAfter = $matrixPendingRes->json();
        $this->assertCount(1, $dataPendingAfter['nakers']);
        $this->assertEquals('L', $dataPendingAfter['nakers'][0]['days'][3]['type']);
        $this->assertEquals('PENDING', $dataPendingAfter['nakers'][0]['days'][3]['status']);

        // Clean up
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-03',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        // 7. Test Geser Tanggal (Shift Date): State tanggal awal otomatis dibersihkan dan dipindahkan ke tanggal baru
        $setInitialRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Erica Pungki',
            'date'            => '2026-11-05',
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
        ]);
        $setInitialRes->assertStatus(200);

        // Pastikan tanggal 5 terisi
        $matrixBeforeRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST');
        $matrixBeforeRes->assertStatus(200);
        $dataBefore = $matrixBeforeRes->json();
        $this->assertEquals('CUTI', $dataBefore['nakers'][0]['days'][5]['type']);
        $this->assertNull($dataBefore['nakers'][0]['days'][13]);

        // Geser dari tanggal 5 ke tanggal 13
        $shiftRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'              => 'Erica Pungki',
            'date'              => '2026-11-13',
            'original_date'     => '2026-11-05',
            'action'            => 'SET',
            'request_type'      => 'CUTI_TAHUNAN',
            'schedule_status'   => 'FORECAST',
        ]);
        $shiftRes->assertStatus(200);
        $this->assertStringContainsString('berhasil digeser', $shiftRes->json('message'));

        // Verifikasi pada matriks: tanggal awal (5) OTOMATIS BERSIH (null), tanggal 13 terisi
        $matrixAfterRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST');
        $matrixAfterRes->assertStatus(200);
        $dataAfter = $matrixAfterRes->json();
        $this->assertNull($dataAfter['nakers'][0]['days'][5], 'State tanggal awal harus otomatis kosong saat digeser!');
        $this->assertEquals('CUTI', $dataAfter['nakers'][0]['days'][13]['type']);

        // Clean up
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Erica Pungki',
            'date'   => '2026-11-13',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        $this->assertEquals(0, CutiRequest::where('nama', 'Erica Pungki')->count());
    }

    public function test_all_naker_including_dc_have_12_day_quota_and_non_12_is_normalized(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Naker Utama',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $ts = User::factory()->create([
            'name'    => 'TS Naker Satu',
            'jabatan' => 'NON CSO - TECHNICAL SUPPORT',
        ]);
        $ts->assignRole('TS');

        // Simulasikan kuota lama prorata (bukan 12) pada TS
        CutiKuota::create([
            'user_id'      => $ts->id,
            'nama'         => 'TS Naker Satu',
            'site'         => 'SMG',
            'layanan'      => 'NON CSO - TECHNICAL SUPPORT',
            'tahun'        => 2026,
            'hak_cuti'     => 5,
            'cuti_diambil' => 2,
            'sisa_cuti'    => 3,
            'status_cuti'  => 'SISA CUTI TERBATAS',
        ]);

        // Panggil rekap sebagai DC -> otomatis menormalkan hak_cuti menjadi 12 & memprovision kuota DC
        $rekapRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200);

        $dcKuota = CutiKuota::where('nama', 'DC Naker Utama')->where('tahun', 2026)->first();
        $this->assertNotNull($dcKuota);
        $this->assertEquals(12, $dcKuota->hak_cuti);
        $this->assertEquals(12, $dcKuota->sisa_cuti);

        $tsKuota = CutiKuota::where('nama', 'TS Naker Satu')->where('tahun', 2026)->first();
        $this->assertNotNull($tsKuota);
        $this->assertEquals(12, $tsKuota->hak_cuti);
        $this->assertEquals(10, $tsKuota->sisa_cuti);
        $this->assertEquals('SISA CUTI AMAN', $tsKuota->status_cuti);

        // Pastikan DC melihat saldo cuti pribadinya di my_kuota
        $this->assertEquals('DC Naker Utama', $rekapRes->json('my_kuota.nama'));
        $this->assertEquals(12, $rekapRes->json('my_kuota.hak_cuti'));
    }

    public function test_dc_is_both_naker_and_manager_with_no_double_deduction_and_reject_refund(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dcManager = User::factory()->create([
            'name'    => 'DC Validator',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dcManager->assignRole('DC');

        $dcNaker = User::factory()->create([
            'name'    => 'DC Pelaksana',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dcNaker->assignRole('DC');

        $nextMonth = $this->nextSubmissionMonth();
        $targetYear = (int)$nextMonth->year;
        $d10 = $nextMonth->copy()->day(10)->format('Y-m-d');
        $d11 = $nextMonth->copy()->day(11)->format('Y-m-d');
        $d12 = $nextMonth->copy()->day(12)->format('Y-m-d');

        // DC Pelaksana mengajukan cuti tahunan 2 hari untuk dirinya sendiri
        $reqRes = $this->actingAs($dcNaker, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'DC Pelaksana',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d10,
            'end_date'     => $d11,
            'total_days'   => 2,
            'alasan'       => 'Acara keluarga DC',
        ]);
        $reqRes->assertStatus(201);
        $reqId = $reqRes->json('data.id');

        // DC Validator menyetujui sesuai -> terpotong tepat 2 hari (12 -> 10)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaAfterApprove = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(2, $kuotaAfterApprove->cuti_diambil);
        $this->assertEquals(10, $kuotaAfterApprove->sisa_cuti);

        // Ulangi APPROVE_SESUAI lagi (Ubah/Re-approve) -> tidak boleh double-deduct!
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaAfterReapprove = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(2, $kuotaAfterReapprove->cuti_diambil);
        $this->assertEquals(10, $kuotaAfterReapprove->sisa_cuti);

        // APPROVE_SWITCH menambah 1 hari menjadi 3 hari -> sisa harus 9 (bukan 10 - 3 = 7)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action'         => 'APPROVE_SWITCH',
            'dates_approved' => [$d10, $d11, $d12],
            'switch_notes'   => 'Geser dan tambah 1 hari',
        ])->assertStatus(200);

        $kuotaAfterSwitch = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(3, $kuotaAfterSwitch->cuti_diambil);
        $this->assertEquals(9, $kuotaAfterSwitch->sisa_cuti);

        // REJECT setelah approved -> kuota harus kembali penuh (cuti_diambil = 0, sisa_cuti = 12)
        $this->actingAs($dcManager, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action'       => 'REJECT',
            'switch_notes' => 'Dibatalkan oleh DC',
        ])->assertStatus(200);

        $kuotaAfterReject = CutiKuota::where('nama', 'DC Pelaksana')->where('tahun', $targetYear)->first();
        $this->assertEquals(0, $kuotaAfterReject->cuti_diambil);
        $this->assertEquals(12, $kuotaAfterReject->sisa_cuti);
    }

    public function test_non_dc_roles_cannot_manage_cuti_or_submit_for_others_or_exceed_12_days(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $ts = User::factory()->create([
            'name'    => 'TS Member',
            'jabatan' => 'NON CSO - TECHNICAL SUPPORT',
        ]);
        $ts->assignRole('TS');

        $agent = User::factory()->create([
            'name'    => 'Agent Member',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        $nextMonth = $this->nextSubmissionMonth();
        $d01 = $nextMonth->copy()->day(1)->format('Y-m-d');
        $d05 = $nextMonth->copy()->day(5)->format('Y-m-d');
        $d08 = $nextMonth->copy()->day(8)->format('Y-m-d');
        $d09 = $nextMonth->copy()->day(9)->format('Y-m-d');
        $d12 = $nextMonth->copy()->day(12)->format('Y-m-d');
        $d15 = $nextMonth->copy()->day(15)->format('Y-m-d');

        // Agent tidak bisa mengajukan cuti atas nama TS
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'TS Member',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d05,
            'end_date'     => $d05,
            'total_days'   => 1,
            'alasan'       => 'Coba ajukan nama orang lain',
        ])->assertStatus(403);

        // Agent mengajukan cuti > 12 hari ditolak (422)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Member',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d01,
            'end_date'     => $d15,
            'total_days'   => 15,
            'alasan'       => 'Melebihi hak cuti 12 hari',
        ])->assertStatus(422);

        // Agent mengajukan 2 hari untuk dirinya sendiri berhasil
        $ownReq = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Member',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d08,
            'end_date'     => $d09,
            'total_days'   => 2,
            'alasan'       => 'Cuti pribadi agent',
        ]);
        $ownReq->assertStatus(201);
        $reqId = $ownReq->json('data.id');

        // TS tidak boleh mengelola cuti (approve, CTD, cell edit, batch actual) -> semuanya 403
        $this->actingAs($ts, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Member',
            'tanggal' => $d12,
            'alasan'  => 'CTD tidak sah dari TS',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Agent Member',
            'date'            => $d12,
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(403);

        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/batch-approve-company', [
            'month' => (int)$nextMonth->month,
            'year'  => (int)$nextMonth->year,
        ])->assertStatus(403);

        // TS listRequests tidak boleh melihat pengajuan Agent lain
        $tsListRes = $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/requests');
        $tsListRes->assertStatus(200);
        $this->assertEquals(0, $tsListRes->json('total'));

        // Rekap TS hanya menampilkan data dirinya (12 hari)
        $tsRekapRes = $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/rekap');
        $tsRekapRes->assertStatus(200);
        $this->assertCount(1, $tsRekapRes->json('data'));
        $this->assertEquals('TS Member', $tsRekapRes->json('data.0.nama'));
        $this->assertEquals(12, $tsRekapRes->json('data.0.hak_cuti'));
    }

    public function test_minimal_1_year_tenure_rule_blocks_cuti_below_1_year_and_grants_quota_at_1_year(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'      => 'DC Koordinator',
            'jabatan'   => 'NON CSO - DESK CONTROL',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ]);
        $dc->assignRole('DC');

        $junior = User::factory()->create([
            'name'      => 'Agent Junior',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => now()->subMonthsNoOverflow(5)->format('Y-m-d'),
        ]);
        $junior->assignRole('Agent');

        $senior = User::factory()->create([
            'name'      => 'Agent Senior',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => now()->subMonthsNoOverflow(14)->format('Y-m-d'),
        ]);
        $senior->assignRole('Agent');

        $rekap = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/rekap?per_page=50');
        $rekap->assertStatus(200);

        $rows = collect($rekap->json('data'))->keyBy('nama');
        $this->assertEquals(0, $rows['Agent Junior']['hak_cuti']);
        $this->assertEquals(0, $rows['Agent Junior']['sisa_cuti']);
        $this->assertFalse($rows['Agent Junior']['eligible_cuti']);

        $this->assertEquals(12, $rows['Agent Senior']['hak_cuti']);
        $this->assertEquals(12, $rows['Agent Senior']['sisa_cuti']);
        $this->assertTrue($rows['Agent Senior']['eligible_cuti']);

        $this->assertEquals(12, $rows['DC Koordinator']['hak_cuti']);
        $this->assertTrue($rows['DC Koordinator']['eligible_cuti']);

        $nextMonth = $this->nextSubmissionMonth();
        $d15 = $nextMonth->copy()->day(15)->format('Y-m-d');
        $d16 = $nextMonth->copy()->day(16)->format('Y-m-d');
        $d18 = $nextMonth->copy()->day(18)->format('Y-m-d');

        // Agent Junior (< 1 tahun) tidak dapat mengajukan Cuti Tahunan
        $this->actingAs($junior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Junior',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d15,
            'end_date'     => $d15,
            'total_days'   => 1,
            'alasan'       => 'Coba cuti sebelum 1 tahun',
        ])->assertStatus(422);

        // CTD & updateScheduleCell CUTI_TAHUNAN untuk naker < 1 tahun juga ditolak
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Junior',
            'tanggal' => $d15,
            'alasan'  => 'Coba CTD < 1 tahun',
        ])->assertStatus(422);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Agent Junior',
            'date'            => $d15,
            'action'          => 'SET',
            'request_type'    => 'CUTI_TAHUNAN',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(422);

        // Request OFF default masih diizinkan untuk naker < 1 tahun
        $this->actingAs($junior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Junior',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d16,
            'end_date'     => $d16,
            'total_days'   => 1,
            'alasan'       => 'Libur mingguan',
        ])->assertStatus(201);

        // Agent Senior (>= 1 tahun) tetap bisa mengajukan Cuti Tahunan
        $this->actingAs($senior, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Senior',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d18,
            'end_date'     => $d18,
            'total_days'   => 1,
            'alasan'       => 'Cuti senior >= 1 tahun',
        ])->assertStatus(201);
    }

    public function test_dc_can_update_kuota_settings_and_naker_tmt_while_non_dc_is_forbidden(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Admin Rule',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $ts = User::factory()->create([
            'name'      => 'TS Eight Months',
            'jabatan'   => 'NON CSO - TECHNICAL SUPPORT',
            'join_date' => now()->subMonthsNoOverflow(8)->format('Y-m-d'),
        ]);
        $ts->assignRole('TS');

        $noTmt = User::factory()->create([
            'name'      => 'Agent Without TMT',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => null,
        ]);
        $noTmt->assignRole('Agent');

        // Agent / TS boleh membaca settings, tapi ditolak (403) jika mengubah settings atau TMT
        $this->actingAs($ts, 'sanctum')->getJson('/api/cuti/settings')->assertStatus(200);
        $this->actingAs($ts, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'               => 15,
            'min_tenure_enabled'         => true,
            'min_tenure_months'          => 6,
            'null_join_date_eligible'    => true,
            'allow_req_off_below_tenure' => true,
        ])->assertStatus(403);
        $this->actingAs($noTmt, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'      => 'Agent Without TMT',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ])->assertStatus(403);

        // DC mengubah kuota = 14 hari, minimal = 6 bulan, null_join_date_eligible = false, blokir req off < tenure
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'               => 14,
            'min_tenure_enabled'         => true,
            'min_tenure_months'          => 6,
            'null_join_date_eligible'    => false,
            'allow_req_off_below_tenure' => false,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'TS Eight Months',
            'hak_cuti' => 14,
            'sisa_cuti'=> 14,
        ]);

        // Karena null_join_date_eligible = false, naker tanpa TMT sementara mendapat hak 0 & tidak bisa REQ_OFF
        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'Agent Without TMT',
            'hak_cuti' => 0,
            'sisa_cuti'=> 0,
        ]);

        $nextD20 = $this->nextSubmissionMonth()->copy()->day(20)->format('Y-m-d');
        $this->actingAs($noTmt, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Without TMT',
            'request_type' => 'REQ_OFF',
            'start_date'   => $nextD20,
            'end_date'     => $nextD20,
            'total_days'   => 1,
            'alasan'       => 'Coba req off terkunci',
        ])->assertStatus(422);

        // DC mengisi TMT Agent Without TMT menjadi 2 tahun lalu -> otomatis mendapat 14 hari kuota
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'      => 'Agent Without TMT',
            'join_date' => now()->subYears(2)->format('Y-m-d'),
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'     => 'Agent Without TMT',
            'hak_cuti' => 14,
            'sisa_cuti'=> 14,
        ]);
    }

    public function test_dc_can_mark_below_1_year_directly_and_customize_other_naker_quotas(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Control',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $newHire = User::factory()->create([
            'name'    => 'Naker Baru Tanpa TMT',
            'jabatan' => 'CSO INBOUND',
        ]);
        $newHire->assignRole('Agent');

        $other = User::factory()->create([
            'name'    => 'Naker Penyesuaian Khusus',
            'jabatan' => 'CSO INBOUND',
        ]);
        $other->assignRole('Agent');

        // 1. DC tandai Naker Baru sebagai Belum 1 Tahun (1 klik, tanpa isi tanggal masuk)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'                => 'Naker Baru Tanpa TMT',
            'is_below_min_tenure' => true,
        ])->assertStatus(200);

        $settingsRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/settings');
        $settingsRes->assertStatus(200);
        $spotlightNames = collect($settingsRes->json('ineligible_nakers'))->pluck('nama')->all();
        $this->assertContains('Naker Baru Tanpa TMT', $spotlightNames);
        $this->assertEquals(1, $settingsRes->json('summary.ineligible_count'));

        // Naker yang ditandai belum 1 tahun tidak bisa mengajukan cuti tahunan
        $nextD22 = $this->nextSubmissionMonth()->copy()->day(22)->format('Y-m-d');
        $this->actingAs($newHire, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Naker Baru Tanpa TMT',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $nextD22,
            'end_date'     => $nextD22,
            'total_days'   => 1,
            'alasan'       => 'Coba cuti saat ditandai < 1 tahun',
        ])->assertStatus(422);

        // 2. DC sesuaikan jatah kuota Naker lain menjadi 6 hari (penyesuaian khusus)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'            => 'Naker Penyesuaian Khusus',
            'custom_hak_cuti' => 6,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'            => 'Naker Penyesuaian Khusus',
            'hak_cuti'        => 6,
            'sisa_cuti'       => 6,
            'custom_hak_cuti' => 6,
        ]);

        // Ubah jatah standar global -> 14 hari: Naker khusus tetap 6, DC jadi 14, Naker Baru tetap 0
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'annual_quota'      => 14,
            'min_tenure_months' => 12,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'DC Control', 'hak_cuti' => 14]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Penyesuaian Khusus', 'hak_cuti' => 6]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Baru Tanpa TMT', 'hak_cuti' => 0]);

        // 3. Kembalikan Naker Baru ke >= 1 Tahun & Naker Khusus ke Standar -> keduanya jadi 14 hari
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'                => 'Naker Baru Tanpa TMT',
            'is_below_min_tenure' => false,
        ])->assertStatus(200);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-tenure', [
            'nama'              => 'Naker Penyesuaian Khusus',
            'reset_to_standard' => true,
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Baru Tanpa TMT', 'hak_cuti' => 14]);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'Naker Penyesuaian Khusus', 'hak_cuti' => 14]);
    }

    public function test_date_clash_duplicate_ctd_and_settings_privacy_are_enforced(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Verifier',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'    => 'Agent Overlap',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        $nextMonth = $this->nextSubmissionMonth();
        $d23 = $nextMonth->copy()->day(23)->format('Y-m-d');
        $d24 = $nextMonth->copy()->day(24)->format('Y-m-d');
        $d25 = $nextMonth->copy()->day(25)->format('Y-m-d');
        $d28 = $nextMonth->copy()->day(28)->format('Y-m-d');

        // 1. Agent tidak bisa mengirim request_type CTD lewat endpoint pengajuan umum
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'CTD',
            'start_date'   => $d23,
            'end_date'     => $d23,
            'total_days'   => 1,
            'alasan'       => 'Bypass CTD',
        ])->assertStatus(422);

        // 2. Pengajuan pertama berhasil (tgl 23-24 bulan depan)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => $d23,
            'end_date'     => $d24,
            'total_days'   => 2,
            'alasan'       => 'Cuti natal',
        ])->assertStatus(201);

        // Pengajuan kedua bentrok di tanggal 24 ditolak (422)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Overlap',
            'request_type' => 'REQ_OFF',
            'start_date'   => $d24,
            'end_date'     => $d25,
            'total_days'   => 2,
            'alasan'       => 'Bentrok tanggal 24',
        ])->assertStatus(422);

        // 3. Pencatatan CTD ganda di tanggal yang sama oleh DC ditolak agar kuota tidak double-deduct
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Overlap',
            'tanggal' => $d28,
            'alasan'  => 'Sakit',
        ])->assertStatus(201);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Overlap',
            'tanggal' => $d28,
            'alasan'  => 'Dobel klik submit',
        ])->assertStatus(422);

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama'         => 'Agent Overlap',
            'tahun'        => (int)$nextMonth->year,
            'cuti_diambil' => 1,
            'total_ctd'    => 1,
        ]);

        // 4. Non-DC memanggil GET /api/cuti/settings hanya menerima rules umum (tanpa daftar naker)
        $agentSettings = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/settings');
        $agentSettings->assertStatus(200)
            ->assertJsonStructure(['rules'])
            ->assertJsonMissingPath('ineligible_nakers')
            ->assertJsonMissingPath('summary');
    }

    public function test_naker_profile_sip_finger_team_leader_and_ctd_in_schedule_matrix(): void
    {
        $dc = User::factory()->create([
            'name'    => 'DC Coordinator',
            'email'   => 'dc.coord@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent1 = User::factory()->create([
            'name'    => 'Dewi Sri Septiani',
            'email'   => 'dewi.kurniawati@ts.internal',
            'gender'  => 'WANITA',
            'jabatan' => 'CSO DIGILIVE CHAT - DM',
        ]);
        $agent1->assignRole('Agent');

        $agent2 = User::factory()->create([
            'name'    => 'Berdika Madu',
            'email'   => 'berdika.cahyadaru@ts.internal',
            'gender'  => 'PRIA',
            'jabatan' => 'CSO DIGILIVE CHAT - DM',
        ]);
        $agent2->assignRole('Agent');

        // 1. Non-DC cannot update naker profile
        $this->actingAs($agent1, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'nama'      => 'Dewi Sri Septiani',
            'finger_id' => '1234',
        ])->assertStatus(403);

        // 2. DC updates single profile (finger_id + team_leader)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'nama'        => 'Dewi Sri Septiani',
            'finger_id'   => '1234',
            'team_leader' => 'ANGGI SUHARTINI SIREGAR',
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id'          => $agent1->id,
            'finger_id'   => '1234',
            'team_leader' => 'ANGGI SUHARTINI SIREGAR',
        ]);

        // 3. DC bulk-assigns Team Leader to layanan (updates both Dewi & Berdika)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/naker-profile', [
            'bulk_layanan' => 'CSO DIGILIVE CHAT - DM',
            'team_leader'  => 'AGUNG FAUZI BACHTIAR',
        ])->assertStatus(200)->assertJson(['affected_count' => 2]);

        // 4. Record CTD for Dewi and REQ_OFF for Berdika
        // CTD bersifat insidental di hari-H duty: memotong kuota tahunan dan masuk ke Jadwal Bulanan, bukan Jadwal Matriks & Request
        $ctdRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Dewi Sri Septiani',
            'tanggal' => '2026-11-10',
            'alasan'  => 'Sakit mendadak',
        ])->assertStatus(201);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Berdika Madu',
            'date'            => '2026-11-10',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(200);

        // 5. Verify schedule-matrix returns real username_sip, finger_id, team_leader for Berdika, while CTD is excluded from Jadwal Matriks & Request
        $matrix = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/schedule-matrix?month=11&year=2026&status=FORECAST&layanan=' . urlencode('CSO DIGILIVE CHAT - DM'));
        $matrix->assertStatus(200);

        $rows = collect($matrix->json('nakers'))->keyBy('nama');
        $dewi = $rows['Dewi Sri Septiani'];
        $berdika = $rows['Berdika Madu'];

        $this->assertEquals('dewi.kurniawati', $dewi['username_sip']);
        $this->assertEquals('1234', $dewi['finger_id']);
        $this->assertEquals('CSO', $dewi['level']);
        $this->assertEquals('AGUNG FAUZI BACHTIAR', $dewi['team_leader']);
        $this->assertNull($dewi['days'][10]);
        $this->assertEquals(0, $dewi['total_ctd']);
        $this->assertEmpty($dewi['requests']);

        $this->assertEquals('berdika.cahyadaru', $berdika['username_sip']);
        $this->assertEquals('CSO', $berdika['level']);
        $this->assertEquals('AGUNG FAUZI BACHTIAR', $berdika['team_leader']);
        $this->assertEquals('L', $berdika['days'][10]['type']);
        $this->assertEquals(1, $berdika['total_l']);

        $day10 = $matrix->json('daily_summary.10');
        $this->assertEquals(1, $day10['total_l']);
        $this->assertEquals(0, $day10['total_cuti']);
        $this->assertEquals(0, $day10['total_ctd']);
        $this->assertEquals(1, $day10['total_all']);
        $this->assertEquals(1, $day10['on_duty']);
    }

    public function test_input_ctd_updates_uploaded_final_schedule_and_restores_on_cancel(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 9, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Input CTD', 'jabatan' => 'DC']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'NENG ANNISA NURHIDAYAH',
            'email'     => 'neng.nurhidayah@ts.internal',
            'jabatan'   => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // 1. DC sudah mengunggah Jadwal Final Desember 2026 (tgl 13 jadwal awalnya 'A', tgl 14 'F')
        $schedule = CutiFinalSchedule::create([
            'tahun'                  => 2026,
            'bulan'                  => 12,
            'layanan'                => 'ALL LAYANAN',
            'source_sheet'           => 'GABUNGAN',
            'title'                  => 'Jadwal Final Desember 2026',
            'file_path'              => 'cuti_final_schedules/test_ctd.xlsx',
            'original_filename'      => 'jadwal_des_2026.xlsx',
            'mime_type'              => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'file_size'              => 1024,
            'uploaded_by'            => $dc->id,
            'imported_nakers_count'  => 1,
            'imported_entries_count' => 2,
        ]);

        $entry = CutiFinalScheduleEntry::create([
            'final_schedule_id' => $schedule->id,
            'tahun'             => 2026,
            'bulan'             => 12,
            'user_id'           => $agent->id,
            'row_order'         => 1,
            'nama'              => 'NENG ANNISA NURHIDAYAH',
            'norm_nama'         => 'neng annisa nurhidayah',
            'username_sip'      => 'neng.nurhidayah',
            'layanan'           => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'norm_layanan'      => 'cso digilive chat - myicon+ (ichat)',
            'days'              => ['13' => 'A', '14' => 'F'],
            'shift_summary'     => ['A' => 1, 'F' => 1],
            'total_hari_kerja'  => 2,
            'total_hari'        => 2,
        ]);

        // 2. DC input CTD pada hari-H 2026-12-13 -> memotong kuota & langsung mengubah Jadwal Bulanan tgl 13 menjadi CTD
        $ctdRes = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'NENG ANNISA NURHIDAYAH',
            'tanggal' => '2026-12-13',
            'alasan'  => 'Sakit mendadak hari H',
        ])->assertStatus(201)
          ->assertJsonPath('final_schedule_updated', true)
          ->assertJsonPath('previous_shift', 'A');

        $entry->refresh();
        $this->assertEquals('CTD', $entry->days['13'] ?? $entry->days[13]);
        $this->assertEquals('F', $entry->days['14'] ?? $entry->days[14]);
        $this->assertEquals(1, $entry->total_hari_kerja);

        // Endpoint Jadwal Bulanan (/api/cuti/final-schedules/matrix) langsung menampilkan CTD pada tgl 13
        $finalMatrix = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/final-schedules/matrix?month=12&year=2026')
            ->assertStatus(200);
        $this->assertEquals('CTD', $finalMatrix->json('nakers.0.days.13'));

        // Sementara menu Jadwal Matriks & Request TIDAK berisi CTD
        $reqMatrix = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/schedule-matrix?month=12&year=2026&status=FORECAST')
            ->assertStatus(200);
        $this->assertEmpty($reqMatrix->json('nakers'));

        // Validasi & Approval DC dengan exclude_ctd=1 tidak menampilkan CTD insidental
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/requests?exclude_ctd=1')
            ->assertStatus(200)
            ->assertJsonPath('total', 0);

        // 3. Pembatalan CTD mengembalikan kuota sekaligus mengembalikan shift semula ('A') di Jadwal Bulanan
        $ctdReq = CutiRequest::where('request_type', 'CTD')->firstOrFail();
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$ctdReq->id}/cancel")
            ->assertStatus(200);

        $entry->refresh();
        $this->assertEquals('A', $entry->days['13'] ?? $entry->days[13]);
        $this->assertEquals(2, $entry->total_hari_kerja);
    }

    public function test_naker_submission_schedule_enforces_next_month_wib_and_december_year_rollover(): void
    {
        // Hari ini 8 Desember 2026 WIB -> pengajuan naker wajib untuk Januari 2027
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'    => 'DC Planner',
            'jabatan' => 'NON CSO - DESK CONTROL',
        ]);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'    => 'Naker Lintas Tahun',
            'jabatan' => 'CSO INBOUND',
        ]);
        $agent->assignRole('Agent');

        // Kuota 2026 Naker sudah habis (0 hari sisa), namun kuota 2027 masih baru
        CutiKuota::create([
            'user_id'             => $agent->id,
            'nama'                => 'Naker Lintas Tahun',
            'site'                => 'SMG',
            'layanan'             => 'CSO INBOUND',
            'tahun'               => 2026,
            'hak_cuti'            => 12,
            'cuti_diambil'        => 12,
            'sisa_cuti'           => 0,
            'status_cuti'         => 'CUTI HABIS',
            'monthly_usage'       => ['DES' => 12],
            'kehadiran_pct'       => 100.00,
            'ketepatan_hadir_pct' => 100.00,
            'total_late_minutes'  => 0,
        ]);

        // Rekap melaporkan submission_period aktif: Januari 2027
        $rekapRes = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2027)
            ->assertJsonPath('submission_period.month', 1)
            ->assertJsonPath('submission_period.start_date', '2027-01-01')
            ->assertJsonPath('submission_period.end_date', '2027-01-31')
            ->assertJsonPath('submission_period.label', 'Januari 2027');

        // 1. Pengajuan bulan berjalan (Desember 2026), bulan lalu (Nov 2026), 2 bulan lagi (Feb 2027), dan lintas bulan ditolak 422
        foreach ([
            ['2026-12-20', '2026-12-20', 1, 'Bulan ini'],
            ['2026-11-15', '2026-11-15', 1, 'Bulan lalu'],
            ['2027-02-05', '2027-02-05', 1, 'Dua bulan ke depan'],
            ['2026-12-31', '2027-01-02', 3, 'Lintas Des 2026 - Jan 2027'],
        ] as [$start, $end, $days, $reason]) {
            $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'         => 'Naker Lintas Tahun',
                'request_type' => 'REQ_OFF',
                'start_date'   => $start,
                'end_date'     => $end,
                'total_days'   => $days,
                'alasan'       => $reason,
            ])->assertStatus(422);
        }

        // 2. Pengajuan CUTI_TAHUNAN di Januari 2027 berhasil (memakai kuota 2027, bukan 2026 yang sisa 0)
        $validRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Naker Lintas Tahun',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-10',
            'end_date'     => '2027-01-11',
            'total_days'   => 2,
            'alasan'       => 'Cuti Januari 2027',
        ]);
        $validRes->assertStatus(201);
        $reqId = $validRes->json('data.id');

        // Approval DC hanya memotong kuota tahun 2027, sedangkan 2026 tetap cuti_diambil=12, sisa_cuti=0
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$reqId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuota2026 = CutiKuota::where('nama', 'Naker Lintas Tahun')->where('tahun', 2026)->first();
        $kuota2027 = CutiKuota::where('nama', 'Naker Lintas Tahun')->where('tahun', 2027)->first();
        $this->assertNotNull($kuota2027);
        $this->assertEquals(12, $kuota2026->cuti_diambil);
        $this->assertEquals(0, $kuota2026->sisa_cuti);
        $this->assertEquals(2, $kuota2027->cuti_diambil);
        $this->assertEquals(10, $kuota2027->sisa_cuti);
        $this->assertEquals(2, $kuota2027->monthly_usage['JAN'] ?? 0);

        // 3. Tool langsung DC (Matriks sel & CTD) tetap diizinkan pada bulan berjalan (Desember 2026)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Naker Lintas Tahun',
            'date'            => '2026-12-20',
            'action'          => 'SET',
            'request_type'    => 'REQ_OFF',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(200);

        $otherAgent = User::factory()->create(['name' => 'Naker CTD Des', 'jabatan' => 'CSO INBOUND']);
        $otherAgent->assignRole('Agent');
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Naker CTD Des',
            'tanggal' => '2026-12-22',
            'alasan'  => 'CTD bulan berjalan tetap bisa dicatat DC',
        ])->assertStatus(201);
    }

    public function test_submission_period_handles_month_end_31st_and_wib_timezone_boundary(): void
    {
        $agent = User::factory()->create(['name' => 'Boundary Checker', 'jabatan' => 'CSO INBOUND']);
        $agent->assignRole('Agent');

        // 1. Tanggal 31 Januari 2026 22:00 WIB -> bulan depan HARUS Februari 2026 (bukan Maret karena 31+1 bulan)
        Carbon::setTestNow(Carbon::create(2026, 1, 31, 22, 0, 0, 'Asia/Jakarta'));
        $resEndJan = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap');
        $resEndJan->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2026)
            ->assertJsonPath('submission_period.month', 2)
            ->assertJsonPath('submission_period.start_date', '2026-02-01')
            ->assertJsonPath('submission_period.end_date', '2026-02-28');

        // 2. 31 Januari 2026 18:00 UTC = 1 Februari 2026 01:00 WIB -> sudah masuk Februari di WIB, maka bulan depan = Maret 2026
        Carbon::setTestNow(Carbon::create(2026, 1, 31, 18, 0, 0, 'UTC'));
        $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('submission_period.year', 2026)
            ->assertJsonPath('submission_period.month', 3)
            ->assertJsonPath('submission_period.start_date', '2026-03-01')
            ->assertJsonPath('submission_period.end_date', '2026-03-31');
    }

    public function test_agent_can_submit_ctsk_menikah_and_ctsk_melahirkan_flexible_cross_month_and_deducts_quota(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Pengelola CTSK', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        $agentNikah = User::factory()->create([
            'name'      => 'Agent Menikah',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-10',
        ]);
        $agentNikah->assignRole('Agent');

        $agentMelahirkan = User::factory()->create([
            'name'      => 'Agent Melahirkan',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-10',
        ]);
        $agentMelahirkan->assignRole('Agent');

        // 1. Agent dapat mengajukan CTSK_MENIKAH di luar periode bulan depan (Feb 2027, bukan Jan 2027)
        $resNikah = $this->actingAs($agentNikah, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Menikah',
            'request_type' => 'CTSK_MENIKAH',
            'start_date'   => '2027-02-10',
            'end_date'     => '2027-02-12',
            'total_days'   => 3,
            'alasan'       => 'Cuti menikah lintas periode',
        ]);
        $resNikah->assertStatus(201)->assertJsonPath('data.request_type', 'CTSK_MENIKAH');
        $nikahId = $resNikah->json('data.id');

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$nikahId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaNikah2027 = CutiKuota::where('nama', 'Agent Menikah')->where('tahun', 2027)->first();
        $this->assertEquals(3, $kuotaNikah2027->cuti_diambil);
        $this->assertEquals(9, $kuotaNikah2027->sisa_cuti);
        $this->assertEquals(3, $kuotaNikah2027->monthly_usage['FEB'] ?? 0);

        // 2. Agent dapat mengajukan CTSK_MELAHIRKAN berdurasi 90 hari (lintas Jan-Apr 2027) meski melebihi kuota 12 hari
        $resLahir = $this->actingAs($agentMelahirkan, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Melahirkan',
            'request_type' => 'CTSK_MELAHIRKAN',
            'start_date'   => '2027-01-15',
            'end_date'     => '2027-04-14',
            'total_days'   => 90,
            'alasan'       => 'Cuti melahirkan 90 hari',
        ]);
        $resLahir->assertStatus(201)
            ->assertJsonPath('data.request_type', 'CTSK_MELAHIRKAN')
            ->assertJsonPath('data.total_days', 90);
        $lahirId = $resLahir->json('data.id');

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$lahirId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuotaLahir2027 = CutiKuota::where('nama', 'Agent Melahirkan')->where('tahun', 2027)->first();
        $this->assertEquals(90, $kuotaLahir2027->cuti_diambil);
        $this->assertEquals(0, $kuotaLahir2027->sisa_cuti);

        // 3. Jadwal & Matriks Feb 2027 menampilkan kode CTSK (bukan CUTI) & total_ctsk akurat
        $matrixRes = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=2&year=2027&status=FORECAST');
        $matrixRes->assertStatus(200)
            ->assertJsonPath('summary.total_days_ctsk', 31) // 28 hari melahirkan di Feb + 3 hari menikah di Feb
            ->assertJsonPath('summary.total_days_cuti', 0);

        $nakers = collect($matrixRes->json('nakers'));
        $rowMelahirkan = $nakers->firstWhere('nama', 'Agent Melahirkan');
        $this->assertNotNull($rowMelahirkan);
        $this->assertEquals(28, $rowMelahirkan['total_ctsk']);
        $this->assertEquals(0, $rowMelahirkan['total_cuti']);
        $this->assertEquals('CTSK', $rowMelahirkan['days']['1']['type']);
        $this->assertEquals('CTSK_MELAHIRKAN', $rowMelahirkan['days']['1']['request_type']);

        // 4. Filter request_type=CTSK mengembalikan kedua pengajuan CTSK
        $listAllCtsk = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/requests?request_type=CTSK&per_page=20');
        $listAllCtsk->assertStatus(200);
        $this->assertCount(2, $listAllCtsk->json('data'));

        // 5. Reject CTSK_MELAHIRKAN mengembalikan sisa kuota utuh 12 hari
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$lahirId}/approve", [
            'action'       => 'REJECT',
            'switch_notes' => 'Revisi tanggal oleh HR',
        ])->assertStatus(200);

        $kuotaLahir2027->refresh();
        $this->assertEquals(0, $kuotaLahir2027->cuti_diambil);
        $this->assertEquals(12, $kuotaLahir2027->sisa_cuti);
    }

    public function test_ctsk_respects_min_tenure_rule_and_pending_quota_blocking_for_regular_cuti(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Peninjau CTSK', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        // Agent baru < 1 tahun kerja: ditolak 422 untuk CTSK karena CTSK memotong kuota tahunan
        $newAgent = User::factory()->create([
            'name'      => 'Agent Baru CTSK',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2026-08-01',
        ]);
        $newAgent->assignRole('Agent');

        foreach (['CTSK_MELAHIRKAN', 'CTSK_MENIKAH'] as $type) {
            $this->actingAs($newAgent, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'         => 'Agent Baru CTSK',
                'request_type' => $type,
                'start_date'   => '2027-02-01',
                'end_date'     => '2027-02-03',
                'total_days'   => 3,
                'alasan'       => 'Uji masa kerja CTSK',
            ])->assertStatus(422);
        }

        // Agent lama punya sisa 12 hari di 2027, sudah terpakai 7 hari (sisa 5) lalu submit CTSK_MENIKAH (4 hari PENDING) di Feb 2027 -> sisa efektif tinggal 1 untuk CUTI_TAHUNAN
        $seniorAgent = User::factory()->create([
            'name'      => 'Agent Lama CTSK',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2023-05-01',
        ]);
        $seniorAgent->assignRole('Agent');

        CutiKuota::create([
            'user_id'      => $seniorAgent->id,
            'nama'         => 'Agent Lama CTSK',
            'layanan'      => 'CSO INBOUND',
            'tahun'        => 2027,
            'hak_cuti'     => 12,
            'cuti_diambil' => 7,
            'sisa_cuti'    => 5,
        ]);

        $this->actingAs($seniorAgent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Lama CTSK',
            'request_type' => 'CTSK_MENIKAH',
            'start_date'   => '2027-02-15',
            'end_date'     => '2027-02-18',
            'total_days'   => 4,
            'alasan'       => 'Menikah Februari',
        ])->assertStatus(201);

        // Ajukan CUTI_TAHUNAN 2 hari di Jan 2027 -> harus ditolak 422 karena 4 hari terpakai antrean CTSK (sisa efektif 1)
        $this->actingAs($seniorAgent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Lama CTSK',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-10',
            'end_date'     => '2027-01-11',
            'total_days'   => 2,
            'alasan'       => 'Cuti melebihi sisa efektif',
        ])->assertStatus(422);

        // Ajukan CUTI_TAHUNAN 1 hari di Jan 2027 -> diizinkan (5 - 4 = 1)
        $this->actingAs($seniorAgent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Lama CTSK',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-10',
            'end_date'     => '2027-01-10',
            'total_days'   => 1,
            'alasan'       => 'Cuti sesuai sisa efektif',
        ])->assertStatus(201);

        // DC dapat menyetel sel langsung sebagai CTSK_MENIKAH (memotong 2 hari) & membersihkan kembali selnya (refund 2 hari)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'            => 'Agent Lama CTSK',
            'date'            => '2027-03-01',
            'end_date'        => '2027-03-02',
            'action'          => 'SET',
            'request_type'    => 'CTSK_MENIKAH',
            'schedule_status' => 'FORECAST',
        ])->assertStatus(200);

        $kuotaSenior2027 = CutiKuota::where('nama', 'Agent Lama CTSK')->where('tahun', 2027)->first();
        $this->assertEquals(9, $kuotaSenior2027->cuti_diambil);
        $this->assertEquals(3, $kuotaSenior2027->sisa_cuti);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Agent Lama CTSK',
            'date'   => '2027-03-01',
            'end_date' => '2027-03-02',
            'action' => 'CLEAR',
        ])->assertStatus(200);

        $kuotaSenior2027->refresh();
        $this->assertEquals(7, $kuotaSenior2027->cuti_diambil);
        $this->assertEquals(5, $kuotaSenior2027->sisa_cuti);
    }

    public function test_non_consecutive_dates_requested_counts_exact_selected_days_and_allows_dates_in_between(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Checker Acak', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'Agent Pilih Acak',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // Agent memilih 20 Jan dan 26 Jan 2027 saja (tidak berurutan) -> harus terbaca 2 hari, bukan 7 hari
        $res = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Pilih Acak',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-20',
            'end_date'        => '2027-01-26',
            'dates_requested' => ['2027-01-20', '2027-01-26'],
            'total_days'      => 2,
            'alasan'          => 'Libur tanggal acak',
        ]);
        $res->assertStatus(201)->assertJsonPath('data.total_days', 2);

        // Pengajuan lain di tanggal di antaranya (22 Jan 2027) tidak bentrok karena hanya 20 & 26 yang diambil
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Pilih Acak',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-22',
            'end_date'        => '2027-01-22',
            'dates_requested' => ['2027-01-22'],
            'total_days'      => 1,
            'alasan'          => 'Cuti tanggal sela',
        ])->assertStatus(201);

        $matrix = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/schedule-matrix?month=1&year=2027&status=PENDING');
        $matrix->assertStatus(200);
        $row = collect($matrix->json('nakers'))->firstWhere('nama', 'Agent Pilih Acak');
        $this->assertNotNull($row);
        $this->assertEquals(2, $row['total_l']);
        $this->assertEquals(1, $row['total_cuti']);
        $this->assertEquals('L', $row['days']['20']['type'] ?? null);
        $this->assertNull($row['days']['21'] ?? null);
        $this->assertEquals('CUTI', $row['days']['22']['type'] ?? null);
        $this->assertEquals('L', $row['days']['26']['type'] ?? null);
    }

    public function test_multi_type_batch_request_creates_atomically_and_rejects_cross_item_clashes_or_over_quota(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $agent = User::factory()->create([
            'name'      => 'Agent Multi Tipe',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // 1. Tanggal bentrok antar jenis permohonan di 1 formulir harus ditolak atomik (0 row dibuat)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'   => 'Agent Multi Tipe',
            'alasan' => 'Test bentrok antar jenis',
            'items'  => [
                [
                    'request_type'    => 'REQ_OFF',
                    'start_date'      => '2027-01-10',
                    'end_date'        => '2027-01-10',
                    'dates_requested' => ['2027-01-10'],
                    'total_days'      => 1,
                ],
                [
                    'request_type'    => 'CUTI_TAHUNAN',
                    'start_date'      => '2027-01-10',
                    'end_date'        => '2027-01-11',
                    'dates_requested' => ['2027-01-10', '2027-01-11'],
                    'total_days'      => 2,
                ],
            ],
        ])->assertStatus(422);
        $this->assertEquals(0, CutiRequest::where('nama', 'Agent Multi Tipe')->count());

        // 2. Akumulasi 2 baris CUTI_TAHUNAN melebihi sisa kuota 12 hari harus ditolak atomik (0 row dibuat)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'   => 'Agent Multi Tipe',
            'alasan' => 'Test kuota kumulatif',
            'items'  => [
                [
                    'request_type' => 'CUTI_TAHUNAN',
                    'start_date'   => '2027-01-01',
                    'end_date'     => '2027-01-07',
                    'total_days'   => 7,
                ],
                [
                    'request_type' => 'CUTI_TAHUNAN',
                    'start_date'   => '2027-01-15',
                    'end_date'     => '2027-01-21',
                    'total_days'   => 7,
                ],
            ],
        ])->assertStatus(422);
        $this->assertEquals(0, CutiRequest::where('nama', 'Agent Multi Tipe')->count());

        // 3. Pengiriman valid 3 jenis sekaligus (REQ_OFF + CUTI_TAHUNAN + CTSK_MENIKAH) berhasil membuat 3 permohonan terpisah
        $okRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'   => 'Agent Multi Tipe',
            'alasan' => 'Jadwal lengkap Januari dan Menikah Feb',
            'items'  => [
                [
                    'request_type'    => 'REQ_OFF',
                    'start_date'      => '2027-01-05',
                    'end_date'        => '2027-01-12',
                    'dates_requested' => ['2027-01-05', '2027-01-12'],
                    'total_days'      => 2,
                ],
                [
                    'request_type'    => 'CUTI_TAHUNAN',
                    'start_date'      => '2027-01-20',
                    'end_date'        => '2027-01-26',
                    'dates_requested' => ['2027-01-20', '2027-01-26'],
                    'total_days'      => 2,
                ],
                [
                    'request_type' => 'CTSK_MENIKAH',
                    'start_date'   => '2027-02-10',
                    'end_date'     => '2027-02-12',
                    'total_days'   => 3,
                ],
            ],
        ]);
        $okRes->assertStatus(201);
        $this->assertCount(3, $okRes->json('items'));
        $this->assertEquals(3, CutiRequest::where('nama', 'Agent Multi Tipe')->count());
    }

    public function test_dc_dashboard_analytics_endpoints_for_dc_and_role_protection(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Analitik', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL']);
        $dc->assignRole('DC');

        $agent1 = User::factory()->create(['name' => 'Agent Inbound Satu', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-01-01']);
        $agent1->assignRole('Agent');
        $agent2 = User::factory()->create(['name' => 'Agent Inbound Dua', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-02-01']);
        $agent2->assignRole('Agent');
        $agent3 = User::factory()->create(['name' => 'Agent Email Satu', 'jabatan' => 'CSO EMAIL', 'join_date' => '2024-03-01']);
        $agent3->assignRole('Agent');

        // Agent tidak boleh akses DC dashboard
        $this->actingAs($agent1, 'sanctum')
            ->getJson('/api/cuti/dc-dashboard')
            ->assertStatus(403);

        // Agent1 ajukan CUTI_TAHUNAN 2 tgl (5 & 10 Jan 2027) -> lalu di-ACC DC
        $r1 = $this->actingAs($agent1, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Inbound Satu',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-10',
            'dates_requested' => ['2027-01-05', '2027-01-10'],
            'total_days'      => 2,
            'alasan'          => 'Cuti keluarga',
        ]);
        $r1->assertStatus(201);
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/requests/' . $r1->json('data.id') . '/approve', [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        // Agent2 ajukan REQ_OFF tgl 5 Jan 2027 (masih PENDING)
        $this->actingAs($agent2, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Inbound Dua',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-05',
            'dates_requested' => ['2027-01-05'],
            'total_days'      => 1,
            'alasan'          => 'Libur rutin',
        ])->assertStatus(201);

        // DC input CTD untuk Agent3 pada 10 Jan 2027
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Email Satu',
            'tanggal' => '2027-01-10',
            'alasan'  => 'Mendadak',
        ])->assertStatus(201);

        // Ajuan yang ditolak tidak boleh masuk hitungan aktif
        $rej = $this->actingAs($agent3, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Email Satu',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-18',
            'end_date'        => '2027-01-18',
            'dates_requested' => ['2027-01-18'],
            'total_days'      => 1,
            'alasan'          => 'Ditolak test',
        ]);
        $rej->assertStatus(201);
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/requests/' . $rej->json('data.id') . '/approve', [
            'action'       => 'REJECT',
            'switch_notes' => 'Kuota tanggal penuh',
        ])->assertStatus(200);

        // Histori 2026 di CutiKuota untuk test trend 2026
        CutiKuota::updateOrCreate(
            ['nama' => 'Agent Inbound Satu', 'tahun' => 2026],
            [
                'user_id'       => $agent1->id,
                'layanan'       => 'CSO INBOUND',
                'hak_cuti'      => 12,
                'cuti_diambil'  => 3,
                'sisa_cuti'     => 9,
                'monthly_usage' => ['JAN' => 2, 'MEI' => 1],
            ]
        );

        // Verifikasi All Layanan pada Jan 2027 + trend_tahun 2026
        $dashAll = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/dc-dashboard?month=1&year=2027&trend_tahun=2026');
        $dashAll->assertStatus(200);

        // a. Summary All: 4 total_naker (DC + 3 Agent), 2 pengajuan cuti (1 Cuti + 1 CTD), 1 Req OFF
        $dashAll->assertJsonPath('summary.all.total_naker', 4);
        $dashAll->assertJsonPath('summary.all.cuti_pengajuan', 2);
        $dashAll->assertJsonPath('summary.all.off_pengajuan', 1);
        $dashAll->assertJsonPath('summary.all.days_cuti_all', 3); // 2 hr Cuti + 1 hr CTD
        $dashAll->assertJsonPath('summary.all.days_off', 1);

        // b. Daily column: tgl 5 -> 1 Cuti & 1 OFF (total 2), tgl 10 -> 1 Cuti & 1 CTD (total 2)
        $daily = collect($dashAll->json('daily_requests'));
        $day5 = $daily->firstWhere('day', 5);
        $day10 = $daily->firstWhere('day', 10);
        $this->assertEquals(1, $day5['cuti_count']);
        $this->assertEquals(1, $day5['off_count']);
        $this->assertEquals(2, $day5['total_all']);
        $this->assertEquals(1, $day10['cuti_count']);
        $this->assertEquals(1, $day10['ctd_count']);
        $this->assertEquals(2, $day10['total_cuti_ctd']);
        $this->assertCount(3, $dashAll->json('applicant_list'));

        // c. Pie stats: 2 dari 4 naker mengambil Cuti/CTD (50.0%), 1 hanya OFF (25.0%), 1 tidak mengajukan (25.0%)
        $dashAll->assertJsonPath('pie_stats.total_naker', 4);
        $dashAll->assertJsonPath('pie_stats.naker_cuti_ctd_count', 2);
        $this->assertEquals(50.0, (float)$dashAll->json('pie_stats.pct_cuti_ctd_of_naker'));
        $dashAll->assertJsonPath('pie_stats.naker_off_only_count', 1);
        $dashAll->assertJsonPath('pie_stats.naker_no_request_count', 1);

        // d. Trend 2026: JAN = 2, MEI = 1, total = 3
        $trendMonths = collect($dashAll->json('monthly_trend.months'));
        $this->assertEquals(2, $trendMonths->firstWhere('key', 'JAN')['cuti_days']);
        $this->assertEquals(1, $trendMonths->firstWhere('key', 'MEI')['cuti_days']);
        $dashAll->assertJsonPath('monthly_trend.total_year_cuti_days', 3);

        // Filter Layanan CSO INBOUND: 2 naker (agent1 & agent2), 1 cuti_pengajuan (50%), 1 off_only (50%)
        $dashInbound = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/dc-dashboard?month=1&year=2027&trend_tahun=2027&layanan=CSO%20INBOUND');
        $dashInbound->assertStatus(200);
        $dashInbound->assertJsonPath('summary.filtered.total_naker', 2);
        $dashInbound->assertJsonPath('summary.filtered.cuti_pengajuan', 1);
        $dashInbound->assertJsonPath('summary.filtered.off_pengajuan', 1);
        $dashInbound->assertJsonPath('summary.all.cuti_pengajuan', 2); // All tetap utuh
        $this->assertEquals(50.0, (float)$dashInbound->json('pie_stats.pct_cuti_ctd_of_naker'));
        $this->assertCount(2, $dashInbound->json('applicant_list'));
    }

    public function test_dc_can_upload_download_and_delete_final_schedules_with_role_protection(): void
    {
        Storage::fake('public');
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Uploader', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        $agent = User::factory()->create(['name' => 'Agent Jadwal Final', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-01-01']);
        $agent->assignRole('Agent');

        // Pengajuan yang sudah di-ACC DC di Jan 2027 (belum company_approved)
        $approvedReq = CutiRequest::create([
            'user_id'             => $agent->id,
            'nama'                => 'Agent Jadwal Final',
            'layanan'             => 'CSO INBOUND',
            'request_type'        => 'CUTI_TAHUNAN',
            'start_date'          => '2027-01-12',
            'end_date'            => '2027-01-12',
            'dates_requested'     => ['2027-01-12'],
            'dates_approved'      => ['2027-01-12'],
            'total_days'          => 1,
            'alasan'              => 'Cuti',
            'status'              => 'APPROVED_SESUAI',
            'company_approved'    => false,
        ]);

        $pdfBytes = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $pdfFake = UploadedFile::fake()->createWithContent('jadwal-final-jan-2027.pdf', $pdfBytes);

        // Agent tidak boleh upload atau hapus Jadwal Final (403)
        $this->actingAs($agent, 'sanctum')->post('/api/cuti/final-schedules', [
            'file'  => $pdfFake,
            'tahun' => 2027,
            'bulan' => 1,
        ], ['Accept' => 'application/json'])->assertStatus(403);

        // DC berhasil upload jadwal final + menandai ACC DC sebagai company_approved
        $uploadRes = $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules', [
            'file'                  => $pdfFake,
            'tahun'                 => 2027,
            'bulan'                 => 1,
            'layanan'               => 'CSO INBOUND',
            'title'                 => 'Jadwal Final Jan 2027 Inbound',
            'notes'                 => 'Disahkan manajemen',
            'mark_company_approved' => 1,
        ], ['Accept' => 'application/json']);

        $uploadRes->assertStatus(201)
            ->assertJsonPath('data.title', 'Jadwal Final Jan 2027 Inbound')
            ->assertJsonPath('data.approved_requests_count', 1);

        $scheduleId = $uploadRes->json('data.id');
        $storedPath = $uploadRes->json('data.file_path');
        Storage::disk('public')->assertExists($storedPath);

        $approvedReq->refresh();
        $this->assertTrue((bool)$approvedReq->company_approved);

        // List & file stream tersedia (inline preview maupun unduh asli persis byte-for-byte)
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/final-schedules?tahun=2027&bulan=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.has_file', true)
            ->assertJsonPath('data.0.original_filename', 'jadwal-final-jan-2027.pdf');

        $inlineRes = $this->actingAs($dc, 'sanctum')
            ->get("/api/cuti/final-schedules/{$scheduleId}/file")
            ->assertStatus(200);
        $this->assertStringContainsString('inline;', (string)$inlineRes->headers->get('Content-Disposition'));

        $downloadRes = $this->actingAs($dc, 'sanctum')
            ->get("/api/cuti/final-schedules/{$scheduleId}/file?download=1")
            ->assertStatus(200);
        $this->assertStringContainsString('attachment; filename="jadwal-final-jan-2027.pdf"', (string)$downloadRes->headers->get('Content-Disposition'));
        $this->assertSame($pdfBytes, file_get_contents($downloadRes->getFile()->getPathname()));

        // Agent juga ditolak saat mencoba menghapus
        $this->actingAs($agent, 'sanctum')
            ->deleteJson("/api/cuti/final-schedules/{$scheduleId}")
            ->assertStatus(403);

        // DC menghapus arsip jadwal final beserta file fisik
        $this->actingAs($dc, 'sanctum')
            ->deleteJson("/api/cuti/final-schedules/{$scheduleId}")
            ->assertStatus(200);

        $this->assertEquals(0, CutiFinalSchedule::count());
        Storage::disk('public')->assertMissing($storedPath);
    }

    public function test_submission_window_defaults_to_day_5_through_10_and_blocks_outside_dates(): void
    {
        $dc = User::factory()->create(['name' => 'DC Window Check', 'jabatan' => 'NON CSO - DESK CONTROL']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'Agent Window Check',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // 1. Tanggal 4 Desember 2026 WIB -> ditutup (422 untuk REQ_OFF, CUTI_TAHUNAN, CTSK)
        Carbon::setTestNow(Carbon::create(2026, 12, 4, 23, 59, 0, 'Asia/Jakarta'));
        $rekapClosed = $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap')->assertStatus(200);
        $rekapClosed->assertJsonPath('submission_period.window_is_open', false)
            ->assertJsonPath('submission_period.window_start_day', 5)
            ->assertJsonPath('submission_period.window_end_day', 10)
            ->assertJsonPath('submission_period.window_mode', 'SCHEDULED');

        foreach ([
            ['REQ_OFF', '2027-01-15', '2027-01-15'],
            ['CUTI_TAHUNAN', '2027-01-16', '2027-01-16'],
            ['CTSK_MENIKAH', '2027-02-10', '2027-02-10'],
        ] as [$type, $start, $end]) {
            $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'         => 'Agent Window Check',
                'request_type' => $type,
                'start_date'   => $start,
                'end_date'     => $end,
                'total_days'   => 1,
                'alasan'       => 'Coba ajukan sebelum tgl 5',
            ])->assertStatus(422)
                ->assertJsonPath('submission_period.window_is_open', false);
        }

        // 2. Tanggal 5 Desember 2026 00:01 WIB -> dibuka (REQ_OFF & CTSK berhasil)
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 0, 1, 0, 'Asia/Jakarta'));
        $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('submission_period.window_is_open', true);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Window Check',
            'request_type' => 'REQ_OFF',
            'start_date'   => '2027-01-15',
            'end_date'     => '2027-01-15',
            'total_days'   => 1,
            'alasan'       => 'Ajukan pas tgl 5',
        ])->assertStatus(201);

        // 3. Tanggal 10 Desember 2026 23:55 WIB -> masih dibuka
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 23, 55, 0, 'Asia/Jakarta'));
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Window Check',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-18',
            'end_date'     => '2027-01-18',
            'total_days'   => 1,
            'alasan'       => 'Ajukan pas tgl 10',
        ])->assertStatus(201);

        // 4. Tanggal 11 Desember 2026 00:01 WIB -> otomatis ditutup lagi, namun CTD oleh DC tetap bisa
        Carbon::setTestNow(Carbon::create(2026, 12, 11, 0, 1, 0, 'Asia/Jakarta'));
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Window Check',
            'request_type' => 'REQ_OFF',
            'start_date'   => '2027-01-20',
            'end_date'     => '2027-01-20',
            'total_days'   => 1,
            'alasan'       => 'Coba ajukan tgl 11',
        ])->assertStatus(422)
            ->assertJsonPath('submission_period.window_is_open', false);

        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Window Check',
            'tanggal' => '2026-12-11',
            'alasan'  => 'CTD darurat tetap bisa dicatat DC kapan saja',
        ])->assertStatus(201);
    }

    public function test_dc_can_open_close_and_configure_submission_window_dates_in_settings(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Window Admin', 'jabatan' => 'NON CSO - DESK CONTROL']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'Agent Config Test',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // 1. Agent ditolak (403) jika mencoba mengubah tanggal buka-tutup pengajuan
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/settings', [
            'submission_window_start_day' => 1,
            'submission_window_end_day'   => 25,
            'submission_window_mode'      => 'SCHEDULED',
        ])->assertStatus(403);

        // Awal tgl 13 Des -> gagal (422) karena default 5-10
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Config Test',
            'request_type' => 'REQ_OFF',
            'start_date'   => '2027-01-12',
            'end_date'     => '2027-01-12',
            'total_days'   => 1,
            'alasan'       => 'Sebelum DC ubah jadwal',
        ])->assertStatus(422);

        // 2. DC mengubah rentang tanggal buka menjadi tgl 10 s/d 15 -> hari ini (tgl 13) otomatis DIBUKA!
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'submission_window_start_day' => 10,
            'submission_window_end_day'   => 15,
            'submission_window_mode'      => 'SCHEDULED',
        ])->assertStatus(200)
            ->assertJsonPath('rules.submission_window_start_day', 10)
            ->assertJsonPath('rules.submission_window_end_day', 15)
            ->assertJsonPath('submission_period.window_is_open', true);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Config Test',
            'request_type' => 'REQ_OFF',
            'start_date'   => '2027-01-12',
            'end_date'     => '2027-01-12',
            'total_days'   => 1,
            'alasan'       => 'Setelah DC ubah rentang jadi 10-15',
        ])->assertStatus(201);

        // 3. DC menutup paksa secara manual meski sedang di rentang 10-15 -> DITUTUP (422)
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'submission_window_mode' => 'CLOSED',
        ])->assertStatus(200)
            ->assertJsonPath('submission_period.window_is_open', false);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Config Test',
            'request_type' => 'REQ_OFF',
            'start_date'   => '2027-01-13',
            'end_date'     => '2027-01-13',
            'total_days'   => 1,
            'alasan'       => 'Saat ditutup manual DC',
        ])->assertStatus(422);

        // 4. DC kembalikan rentang ke tgl 5-10 & uji pembukaan manual di tgl 20 lalu lintas-bulan tgl 25 s/d 5
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 10, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'submission_window_start_day' => 5,
            'submission_window_end_day'   => 10,
            'submission_window_mode'      => 'OPEN',
        ])->assertStatus(200)
            ->assertJsonPath('submission_period.window_is_open', true);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Config Test',
            'request_type' => 'CUTI_TAHUNAN',
            'start_date'   => '2027-01-22',
            'end_date'     => '2027-01-22',
            'total_days'   => 1,
            'alasan'       => 'Dibuka manual DC tgl 20',
        ])->assertStatus(201);

        // Uji jadwal lintas akhir bulan (tgl 25 s/d tgl 5) -> tgl 28 Des aktif, tgl 12 Des tutup
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'submission_window_start_day' => 25,
            'submission_window_end_day'   => 5,
            'submission_window_mode'      => 'SCHEDULED',
        ])->assertStatus(200);

        Carbon::setTestNow(Carbon::create(2026, 12, 28, 10, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('submission_period.window_is_open', true);

        Carbon::setTestNow(Carbon::create(2026, 12, 12, 10, 0, 0, 'Asia/Jakarta'));
        $this->actingAs($agent, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('submission_period.window_is_open', false);
    }

    public function test_quota_deducts_on_approve_and_restores_on_cancel_reject_and_matrix_clear(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Logic Checker', 'jabatan' => 'NON CSO - DESK CONTROL']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'Agent Logic Checker',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        $other = User::factory()->create([
            'name'      => 'Agent Other Owner',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $other->assignRole('Agent');

        // 1. Agent mengajukan 1 hari CUTI_TAHUNAN & 1 hari PENDING lainnya -> total 2 tanggal (sesuai batas), sisa masih 12 saat PENDING
        $resMain = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Logic Checker',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-10',
            'end_date'        => '2027-01-10',
            'dates_requested' => ['2027-01-10'],
            'total_days'      => 1,
            'alasan'          => 'Cuti utama 1 hari',
        ])->assertStatus(201);
        $mainId = $resMain->json('data.id');

        $resPendingSelfCancel = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Logic Checker',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-18',
            'end_date'        => '2027-01-18',
            'dates_requested' => ['2027-01-18'],
            'total_days'      => 1,
            'alasan'          => 'Salah pilih tanggal',
        ])->assertStatus(201);
        $selfCancelId = $resPendingSelfCancel->json('data.id');

        $this->assertDatabaseHas('cuti_kuotas', [
            'nama' => 'Agent Logic Checker', 'tahun' => 2027, 'hak_cuti' => 12, 'cuti_diambil' => 0, 'sisa_cuti' => 12,
        ]);

        // Naker lain dilarang membatalkan pengajuan orang lain (403); pemilik boleh cancel PENDING miliknya sendiri
        $this->actingAs($other, 'sanctum')->postJson("/api/cuti/requests/{$selfCancelId}/cancel")->assertStatus(403);
        $this->actingAs($agent, 'sanctum')->postJson("/api/cuti/requests/{$selfCancelId}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');

        // 2. DC ACC pengajuan 1 hari -> cuti_diambil = 1, sisa_cuti = 11
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$mainId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);

        $kuota2027 = CutiKuota::where('nama', 'Agent Logic Checker')->where('tahun', 2027)->first();
        $this->assertEquals(1, $kuota2027->cuti_diambil);
        $this->assertEquals(11, $kuota2027->sisa_cuti);
        $this->assertEquals(1, $kuota2027->monthly_usage['JAN'] ?? 0);

        // Agent tidak boleh membatalkan sepihak setelah di-ACC DC (422)
        $this->actingAs($agent, 'sanctum')->postJson("/api/cuti/requests/{$mainId}/cancel")->assertStatus(422);

        // 3. Meski sudah ACC Perusahaan (ACTUAL), pembatalan oleh DC tetap mengembalikan kuota penuh & clear company_approved
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/batch-approve-company', [
            'request_ids' => [$mainId],
        ])->assertStatus(200);
        $this->assertDatabaseHas('cuti_requests', ['id' => $mainId, 'company_approved' => true]);

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$mainId}/cancel", [
            'reason' => 'Batal karena operasional',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED')
            ->assertJsonPath('data.company_approved', false);

        $kuota2027->refresh();
        $this->assertEquals(0, $kuota2027->cuti_diambil);
        $this->assertEquals(12, $kuota2027->sisa_cuti);
        $this->assertEquals(0, $kuota2027->monthly_usage['JAN'] ?? 0);

        // 4. Switch -> Reject -> Approve Sesuai menyinkronkan total_days & kuota dengan tepat
        $res2 = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Logic Checker',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-20',
            'end_date'        => '2027-01-21',
            'dates_requested' => ['2027-01-20', '2027-01-21'],
            'total_days'      => 2,
            'alasan'          => 'Cuti 2 hari',
        ])->assertStatus(201);
        $req2Id = $res2->json('data.id');

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$req2Id}/approve", [
            'action'         => 'APPROVE_SWITCH',
            'dates_approved' => ['2027-01-22', '2027-01-23', '2027-01-24', '2027-01-25'],
        ])->assertStatus(200);
        $kuota2027->refresh();
        $this->assertEquals(4, $kuota2027->cuti_diambil);
        $this->assertEquals(8, $kuota2027->sisa_cuti);

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$req2Id}/approve", [
            'action' => 'REJECT',
        ])->assertStatus(200);
        $kuota2027->refresh();
        $this->assertEquals(0, $kuota2027->cuti_diambil);
        $this->assertEquals(12, $kuota2027->sisa_cuti);

        // Approve Sesuai kembali ke tanggal awal 2 hari -> total_days = 2, sisa_cuti = 10
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$req2Id}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200)
            ->assertJsonPath('data.total_days', 2);
        $kuota2027->refresh();
        $this->assertEquals(2, $kuota2027->cuti_diambil);
        $this->assertEquals(10, $kuota2027->sisa_cuti);

        // 5. CTD memotong 1 kuota + 1 total_ctd; pembatalan CTD mengembalikan kuota & total_ctd
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Logic Checker',
            'tanggal' => '2027-01-28',
            'alasan'  => 'CTD salah input',
        ])->assertStatus(201);
        $ctdReq = CutiRequest::where('nama', 'Agent Logic Checker')->where('request_type', 'CTD')->firstOrFail();

        $kuota2027->refresh();
        $this->assertEquals(3, $kuota2027->cuti_diambil);
        $this->assertEquals(9, $kuota2027->sisa_cuti);
        $this->assertEquals(1, $kuota2027->total_ctd);

        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$ctdReq->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'CANCELLED');
        $kuota2027->refresh();
        $this->assertEquals(2, $kuota2027->cuti_diambil);
        $this->assertEquals(10, $kuota2027->sisa_cuti);
        $this->assertEquals(0, $kuota2027->total_ctd);

        // 6. Hapus 1 tanggal lewat Matriks CLEAR -> mengembalikan 1 hari tanpa menyentuh riwayat REJECTED/CANCELLED
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/update-schedule-cell', [
            'nama'   => 'Agent Logic Checker',
            'date'   => '2027-01-20',
            'action' => 'CLEAR',
        ])->assertStatus(200);
        $kuota2027->refresh();
        $this->assertEquals(1, $kuota2027->cuti_diambil);
        $this->assertEquals(11, $kuota2027->sisa_cuti);
        $this->assertDatabaseHas('cuti_requests', ['id' => $mainId, 'status' => 'CANCELLED']);

        // 7. REQ_OFF disetujui maupun dibatalkan tidak mengubah kuota cuti tahunan
        $resOff = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Logic Checker',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-05',
            'dates_requested' => ['2027-01-05'],
            'total_days'      => 1,
            'alasan'          => 'Libur biasa',
        ])->assertStatus(201);
        $offId = $resOff->json('data.id');
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$offId}/approve", [
            'action' => 'APPROVE_SESUAI',
        ])->assertStatus(200);
        $this->actingAs($dc, 'sanctum')->postJson("/api/cuti/requests/{$offId}/cancel")->assertStatus(200);
        $kuota2027->refresh();
        $this->assertEquals(1, $kuota2027->cuti_diambil);
        $this->assertEquals(11, $kuota2027->sisa_cuti);
    }

    public function test_daily_cuti_quota_one_tenth_per_layanan_blocks_when_full_for_all_roles(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        // 1. Buat layanan dengan 100 naker -> batas cuti harian = 100 / 10 = 10 orang/hari
        $nowStr = now()->toDateTimeString();
        $bulkRows = [];
        for ($i = 1; $i <= 100; $i++) {
            $bulkRows[] = [
                'nama'        => "Agent Seratus {$i}",
                'site'        => 'SMG',
                'layanan'     => 'CSO LAYANAN SERATUS',
                'tahun'       => 2027,
                'hak_cuti'    => 12,
                'cuti_diambil'=> 0,
                'sisa_cuti'   => 12,
                'status_cuti' => 'SISA CUTI AMAN',
                'created_at'  => $nowStr,
                'updated_at'  => $nowStr,
            ];
        }
        CutiKuota::insert($bulkRows);

        // 10 agent pertama di layanan 100 orang mengajukan CUTI_TAHUNAN pada tanggal 2027-01-15 -> semua berhasil (201)
        $createdReqIds = [];
        for ($i = 1; $i <= 10; $i++) {
            $u = User::factory()->create([
                'name'      => "Agent Seratus {$i}",
                'jabatan'   => 'CSO LAYANAN SERATUS',
                'join_date' => '2024-01-01',
            ]);
            $u->assignRole('Agent');

            $res = $this->actingAs($u, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => "Agent Seratus {$i}",
                'request_type'    => 'CUTI_TAHUNAN',
                'start_date'      => '2027-01-15',
                'end_date'        => '2027-01-15',
                'dates_requested' => ['2027-01-15'],
                'total_days'      => 1,
                'alasan'          => "Cuti ke-{$i}",
            ])->assertStatus(201);
            $createdReqIds[] = $res->json('data.id');
        }

        // Cek endpoint GET /api/cuti/daily-quota melaporkan 10/10 penuh pada 2027-01-15
        $agent11 = User::factory()->create([
            'name'      => 'Agent Seratus 11',
            'jabatan'   => 'CSO LAYANAN SERATUS',
            'join_date' => '2024-01-01',
        ]);
        $agent11->assignRole('Agent');

        $this->actingAs($agent11, 'sanctum')
            ->getJson('/api/cuti/daily-quota?year=2027&month=1')
            ->assertStatus(200)
            ->assertJsonPath('total_naker', 100)
            ->assertJsonPath('max_daily_cuti', 10)
            ->assertJsonPath('dates.2027-01-15.used', 10)
            ->assertJsonPath('dates.2027-01-15.remaining', 0)
            ->assertJsonPath('dates.2027-01-15.is_full', true)
            ->assertJsonPath('dates.2027-01-16.used', 0)
            ->assertJsonPath('dates.2027-01-16.is_full', false);

        // 2. Agent ke-11 ditolak (422) dengan pesan "Kuota CUTI tgl tsb Penuh" pada 2027-01-15
        $blockedRes = $this->actingAs($agent11, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Seratus 11',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-15',
            'end_date'        => '2027-01-15',
            'dates_requested' => ['2027-01-15'],
            'total_days'      => 1,
            'alasan'          => 'Coba tgl penuh',
        ])->assertStatus(422);
        $this->assertStringContainsString('Kuota CUTI tgl tsb Penuh', (string)$blockedRes->json('message'));

        // Agent ke-11 tetap bisa REQ_OFF di tanggal tersebut atau CUTI_TAHUNAN di tanggal lain (2027-01-16)
        $this->actingAs($agent11, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Seratus 11',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-15',
            'end_date'        => '2027-01-15',
            'dates_requested' => ['2027-01-15'],
            'total_days'      => 1,
            'alasan'          => 'Libur reguler tgl penuh cuti',
        ])->assertStatus(201);

        // 3. Jika salah satu dari 10 agent membatalkan cuti, slot terbuka kembali dan naker lain bisa mengajukan
        $agent1User = User::where('name', 'Agent Seratus 1')->firstOrFail();
        $this->actingAs($agent1User, 'sanctum')
            ->postJson("/api/cuti/requests/{$createdReqIds[0]}/cancel")
            ->assertStatus(200);

        $agent12 = User::factory()->create([
            'name'      => 'Agent Seratus 12',
            'jabatan'   => 'CSO LAYANAN SERATUS',
            'join_date' => '2024-01-01',
        ]);
        $agent12->assignRole('Agent');

        $this->actingAs($agent12, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Seratus 12',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-15',
            'end_date'        => '2027-01-15',
            'dates_requested' => ['2027-01-15'],
            'total_days'      => 1,
            'alasan'          => 'Mengisi slot setelah batal',
        ])->assertStatus(201);

        // 4. Berlaku untuk semua role naker (termasuk DC & TS pada layanan masing-masing)
        $dc1 = User::factory()->create(['name' => 'DC Satu', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL', 'join_date' => '2024-01-01']);
        $dc1->assignRole('DC');
        $dc2 = User::factory()->create(['name' => 'DC Dua', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL', 'join_date' => '2024-01-01']);
        $dc2->assignRole('DC');

        // Layanan DC < 10 naker -> batas minimal 1 orang/hari
        $this->actingAs($dc1, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'DC Satu',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-20',
            'end_date'        => '2027-01-20',
            'dates_requested' => ['2027-01-20'],
            'total_days'      => 1,
            'alasan'          => 'Cuti DC pertama',
        ])->assertStatus(201);

        // DC Kedua pada tanggal sama di layanan DC ditolak 422 "Kuota CUTI tgl tsb Penuh"
        $dcBlocked = $this->actingAs($dc2, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'DC Dua',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-20',
            'end_date'        => '2027-01-20',
            'dates_requested' => ['2027-01-20'],
            'total_days'      => 1,
            'alasan'          => 'Cuti DC kedua tgl penuh',
        ])->assertStatus(422);
        $this->assertStringContainsString('Kuota CUTI tgl tsb Penuh', (string)$dcBlocked->json('message'));
    }

    private function buildSampleCombinedFinalScheduleXlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $cover = $spreadsheet->getActiveSheet();
        $cover->setTitle('COVER JADWAL');
        $cover->setCellValue('B17', 'PENGAJUAN JADWAL DESEMBER 2026');

        // Sheet individual (dengan trailing Nov + Dec untuk memastikan parser memilih GABUNGAN)
        $inboundWs = $spreadsheet->createSheet();
        $inboundWs->setTitle('INBOUND');
        $inboundWs->setCellValue('A5', 'NO');
        $inboundWs->setCellValue('B5', 'NAMA');
        $inboundWs->setCellValue('G5', 'LAYANAN');

        // Sheet GABUNGAN sesuai format JADWAL ALL LAYANAN DESEMBER 2026
        $gab = $spreadsheet->createSheet();
        $gab->setTitle('GABUNGAN');
        $gab->setCellValue('A1', 'JADWAL GABUNGAN');

        $headers = [
            1 => 'NO', 2 => 'NAMA', 3 => 'EMAIL CORPO', 4 => 'NIP', 5 => 'USERNAME SIP',
            6 => 'NO AKUN FINGER', 7 => 'JENIS KELAMIN', 8 => 'LEVEL', 9 => 'LAYANAN', 10 => 'TEAM LEADER',
            11 => 'December', 43 => 'JUMLAH SHIFT', 60 => 'TOTAL HARI KERJA', 61 => 'TOTAL HARI',
        ];
        foreach ($headers as $colIdx => $label) {
            $gab->setCellValue([$colIdx, 3], $label);
        }

        for ($d = 1; $d <= 31; $d++) {
            $dt = Carbon::create(2026, 12, $d, 0, 0, 0);
            $colIdx = 10 + $d; // K..AO
            $gab->setCellValue([$colIdx, 4], $dt->format('l'));
            $gab->setCellValue([$colIdx, 5], ExcelDate::PHPToExcel($dt));
        }

        $r = 6;
        foreach ($rows as $idx => $person) {
            $gab->setCellValue([1, $r], $idx + 1);
            $gab->setCellValue([2, $r], $person['nama']);
            $gab->setCellValue([3, $r], $person['email'] ?? '');
            $gab->setCellValue([4, $r], $person['nip'] ?? '');
            $gab->setCellValue([5, $r], $person['sip'] ?? '');
            $gab->setCellValue([6, $r], $person['finger'] ?? '');
            $gab->setCellValue([7, $r], $person['gender'] ?? 'PRIA');
            $gab->setCellValue([8, $r], $person['level'] ?? 'CSO');
            $gab->setCellValue([9, $r], $person['layanan']);
            $gab->setCellValue([10, $r], $person['tl'] ?? 0);

            for ($d = 1; $d <= 31; $d++) {
                $val = $person['days'][$d] ?? ($d % 7 === 0 ? 'L' : 'A');
                $gab->setCellValue([10 + $d, $r], $val);
            }
            $r++;
        }

        // Footer ringkasan bawah Excel yang wajib diabaikan parser
        $r += 2;
        $gab->setCellValue([1, $r], 'TOTAL SHIFTING AGENT');
        $gab->setCellValue([1, $r + 1], 'L');
        $gab->setCellValue([11, $r + 1], 10);
        $gab->setCellValue([1, $r + 3], 'TARGET FSS');
        $gab->setCellValue([1, $r + 4], 'SHIFT');
        $gab->setCellValue([2, $r + 4], 'Monday');
        $gab->setCellValue([9, $r + 4], 'Saturday');
        $gab->setCellValue([1, $r + 6], 'TOLERANSI');
        $gab->setCellValue([1, $r + 7], 'NO');
        $gab->setCellValue([2, $r + 7], 'NAMA');
        $gab->setCellValue([1, $r + 8], 1);

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_gabungan_' . uniqid() . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $tmpPath;
    }

    public function test_dc_can_preview_and_import_combined_final_schedule_and_agent_sees_weekly_team_matrix(): void
    {
        Storage::fake('public');
        Carbon::setTestNow(Carbon::create(2026, 12, 13, 14, 20, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Officer', 'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL']);
        $dc->assignRole('DC');

        $danang = User::factory()->create([
            'name'    => 'DANANG SETYADI',
            'email'   => 'danang.setyadi@ts.internal',
            'jabatan' => 'CSO INBOUND',
        ]);
        $danang->assignRole('Agent');

        $ichatAgent = User::factory()->create([
            'name'    => 'Nadia Putri',
            'email'   => 'nadia.putri@ts.internal',
            'jabatan' => 'CSO DIGILIVE CHAT - MY ICON+',
        ]);
        $ichatAgent->assignRole('Agent');

        $tmpXlsx = $this->buildSampleCombinedFinalScheduleXlsx([
            [
                'nama'    => 'DANANG SETYADI',
                'sip'     => 'danang.setyadi',
                'finger'  => '1028',
                'layanan' => 'CSO INBOUND',
                'tl'      => 'JAMALI',
                'days'    => [7 => 'I', 8 => 'I', 9 => 'P', 10 => 'L', 11 => 'I', 12 => 'I', 13 => 'I', 15 => 'CUTI'],
            ],
            [
                'nama'    => 'AJENG DIAN SEPTIYANA',
                'sip'     => 'ajeng.septiyana',
                'finger'  => '1276',
                'gender'  => 'WANITA',
                'layanan' => 'CSO INBOUND',
                'tl'      => 'HERU SANTOSO',
                'days'    => [7 => 'X', 8 => 'A', 9 => 'F', 10 => 'L', 11 => 'X', 12 => 'B', 13 => 'F'],
            ],
            [
                'nama'    => 'ENDAH TRI UTAMI',
                'sip'     => 'endah.utami',
                'gender'  => 'WANITA',
                'layanan' => 'CSO BACK OFFICE',
                'tl'      => 'ANGGI SUHARTINI',
                'days'    => [1 => 'l', 7 => 'X', 8 => 'X'], // lowercase 'l' harus dinormalisasi ke 'L'
            ],
            [
                'nama'    => 'ADELLA DINDA SAVIRA',
                'sip'     => 'adella.savira',
                'gender'  => 'WANITA',
                'layanan' => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
                'tl'      => 'SUPRAPTO',
                'days'    => [7 => 'D', 8 => 'L', 9 => 'A'],
            ],
            [
                'nama'    => 'DEDY SUSANTO',
                'sip'     => 'dedy.susanto',
                'layanan' => 'SECURITY',
                'tl'      => 'AJI PURNOMO',
                'days'    => [7 => 'G', 8 => 'P', 9 => 'L'],
            ],
        ]);

        try {
            // Verifikasi native ZIP+XML & Pure-PHP PKZIP reader (tanpa PhpSpreadsheet maupun php-zip) memprioritaskan sheet GABUNGAN
            $importSvc = app(\App\Services\FinalScheduleImportService::class);
            $nativeSheets = $importSvc->readXlsxSheetsNative($tmpXlsx);
            $purePhpSheets = $importSvc->readXlsxSheetsNative($tmpXlsx, true);
            $this->assertCount(1, $nativeSheets);
            $this->assertEquals('GABUNGAN', $nativeSheets[0]['name']);
            $this->assertGreaterThanOrEqual(7, count($nativeSheets[0]['rows']));
            $this->assertEquals($nativeSheets, $purePhpSheets);

            $uploadFile = new UploadedFile($tmpXlsx, 'JADWAL ALL LAYANAN DESEMBER 2026 REVISI SECURITY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            // 1. Agent dilarang preview / upload jadwal final
            $this->actingAs($danang, 'sanctum')->post('/api/cuti/final-schedules/preview', [
                'file' => $uploadFile,
            ], ['Accept' => 'application/json'])->assertStatus(403);

            // 2. DC melakukan Preview & Deteksi otomatis file gabungan
            $previewRes = $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules/preview', [
                'file' => $uploadFile,
            ], ['Accept' => 'application/json']);

            $previewRes->assertStatus(200)
                ->assertJsonPath('is_spreadsheet', true)
                ->assertJsonPath('detected_year', 2026)
                ->assertJsonPath('detected_month', 12)
                ->assertJsonPath('is_combined', true)
                ->assertJsonPath('detected_layanan', 'ALL LAYANAN')
                ->assertJsonPath('source_sheet', 'GABUNGAN')
                ->assertJsonPath('nakers_count', 5)
                ->assertJsonPath('layanans_count', 4)
                ->assertJsonPath('entries_count', 155)
                ->assertJsonPath('default_week_index', 2);

            // 3. DC Upload & Import file gabungan (meski form dikirim jan 2027 dengan auto_detect_period=1 -> otomatis terkoreksi ke Des 2026)
            $uploadFile2 = new UploadedFile($tmpXlsx, 'JADWAL ALL LAYANAN DESEMBER 2026 REVISI SECURITY.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $storeRes = $this->actingAs($dc, 'sanctum')->post('/api/cuti/final-schedules', [
                'file'               => $uploadFile2,
                'tahun'              => 2027,
                'bulan'              => 1,
                'auto_detect_period' => 1,
            ], ['Accept' => 'application/json']);

            $storeRes->assertStatus(201)
                ->assertJsonPath('data.tahun', 2026)
                ->assertJsonPath('data.bulan', 12)
                ->assertJsonPath('data.layanan', 'ALL LAYANAN')
                ->assertJsonPath('data.source_sheet', 'GABUNGAN')
                ->assertJsonPath('data.imported_nakers_count', 5)
                ->assertJsonPath('data.imported_entries_count', 155);

            $scheduleId = $storeRes->json('data.id');
            $this->assertEquals(5, CutiFinalScheduleEntry::where('final_schedule_id', $scheduleId)->count());

            // Pastikan lowercase 'l' dinormalisasi ke 'L'
            $endahEntry = CutiFinalScheduleEntry::where('nama', 'ENDAH TRI UTAMI')->firstOrFail();
            $this->assertEquals('L', $endahEntry->days['1'] ?? $endahEntry->days[1]);

            // 4. Agent DANANG SETYADI melihat Matriks Tim -> hanya tampil semua naker pada layanan CSO INBOUND + struktur mingguan
            // Meski mencoba kirim ?layanan=SECURITY, tetap terkunci ke CSO INBOUND!
            $agentRes = $this->actingAs($danang, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?month=1&year=2027&auto=1&layanan=SECURITY')
                ->assertStatus(200)
                ->assertJsonPath('has_schedule', true)
                ->assertJsonPath('month', 12)
                ->assertJsonPath('year', 2026)
                ->assertJsonPath('is_layanan_locked', true)
                ->assertJsonPath('user_layanan', 'CSO INBOUND')
                ->assertJsonPath('default_week_index', 2)
                ->assertJsonCount(5, 'weeks')
                ->assertJsonCount(2, 'nakers');

            $nakers = $agentRes->json('nakers');
            $names = collect($nakers)->pluck('nama')->all();
            $this->assertEqualsCanonicalizing(['AJENG DIAN SEPTIYANA', 'DANANG SETYADI'], $names);
            $danangRow = collect($nakers)->firstWhere('nama', 'DANANG SETYADI');
            $this->assertTrue($danangRow['is_me']);
            $this->assertEquals('I', $danangRow['days']['7'] ?? $danangRow['days'][7]);
            $this->assertEquals('L', $danangRow['days']['10'] ?? $danangRow['days'][10]);

            // 5. Agent dari layanan 'CSO DIGILIVE CHAT - MY ICON+' (alias nama DB) tetap cocok ke 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)'
            $ichatRes = $this->actingAs($ichatAgent, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?month=12&year=2026')
                ->assertStatus(200)
                ->assertJsonPath('has_schedule', true)
                ->assertJsonPath('user_layanan', 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)')
                ->assertJsonCount(1, 'nakers');
            $this->assertEquals('ADELLA DINDA SAVIRA', $ichatRes->json('nakers.0.nama'));

            // 6. DC dapat melihat seluruh layanan (5 naker) dan filter per layanan
            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?month=12&year=2026')
                ->assertStatus(200)
                ->assertJsonPath('is_layanan_locked', false)
                ->assertJsonCount(5, 'nakers');

            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/final-schedules/matrix?month=12&year=2026&layanan=SECURITY')
                ->assertStatus(200)
                ->assertJsonCount(1, 'nakers');

            // 7. Menghapus Jadwal Final ikut menghapus seluruh entri terimpor (cascade)
            $this->actingAs($dc, 'sanctum')->deleteJson("/api/cuti/final-schedules/{$scheduleId}")->assertStatus(200);
            $this->assertEquals(0, CutiFinalScheduleEntry::count());
        } finally {
            @unlink($tmpXlsx);
        }
    }

    public function test_dc_can_configure_daily_cuti_quota_limits_and_block_after_max_per_layanan(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Pengatur Kuota', 'jabatan' => 'DC']);
        $dc->assignRole('DC');

        // 1. Agent non-DC dilarang mengubah setting batas harian
        $agentChecker = User::factory()->create([
            'name'      => 'Agent Inbound 6',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agentChecker->assignRole('Agent');

        $this->actingAs($agentChecker, 'sanctum')->postJson('/api/cuti/settings', [
            'daily_quota_mode'      => 'FIXED',
            'daily_quota_fixed_max' => 5,
        ])->assertStatus(403);

        // 2. DC atur batas tetap maksimal 5 orang/hari/layanan + aturan khusus CSO OUTBOUND = 2
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'daily_quota_mode'       => 'FIXED',
            'daily_quota_fixed_max'  => 5,
            'daily_quota_by_layanan' => [
                'cso outbound' => 2,
            ],
        ])->assertStatus(200)
          ->assertJsonPath('rules.daily_quota_mode', 'FIXED')
          ->assertJsonPath('rules.daily_quota_fixed_max', 5)
          ->assertJsonPath('rules.daily_quota_by_layanan.CSO OUTBOUND', 2);

        $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/settings')
            ->assertStatus(200)
            ->assertJsonPath('rules.daily_quota_mode', 'FIXED')
            ->assertJsonPath('rules.daily_quota_fixed_max', 5);

        // 3. 5 orang di CSO INBOUND mengajukan CUTI_TAHUNAN tanggal 2027-01-05 -> seluruhnya berhasil (201)
        for ($i = 1; $i <= 5; $i++) {
            $u = User::factory()->create([
                'name'      => "Agent Inbound {$i}",
                'jabatan'   => 'CSO INBOUND',
                'join_date' => '2024-01-01',
            ]);
            $u->assignRole('Agent');

            $this->actingAs($u, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => "Agent Inbound {$i}",
                'request_type'    => 'CUTI_TAHUNAN',
                'start_date'      => '2027-01-05',
                'end_date'        => '2027-01-05',
                'dates_requested' => ['2027-01-05'],
                'total_days'      => 1,
                'alasan'          => "Cuti tanggal 5 ke-{$i}",
            ])->assertStatus(201);
        }

        // 4. Agent ke-6 di CSO INBOUND melihat tgl 2027-01-05 sudah 5/5 (is_full: true) dan otomatis ditolak (422)
        $this->actingAs($agentChecker, 'sanctum')
            ->getJson('/api/cuti/daily-quota?year=2027&month=1')
            ->assertStatus(200)
            ->assertJsonPath('mode', 'FIXED')
            ->assertJsonPath('is_unlimited', false)
            ->assertJsonPath('max_daily_cuti', 5)
            ->assertJsonPath('dates.2027-01-05.used', 5)
            ->assertJsonPath('dates.2027-01-05.max', 5)
            ->assertJsonPath('dates.2027-01-05.remaining', 0)
            ->assertJsonPath('dates.2027-01-05.is_full', true)
            ->assertJsonPath('dates.2027-01-06.used', 0)
            ->assertJsonPath('dates.2027-01-06.is_full', false);

        $this->actingAs($agentChecker, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Inbound 6',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-05',
            'dates_requested' => ['2027-01-05'],
            'total_days'      => 1,
            'alasan'          => 'Cuti tanggal 5 ke-6',
        ])->assertStatus(422)
          ->assertJsonPath('full_dates.0', '2027-01-05');

        // Agent ke-6 masih bisa mengajukan REQ_OFF di tanggal 5 atau CUTI_TAHUNAN di tanggal 6
        $this->actingAs($agentChecker, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Inbound 6',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-06',
            'end_date'        => '2027-01-06',
            'dates_requested' => ['2027-01-06'],
            'total_days'      => 1,
            'alasan'          => 'Pindah ke tanggal 6',
        ])->assertStatus(201);

        // 5. Uji override layanan CSO OUTBOUND = maks 2 orang/hari
        for ($j = 1; $j <= 2; $j++) {
            $outUser = User::factory()->create([
                'name'      => "Agent Outbound {$j}",
                'jabatan'   => 'CSO OUTBOUND',
                'join_date' => '2024-01-01',
            ]);
            $outUser->assignRole('Agent');

            $this->actingAs($outUser, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => "Agent Outbound {$j}",
                'request_type'    => 'CUTI_TAHUNAN',
                'start_date'      => '2027-01-05',
                'end_date'        => '2027-01-05',
                'dates_requested' => ['2027-01-05'],
                'total_days'      => 1,
                'alasan'          => "Cuti outbound {$j}",
            ])->assertStatus(201);
        }

        $outUser3 = User::factory()->create([
            'name'      => 'Agent Outbound 3',
            'jabatan'   => 'CSO OUTBOUND',
            'join_date' => '2024-01-01',
        ]);
        $outUser3->assignRole('Agent');

        $this->actingAs($outUser3, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Outbound 3',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-05',
            'dates_requested' => ['2027-01-05'],
            'total_days'      => 1,
            'alasan'          => 'Cuti outbound ke-3 terblokir',
        ])->assertStatus(422)
          ->assertJsonPath('daily_quota.max_daily_cuti', 2);

        // 6. Uji mode UNLIMITED (tanpa batas harian) + hapus override layanan
        $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/settings', [
            'daily_quota_mode'       => 'UNLIMITED',
            'daily_quota_by_layanan' => [],
        ])->assertStatus(200)
          ->assertJsonPath('rules.daily_quota_mode', 'UNLIMITED');

        $this->actingAs($outUser3, 'sanctum')
            ->getJson('/api/cuti/daily-quota?year=2027&month=1')
            ->assertStatus(200)
            ->assertJsonPath('is_unlimited', true)
            ->assertJsonPath('max_daily_cuti', null)
            ->assertJsonPath('dates.2027-01-05.is_full', false);

        $this->actingAs($outUser3, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Outbound 3',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-05',
            'dates_requested' => ['2027-01-05'],
            'total_days'      => 1,
            'alasan'          => 'Bisa cuti saat tanpa batas',
        ])->assertStatus(201);
    }

    public function test_submission_enforces_two_dates_for_req_off_cuti_ctsk_caps_and_unique_types(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $agent = User::factory()->create([
            'name'      => 'Agent Batas Tanggal',
            'jabatan'   => 'CSO INBOUND',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        // 1. REQ_OFF & CUTI_TAHUNAN > 2 tanggal dalam satu pengajuan ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Batas Tanggal',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-05',
            'end_date'        => '2027-01-07',
            'dates_requested' => ['2027-01-05', '2027-01-06', '2027-01-07'],
            'total_days'      => 3,
            'alasan'          => 'Minta 3 hari REQ OFF',
        ])->assertStatus(422);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Batas Tanggal',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-10',
            'end_date'        => '2027-01-12',
            'dates_requested' => ['2027-01-10', '2027-01-11', '2027-01-12'],
            'total_days'      => 3,
            'alasan'          => 'Minta 3 hari CUTI',
        ])->assertStatus(422);

        // 2. Duplikasi jenis permohonan pada items batch (misal dua REQ_OFF) ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'   => 'Agent Batas Tanggal',
            'alasan' => 'Test duplikat jenis',
            'items'  => [
                [
                    'request_type'    => 'REQ_OFF',
                    'start_date'      => '2027-01-05',
                    'end_date'        => '2027-01-05',
                    'dates_requested' => ['2027-01-05'],
                    'total_days'      => 1,
                ],
                [
                    'request_type'    => 'REQ_OFF',
                    'start_date'      => '2027-01-08',
                    'end_date'        => '2027-01-08',
                    'dates_requested' => ['2027-01-08'],
                    'total_days'      => 1,
                ],
            ],
        ])->assertStatus(422);

        // 3. CTSK_MENIKAH > 5 hari ditolak 422, tepat 5 hari berhasil 201
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Batas Tanggal',
            'request_type' => 'CTSK_MENIKAH',
            'start_date'   => '2027-02-01',
            'end_date'     => '2027-02-06',
            'total_days'   => 6,
            'alasan'       => 'Menikah 6 hari',
        ])->assertStatus(422);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Batas Tanggal',
            'request_type' => 'CTSK_MENIKAH',
            'start_date'   => '2027-02-01',
            'end_date'     => '2027-02-05',
            'total_days'   => 5,
            'alasan'       => 'Menikah 5 hari',
        ])->assertStatus(201);

        // 4. CTSK_MELAHIRKAN > 90 hari ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'         => 'Agent Batas Tanggal',
            'request_type' => 'CTSK_MELAHIRKAN',
            'start_date'   => '2027-03-01',
            'end_date'     => '2027-05-30',
            'total_days'   => 91,
            'alasan'       => 'Melahirkan 91 hari',
        ])->assertStatus(422);

        // 5. Mengajukan 2 tanggal REQ_OFF berhasil, lalu pengajuan ke-3 REQ_OFF pada periode yang sama ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Batas Tanggal',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-10',
            'end_date'        => '2027-01-20',
            'dates_requested' => ['2027-01-10', '2027-01-20'],
            'total_days'      => 2,
            'alasan'          => '2 tanggal REQ OFF',
        ])->assertStatus(201);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Batas Tanggal',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-25',
            'end_date'        => '2027-01-25',
            'dates_requested' => ['2027-01-25'],
            'total_days'      => 1,
            'alasan'          => 'Mencoba tanggal ke-3 REQ OFF di bulan sama',
        ])->assertStatus(422);
    }

    public function test_labul_upload_and_manual_attendance_gates_cuti_tahunan(): void
    {
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Labul', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        $agentA = User::factory()->create(['name' => 'Agent Kurang Hadir', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-01-01']);
        $agentA->assignRole('Agent');

        $agentB = User::factory()->create(['name' => 'Agent Kurang Tepat', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-01-01']);
        $agentB->assignRole('Agent');

        $agentC = User::factory()->create(['name' => 'Agent Sempurna', 'jabatan' => 'CSO INBOUND', 'join_date' => '2024-01-01']);
        $agentC->assignRole('Agent');

        // Agent tidak berhak mengakses endpoint upload labul DC; DC bisa membaca index & template CSV
        $this->actingAs($agentA, 'sanctum')->getJson('/api/cuti/labul')->assertStatus(403);
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/labul?tahun=2026')
            ->assertStatus(200)
            ->assertJsonStructure(['latest_labul', 'labuls', 'tahun', 'nakers']);
        $this->actingAs($dc, 'sanctum')
            ->get('/api/cuti/labul/template?tahun=2026')
            ->assertStatus(200);

        // Siapkan file CSV Labul Desember 2026
        $csvContent = implode("\n", [
            'NO,NAMA,LAYANAN,KEHADIRAN (%),KETEPATAN HADIR (%),KETERLAMBATAN (MENIT),CATATAN',
            '1,Agent Kurang Hadir,CSO INBOUND,95,100,0,Izin sakit 1 hari',
            '2,Agent Kurang Tepat,CSO INBOUND,100,98,15,Telat masuk 15 menit',
            '3,Agent Sempurna,CSO INBOUND,100,100,0,Disiplin penuh',
        ]);
        $csvFile = UploadedFile::fake()->createWithContent('LABUL_DES_2026.csv', $csvContent);

        // 1. Preview Labul CSV oleh DC
        $this->actingAs($dc, 'sanctum')
            ->post('/api/cuti/labul/preview', ['file' => $csvFile])
            ->assertStatus(200)
            ->assertJsonPath('detected', true)
            ->assertJsonPath('preview.nakers_count', 3)
            ->assertJsonPath('preview.below_hundred', 2);

        // 2. Store Labul CSV periode Desember 2026 oleh DC
        $csvUpload = UploadedFile::fake()->createWithContent('LABUL_DES_2026.csv', $csvContent);
        $storeRes = $this->actingAs($dc, 'sanctum')
            ->post('/api/cuti/labul', [
                'file'  => $csvUpload,
                'tahun' => 2026,
                'bulan' => 12,
                'title' => 'Labul Des 2026',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.imported_nakers_count', 3)
            ->assertJsonPath('data.below_hundred_count', 2);

        $csvLabulId = $storeRes->json('data.id');
        $this->actingAs($dc, 'sanctum')
            ->getJson("/api/cuti/labul/{$csvLabulId}")
            ->assertStatus(200)
            ->assertJsonPath('labul.imported_nakers_count', 3)
            ->assertJsonCount(3, 'entries');

        // 3. Cek rekap tahun 2027 membawa status eligible_cuti_attendance=false, eligible_cuti_tahunan=true, namun eligible_req_off=false + reference_labul
        $this->actingAs($agentA, 'sanctum')
            ->getJson('/api/cuti/rekap?tahun=2027')
            ->assertStatus(200)
            ->assertJsonPath('latest_labul.tahun', 2026)
            ->assertJsonPath('latest_labul.bulan', 12)
            ->assertJsonPath('reference_labul.tahun', 2026)
            ->assertJsonPath('reference_labul.bulan', 12)
            ->assertJsonPath('reference_labul.label', 'Desember 2026')
            ->assertJsonPath('my_kuota.labul_has_entry', true)
            ->assertJsonPath('my_kuota.labul_period_label', 'Desember 2026')
            ->assertJsonPath('my_kuota.eligible_cuti_attendance', false)
            ->assertJsonPath('my_kuota.eligible_cuti_tahunan', true)
            ->assertJsonPath('my_kuota.eligible_req_off', false);

        $rekapRes = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/rekap?tahun=2027&per_page=50')
            ->assertStatus(200);

        $rows = collect($rekapRes->json('data'))->keyBy('nama');
        $this->assertFalse($rows['Agent Kurang Hadir']['eligible_cuti_attendance']);
        $this->assertTrue($rows['Agent Kurang Hadir']['eligible_cuti_tahunan']);
        $this->assertFalse($rows['Agent Kurang Hadir']['eligible_req_off']);

        $this->assertFalse($rows['Agent Kurang Tepat']['eligible_cuti_attendance']);
        $this->assertTrue($rows['Agent Kurang Tepat']['eligible_cuti_tahunan']);
        $this->assertFalse($rows['Agent Kurang Tepat']['eligible_req_off']);

        $this->assertTrue($rows['Agent Sempurna']['eligible_cuti_attendance']);
        $this->assertTrue($rows['Agent Sempurna']['eligible_cuti_tahunan']);
        $this->assertTrue($rows['Agent Sempurna']['eligible_req_off']);

        // 4. Pengajuan REQ_OFF oleh Agent A & Agent B ditolak 422, tapi CUTI_TAHUNAN tetap diizinkan 201
        $this->actingAs($agentA, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Kurang Hadir',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-12',
            'end_date'        => '2027-01-12',
            'dates_requested' => ['2027-01-12'],
            'total_days'      => 1,
            'alasan'          => 'Coba REQ OFF saat kehadiran 95%',
        ])->assertStatus(422);

        $this->actingAs($agentB, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Kurang Tepat',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-13',
            'end_date'        => '2027-01-13',
            'dates_requested' => ['2027-01-13'],
            'total_days'      => 1,
            'alasan'          => 'Coba REQ OFF saat ketepatan 98%',
        ])->assertStatus(422);

        $this->actingAs($agentA, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Kurang Hadir',
            'request_type'    => 'CUTI_TAHUNAN',
            'start_date'      => '2027-01-14',
            'end_date'        => '2027-01-14',
            'dates_requested' => ['2027-01-14'],
            'total_days'      => 1,
            'alasan'          => 'Ambil Cuti Tahunan meski kehadiran 95%',
        ])->assertStatus(201);

        $this->actingAs($agentC, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Sempurna',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-15',
            'end_date'        => '2027-01-15',
            'dates_requested' => ['2027-01-15'],
            'total_days'      => 1,
            'alasan'          => 'Ambil REQ OFF dengan kehadiran 100%',
        ])->assertStatus(201);

        // 5. DC koreksi manual ke 100% / 100% membuka kembali akses REQ_OFF
        $manualRes = $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/labul/manual', [
                'tahun'   => 2026,
                'bulan'   => 12,
                'entries' => [
                    [
                        'nama'                => 'Agent Kurang Hadir',
                        'user_id'             => $agentA->id,
                        'layanan'             => 'CSO INBOUND',
                        'kehadiran_pct'       => 100,
                        'ketepatan_hadir_pct' => 100,
                        'total_late_minutes'  => 0,
                    ],
                    [
                        'nama'                => 'Agent Kurang Tepat',
                        'user_id'             => $agentB->id,
                        'layanan'             => 'CSO INBOUND',
                        'kehadiran_pct'       => 100,
                        'ketepatan_hadir_pct' => 100,
                        'total_late_minutes'  => 0,
                    ],
                ],
            ])
            ->assertStatus(200);

        $manualLabulId = $manualRes->json('data.id');

        $this->actingAs($agentA, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Kurang Hadir',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-16',
            'end_date'        => '2027-01-16',
            'dates_requested' => ['2027-01-16'],
            'total_days'      => 1,
            'alasan'          => 'Ambil REQ OFF setelah koreksi DC 100%',
        ])->assertStatus(201);

        // 6. Hapus arsip manual Labul merekalkulasi dari arsip CSV sebelumnya (Agent B kembali terblokir REQ_OFF)
        $this->actingAs($dc, 'sanctum')
            ->deleteJson("/api/cuti/labul/{$manualLabulId}")
            ->assertStatus(200);

        $this->actingAs($agentB, 'sanctum')->postJson('/api/cuti/requests', [
            'nama'            => 'Agent Kurang Tepat',
            'request_type'    => 'REQ_OFF',
            'start_date'      => '2027-01-18',
            'end_date'        => '2027-01-18',
            'dates_requested' => ['2027-01-18'],
            'total_days'      => 1,
            'alasan'          => 'Coba REQ OFF lagi setelah arsip manual dihapus',
        ])->assertStatus(422);
    }

    public function test_labul_multi_sheet_xlsx_preview_research_and_file_download(): void
    {
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Semarang', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        // User memakai email SIP & alias nama berbeda untuk menguji matching FAUZI PRASETYO & ERY SUTRIANTO
        $fauzi = User::factory()->create([
            'name' => 'FAUZI',
            'email' => 'fauzi.prasetyo@sip.co.id',
            'jabatan' => 'MYICON+ (ICHAT)',
            'join_date' => '2024-01-01',
        ]);
        $fauzi->assignRole('Agent');

        $ery = User::factory()->create([
            'name' => 'ERY',
            'email' => 'ery_sys@sip.co.id',
            'jabatan' => 'CSO DIGILIVE CHAT - MY ICON+',
            'join_date' => '2024-01-01',
        ]);
        $ery->assignRole('Agent');

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();

        // Sheet 1: LABUL ICONNET
        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('LABUL ICONNET');
        $s1->setCellValue('A1', 'LAPORAN BULANAN KEHADIRAN TENAGA KERJA');
        $s1->setCellValue('A2', 'NOVEMBER 2026 SITE SEMARANG');
        $s1->mergeCells('A1:S1');
        $s1->mergeCells('A2:S2');

        $headers = [
            'A3' => 'NO',
            'B3' => 'NAMA PEGAWAI',
            'C3' => 'NAMA ONLINE SYSCCA',
            'D3' => 'LAYANAN/JABATAN',
            'E3' => '1',
            'F3' => 'TOTAL HARI KERJA',
            'G3' => 'SAKIT',
            'H3' => 'IZIN',
            'I3' => 'CUTI',
            'J3' => 'CTSK',
            'K3' => 'CTD',
            'L3' => 'TELAT',
            'M3' => 'TOTAL KETEPATAN HADIR',
            'N3' => '%TASE KEHADIRAN (Tanpa Cuti)',
            'O3' => '%TASE KEHADIRAN (Dengan Cuti)',
            'P3' => '%TASE KETEPATAN HADIR',
            'Q3' => 'KET. TELAT',
            'R3' => 'KET. SAKIT & CTD',
        ];
        foreach ($headers as $cell => $val) {
            $s1->setCellValue($cell, $val);
        }
        $s1->setCellValue('E4', '1');

        // Fauzi: Tanpa Cuti 100%, Dengan Cuti 90.91%, Ketepatan 100% -> HARUS eligible CUTI_TAHUNAN
        $s1->fromArray([1, 'Fauzi Prasetyo', 'FAUZI_SYS', 'MYICON+ (ICHAT)', 'CT', 22, 0, 0, 2, 0, 0, 0, 20, 1, 0.9091, 1, '-', 'Cuti 2 hari'], null, 'A5');
        $s1->getStyle('N5')->getNumberFormat()->setFormatCode('0.00%');
        $s1->getStyle('O5')->getNumberFormat()->setFormatCode('0.00%');
        $s1->getStyle('P5')->getNumberFormat()->setFormatCode('0.00%');

        // Ery: Tanpa Cuti 95.45% (Sakit 1), Ketepatan 100% -> HARUS blocked CUTI_TAHUNAN
        $s1->fromArray([2, 'Ery Sutrianto', 'ERY_SYS', 'CSO DIGILIVE CHAT - MY ICON+', 'SK', 22, 1, 0, 0, 0, 0, 0, 21, 0.9545, 0.9545, 1, '-', 'Sakit 1 hari'], null, 'A6');
        $s1->getStyle('N6')->getNumberFormat()->setFormatCode('0.00%');
        $s1->getStyle('O6')->getNumberFormat()->setFormatCode('0.00%');
        $s1->getStyle('P6')->getNumberFormat()->setFormatCode('0.00%');

        // Baris TOTAL formula
        $s1->setCellValue('B7', 'TOTAL');
        $s1->setCellValue('F7', '=SUM(F5:F6)');
        $s1->setCellValue('N7', '=AVERAGE(N5:N6)');
        $s1->setCellValue('O7', '=AVERAGE(O5:O6)');
        $s1->setCellValue('P7', '=AVERAGE(P5:P6)');

        // Sheet 2: KEHADIRAN
        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('KEHADIRAN');
        $s2->fromArray(['BULAN', 'TOTAL HARI KERJA', 'SAKIT', 'CUTI', '%TASE KEHADIRAN (Tanpa Cuti)'], null, 'A1');
        $s2->fromArray(['NOVEMBER', 44, 1, 2, 0.9773], null, 'A2');

        // Sheet 3: SDM NOVEMBER
        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('SDM NOVEMBER');
        $s3->fromArray(['NO', 'JOBTITLE', 'NOVEMBER'], null, 'A1');
        $s3->fromArray([1, 'MYICON+ (ICHAT)', 1], null, 'A2');
        $s3->fromArray([2, 'CSO DIGILIVE CHAT - MY ICON+', 1], null, 'A3');
        $s3->setCellValue('B4', 'TOTAL');
        $s3->setCellValue('C4', '=SUM(C2:C3)');

        // Sheet 4: TURN OVER NEW (sertakan circular self-reference '=C3' seperti F17 di file asli)
        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('TURN OVER NEW');
        $s4->fromArray(['BULAN', 'AWAL', 'AKHIR', 'EVENT', 'NAMA'], null, 'A1');
        $s4->fromArray(['NOVEMBER', 2, 2, 'RESIGN', 'CONTOH NAKER'], null, 'A2');
        $s4->setCellValue('C3', '=C3');

        $tmpXlsx = tempnam(sys_get_temp_dir(), 'labul_multi_') . '.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($tmpXlsx);

        try {
            $uploadPreview = new UploadedFile(
                $tmpXlsx,
                'LABUL_ICONNET_NOVEMBER_2026_SITE_SEMARANG.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $previewRes = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/labul/preview', ['file' => $uploadPreview])
                ->assertStatus(200)
                ->assertJsonPath('detected', true)
                ->assertJsonPath('preview.detected_tahun', 2026)
                ->assertJsonPath('preview.detected_bulan', 11)
                ->assertJsonPath('preview.detected_site', 'SEMARANG')
                ->assertJsonPath('preview.nakers_count', 2)
                ->assertJsonPath('preview.full_hundred', 1)
                ->assertJsonPath('preview.below_hundred', 1)
                ->assertJsonCount(4, 'preview.sheets');

            $sheetsPreview = collect($previewRes->json('preview.sheets'))->keyBy('name');
            $this->assertTrue($sheetsPreview->has('LABUL ICONNET'));
            $this->assertTrue($sheetsPreview->has('KEHADIRAN'));
            $this->assertTrue($sheetsPreview->has('SDM NOVEMBER'));
            $this->assertTrue($sheetsPreview->has('TURN OVER NEW'));

            // Copy temp file lagi untuk endpoint store (karena Laravel memindahkan file saat upload)
            $tmpStoreXlsx = tempnam(sys_get_temp_dir(), 'labul_store_') . '.xlsx';
            copy($tmpXlsx, $tmpStoreXlsx);
            $uploadStore = new UploadedFile(
                $tmpStoreXlsx,
                'LABUL_ICONNET_NOVEMBER_2026_SITE_SEMARANG.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $storeRes = $this->actingAs($dc, 'sanctum')
                ->post('/api/cuti/labul', [
                    'file'               => $uploadStore,
                    'tahun'              => 2026,
                    'bulan'              => 12,
                    'auto_detect_period' => 1,
                ])
                ->assertStatus(201)
                ->assertJsonPath('data.tahun', 2026)
                ->assertJsonPath('data.bulan', 11)
                ->assertJsonPath('data.site', 'SEMARANG')
                ->assertJsonPath('data.imported_nakers_count', 2)
                ->assertJsonPath('data.below_hundred_count', 1);

            $labulId = $storeRes->json('data.id');

            // Endpoint detail /show harus mengembalikan sheets per-sheet + research_summary + detail entries
            $showRes = $this->actingAs($dc, 'sanctum')
                ->getJson("/api/cuti/labul/{$labulId}")
                ->assertStatus(200)
                ->assertJsonCount(4, 'sheets')
                ->assertJsonCount(2, 'entries')
                ->assertJsonPath('research_summary.naker_stats.eligible_cuti_count', 1)
                ->assertJsonPath('research_summary.naker_stats.blocked_cuti_count', 1);

            $this->assertNotEmpty($showRes->json('research_summary.circular_formulas'));

            $entries = collect($showRes->json('entries'))->keyBy('nama');
            $this->assertTrue($entries->has('FAUZI'));
            $this->assertEquals(100.0, (float) $entries['FAUZI']['kehadiran_pct']);
            $this->assertEquals(90.91, (float) $entries['FAUZI']['kehadiran_dengan_cuti_pct']);
            $this->assertEquals(100.0, (float) $entries['FAUZI']['ketepatan_hadir_pct']);

            $this->assertTrue($entries->has('ERY'));
            $this->assertEquals(95.45, (float) $entries['ERY']['kehadiran_pct']);

            $this->assertSame(
                $fauzi->id,
                \App\Models\CutiLabulEntry::where('labul_id', $labulId)->where('nama', 'FAUZI')->value('user_id')
            );
            $this->assertSame(
                $ery->id,
                \App\Models\CutiLabulEntry::where('labul_id', $labulId)->where('nama', 'ERY')->value('user_id')
            );

            // Riwayat log upload & endpoint download file asli berhasil 200 dengan binary identik tanpa mengubah format
            $this->actingAs($dc, 'sanctum')
                ->getJson('/api/cuti/labul?tahun=2026')
                ->assertStatus(200)
                ->assertJsonPath('labuls.0.id', $labulId)
                ->assertJsonPath('labuls.0.has_file', true)
                ->assertJsonPath('labuls.0.original_filename', 'LABUL_ICONNET_NOVEMBER_2026_SITE_SEMARANG.xlsx');

            $labulFileRes = $this->actingAs($dc, 'sanctum')
                ->get("/api/cuti/labul/{$labulId}/file")
                ->assertStatus(200);
            $this->assertStringContainsString(
                'attachment; filename="LABUL_ICONNET_NOVEMBER_2026_SITE_SEMARANG.xlsx"',
                (string)$labulFileRes->headers->get('Content-Disposition')
            );
            $this->assertSame(hash_file('sha256', $tmpXlsx), hash_file('sha256', $labulFileRes->getFile()->getPathname()));

            // Fauzi (Tanpa Cuti 100% meski Dengan Cuti 90.91%) bisa mengajukan REQ_OFF; Ery (95.45%) terblokir REQ_OFF tapi tetap boleh CUTI_TAHUNAN
            $fauziReqRes = $this->actingAs($fauzi, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => 'FAUZI',
                'request_type'    => 'REQ_OFF',
                'start_date'      => '2027-01-15',
                'end_date'        => '2027-01-15',
                'dates_requested' => ['2027-01-15'],
                'total_days'      => 1,
                'alasan'          => 'Tanpa cuti 100% dan ketepatan 100%',
            ]);
            $this->assertSame(201, $fauziReqRes->status(), (string) $fauziReqRes->getContent());

            $this->actingAs($ery, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => 'ERY',
                'request_type'    => 'REQ_OFF',
                'start_date'      => '2027-01-16',
                'end_date'        => '2027-01-16',
                'dates_requested' => ['2027-01-16'],
                'total_days'      => 1,
                'alasan'          => 'Harus ditolak REQ OFF karena Tanpa Cuti 95.45%',
            ])->assertStatus(422);

            $this->actingAs($ery, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => 'ERY',
                'request_type'    => 'CUTI_TAHUNAN',
                'start_date'      => '2027-01-16',
                'end_date'        => '2027-01-16',
                'dates_requested' => ['2027-01-16'],
                'total_days'      => 1,
                'alasan'          => 'Cuti tahunan tetap boleh saat Tanpa Cuti 95.45%',
            ])->assertStatus(201);

            // Rekap target Jan 2027 harus menandai acuan Labul November 2026
            $this->actingAs($fauzi, 'sanctum')
                ->getJson('/api/cuti/rekap?tahun=2027')
                ->assertStatus(200)
                ->assertJsonPath('reference_labul.tahun', 2026)
                ->assertJsonPath('reference_labul.bulan', 11)
                ->assertJsonPath('reference_labul.label', 'November 2026')
                ->assertJsonPath('my_kuota.labul_period_label', 'November 2026')
                ->assertJsonPath('my_kuota.kehadiran_pct', 100);

            // Jika ada Labul periode masa depan (Feb 2027 >= target Jan 2027), rekap & submit Jan 2027 tetap mengacu pada Nov 2026
            $this->actingAs($dc, 'sanctum')
                ->postJson('/api/cuti/labul/manual', [
                    'tahun'   => 2027,
                    'bulan'   => 2,
                    'entries' => [
                        [
                            'nama'                => 'FAUZI',
                            'user_id'             => $fauzi->id,
                            'layanan'             => 'MYICON+ (ICHAT)',
                            'kehadiran_pct'       => 90,
                            'ketepatan_hadir_pct' => 100,
                            'total_late_minutes'  => 0,
                        ],
                        [
                            'nama'                => 'ERY',
                            'user_id'             => $ery->id,
                            'layanan'             => 'CSO DIGILIVE CHAT - MY ICON+',
                            'kehadiran_pct'       => 100,
                            'ketepatan_hadir_pct' => 100,
                            'total_late_minutes'  => 0,
                        ],
                    ],
                ])
                ->assertStatus(200);

            $this->actingAs($ery, 'sanctum')
                ->getJson('/api/cuti/rekap?tahun=2027')
                ->assertStatus(200)
                ->assertJsonPath('latest_labul.tahun', 2027)
                ->assertJsonPath('latest_labul.bulan', 2)
                ->assertJsonPath('reference_labul.tahun', 2026)
                ->assertJsonPath('reference_labul.bulan', 11)
                ->assertJsonPath('reference_labul.label', 'November 2026')
                ->assertJsonPath('my_kuota.labul_period_label', 'November 2026')
                ->assertJsonPath('my_kuota.kehadiran_pct', 95.45)
                ->assertJsonPath('my_kuota.eligible_cuti_attendance', false);

            $this->actingAs($ery, 'sanctum')->postJson('/api/cuti/requests', [
                'nama'            => 'ERY',
                'request_type'    => 'REQ_OFF',
                'start_date'      => '2027-01-18',
                'end_date'        => '2027-01-18',
                'dates_requested' => ['2027-01-18'],
                'total_days'      => 1,
                'alasan'          => 'Masih terblokir REQ OFF oleh Labul Nov 2026 meski Feb 2027 sudah 100%',
            ])->assertStatus(422);

            // Reader pure-PHP native (tanpa PhpSpreadsheet) harus mengekstrak merges, percent_cols, formulas & circular formulas secara setara
            $labulSvc = app(\App\Services\LabulImportService::class);
            $nativeParsed = $labulSvc->readLabulWorkbook($tmpXlsx, 'xlsx', true);
            $this->assertCount(4, $nativeParsed['sheets']);
            $this->assertNotEmpty($nativeParsed['circular_formulas']);
            $nativeMain = collect($nativeParsed['sheets'])->keyBy('name')['LABUL ICONNET'];
            $this->assertNotEmpty($nativeMain['merges']);
            $this->assertSame([13, 14, 15], $nativeMain['percent_cols']);
            $this->assertSame(4, (int)$nativeMain['formula_count']);
            $this->assertIsFloat($nativeMain['rows'][5][13]);

            // Self-healing: jika DB memiliki sheets_data lama tanpa metadata (merges/percent_cols/formula_count kosong), endpoint /show memulihkannya otomatis
            $labulRecord = \App\Models\CutiLabul::findOrFail($labulId);
            $staleSheets = array_map(function ($sh) {
                $sh['merges'] = [];
                $sh['percent_cols'] = [];
                $sh['percent_rows'] = [];
                $sh['formula_count'] = 0;
                $sh['formulas'] = [];
                return $sh;
            }, $labulRecord->sheets_data);
            $labulRecord->sheets_data = $staleSheets;
            $labulRecord->save();

            $healedShow = $this->actingAs($dc, 'sanctum')
                ->getJson("/api/cuti/labul/{$labulId}")
                ->assertStatus(200);
            $healedMain = collect($healedShow->json('sheets'))->keyBy('name')['LABUL ICONNET'];
            $this->assertNotEmpty($healedMain['merges']);
            $this->assertSame([13, 14, 15], $healedMain['percent_cols']);
            $this->assertSame(4, (int)$healedMain['formula_count']);
        } finally {
            @unlink($tmpXlsx);
            if (isset($tmpStoreXlsx) && is_file($tmpStoreXlsx)) {
                @unlink($tmpStoreXlsx);
            }
        }
    }

    public function test_agent_submits_current_month_ctd_and_dc_approves_updates_quota_and_final_schedule(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Approver CTD', 'jabatan' => 'DC']);
        $dc->assignRole('DC');

        $agent = User::factory()->create([
            'name'      => 'Agent Mengajukan CTD',
            'jabatan'   => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'join_date' => '2024-01-01',
        ]);
        $agent->assignRole('Agent');

        $otherAgent = User::factory()->create([
            'name'      => 'Agent Rekan Lain',
            'jabatan'   => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'join_date' => '2024-01-01',
        ]);
        $otherAgent->assignRole('Agent');

        $schedule = CutiFinalSchedule::create([
            'tahun'                  => 2026,
            'bulan'                  => 12,
            'layanan'                => 'ALL LAYANAN',
            'source_sheet'           => 'GABUNGAN',
            'title'                  => 'Jadwal Final Desember 2026',
            'file_path'              => 'cuti_final_schedules/agent_ctd.xlsx',
            'original_filename'      => 'jadwal_des_2026.xlsx',
            'mime_type'              => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'file_size'              => 1024,
            'uploaded_by'            => $dc->id,
            'imported_nakers_count'  => 1,
            'imported_entries_count' => 1,
        ]);

        $entry = CutiFinalScheduleEntry::create([
            'final_schedule_id' => $schedule->id,
            'tahun'             => 2026,
            'bulan'             => 12,
            'user_id'           => $agent->id,
            'row_order'         => 1,
            'nama'              => 'Agent Mengajukan CTD',
            'norm_nama'         => 'agent mengajukan ctd',
            'username_sip'      => 'agent.ctd',
            'layanan'           => 'CSO DIGILIVE CHAT - MYICON+ (ICHAT)',
            'norm_layanan'      => 'cso digilive chat - myicon+ (ichat)',
            'days'              => ['15' => 'P', '16' => 'A'],
            'shift_summary'     => ['P' => 1, 'A' => 1],
            'total_hari_kerja'  => 2,
            'total_hari'        => 2,
        ]);

        // 1. Agent tidak boleh mengajukan CTD untuk agent lain (403)
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'Agent Rekan Lain',
            'tanggal' => '2026-12-15',
            'alasan'  => 'Coba input untuk orang lain',
        ])->assertStatus(403);

        // 2. Agent hanya bisa mengajukan CTD di bulan berjalan (Desember 2026) -> luar bulan ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'tanggal' => '2027-01-05',
            'alasan'  => 'Coba CTD bulan depan',
        ])->assertStatus(422);

        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'tanggal' => '2026-11-20',
            'alasan'  => 'Coba CTD bulan lalu',
        ])->assertStatus(422);

        // 3. Agent ajukan CTD di hari-H bulan berjalan (meski tgl 15 di luar window tgl 5-10) -> PENDING
        $subRes = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'tanggal' => '2026-12-15',
            'alasan'  => 'Demam tinggi hari-H duty',
        ])->assertStatus(201)
          ->assertJsonPath('pending_approval', true)
          ->assertJsonPath('data.status', 'PENDING');

        $ctdReqId = $subRes->json('data.id');

        // Pengajuan CTD ganda di tanggal yang sama saat masih PENDING ditolak 422
        $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'tanggal' => '2026-12-15',
            'alasan'  => 'Double submit',
        ])->assertStatus(422);

        // Selama masih PENDING, kuota belum terpotong dan Jadwal Bulanan belum berubah
        $kuota = CutiKuota::where('nama', 'Agent Mengajukan CTD')->where('tahun', 2026)->firstOrFail();
        $this->assertEquals(0, $kuota->cuti_diambil);
        $this->assertEquals(12, $kuota->sisa_cuti);
        $this->assertEquals(0, $kuota->total_ctd);
        $entry->refresh();
        $this->assertEquals('P', $entry->days['15'] ?? $entry->days[15]);

        // Daftar validasi CTD DC menampilkan counter pending
        $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/requests?request_type=CTD&status=PENDING')
            ->assertStatus(200)
            ->assertJsonPath('ctd_pending_count', 1)
            ->assertJsonPath('counts.pending', 1);

        // 4. Agent ajukan CTD lain tgl 16 Des -> DC Tolak (REJECT) -> kuota tetap utuh & Jadwal Bulanan tetap 'A'
        $subReject = $this->actingAs($agent, 'sanctum')->postJson('/api/cuti/ctd', [
            'tanggal' => '2026-12-16',
            'alasan'  => 'Keperluan mendadak tgl 16',
        ])->assertStatus(201);

        $this->actingAs($dc, 'sanctum')
            ->postJson('/api/cuti/requests/' . $subReject->json('data.id') . '/approve', [
                'action'       => 'REJECT',
                'switch_notes' => 'Agent tetap masuk setelah koordinasi',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'REJECTED');

        $kuota->refresh();
        $this->assertEquals(12, $kuota->sisa_cuti);
        $entry->refresh();
        $this->assertEquals('A', $entry->days['16'] ?? $entry->days[16]);

        // 5. DC Setujui (ACC) pengajuan CTD tgl 15 Des -> kuota berkurang 1 & Jadwal Bulanan berubah menjadi CTD
        $this->actingAs($dc, 'sanctum')
            ->postJson("/api/cuti/requests/{$ctdReqId}/approve", [
                'action' => 'APPROVE_SESUAI',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'APPROVED_SESUAI')
            ->assertJsonPath('final_schedule_updated', true);

        $kuota->refresh();
        $this->assertEquals(1, $kuota->cuti_diambil);
        $this->assertEquals(11, $kuota->sisa_cuti);
        $this->assertEquals(1, $kuota->total_ctd);

        $entry->refresh();
        $this->assertEquals('CTD', $entry->days['15'] ?? $entry->days[15]);

        // Jadwal Matriks & Request tetap tidak memuat CTD
        $matrix = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/schedule-matrix?month=12&year=2026&only_requested=true')
            ->assertStatus(200);
        $this->assertEquals(0, $matrix->json('summary.total_ctd'));

        // 6. Pembatalan CTD mengembalikan kuota & memulihkan shift semula ('P') pada Jadwal Bulanan
        $this->actingAs($dc, 'sanctum')
            ->postJson("/api/cuti/requests/{$ctdReqId}/cancel")
            ->assertStatus(200);

        $kuota->refresh();
        $this->assertEquals(0, $kuota->cuti_diambil);
        $this->assertEquals(12, $kuota->sisa_cuti);
        $this->assertEquals(0, $kuota->total_ctd);
        $entry->refresh();
        $this->assertEquals('P', $entry->days['15'] ?? $entry->days[15]);
    }

    public function test_dc_can_submit_personal_ctd_and_view_in_mine_history(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 22, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create([
            'name'      => 'DEWI INDAH LESTARI',
            'jabatan'   => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
            'join_date' => '2024-01-01',
        ]);
        $dc->assignRole('DC');

        // DC mengajukan CTD untuk dirinya sendiri sebagai naker
        $res = $this->actingAs($dc, 'sanctum')->postJson('/api/cuti/ctd', [
            'nama'    => 'DEWI INDAH LESTARI',
            'layanan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
            'tanggal' => '2026-12-22',
            'alasan'  => 'Sakit mendadak DC',
        ]);
        $res->assertStatus(201);

        $kuota = CutiKuota::where('user_id', $dc->id)->where('tahun', 2026)->firstOrFail();
        $this->assertEquals(1, $kuota->cuti_diambil);
        $this->assertEquals(11, $kuota->sisa_cuti);
        $this->assertEquals(1, $kuota->total_ctd);

        // Endpoint Riwayat Pengajuan CTD Saya (mine=1) mengembalikan pengajuan CTD milik DC tersebut
        $mineRes = $this->actingAs($dc, 'sanctum')
            ->getJson('/api/cuti/requests?request_type=CTD&mine=1&per_page=30')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama', 'DEWI INDAH LESTARI');

        $ctdId = $mineRes->json('data.0.id');

        // DC dapat membatalkan CTD pribadinya dan kuota kembali 12
        $this->actingAs($dc, 'sanctum')
            ->postJson("/api/cuti/requests/{$ctdId}/cancel")
            ->assertStatus(200);

        $kuota->refresh();
        $this->assertEquals(0, $kuota->cuti_diambil);
        $this->assertEquals(12, $kuota->sisa_cuti);
    }
}
