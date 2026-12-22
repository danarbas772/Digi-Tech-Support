<?php

namespace Tests\Feature;

use App\Models\CutiKuota;
use App\Models\CutiRequest;
use App\Models\User;
use App\Services\ImageCompressionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CutiEvidenceCompressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        foreach (['Admin', 'SPV', 'DC', 'TS', 'Agent'] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'sanctum']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createRawPngUploadedFile(string $filename, int $width = 2400, int $height = 1600): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 248, 250, 252);
        imagefilledrectangle($img, 0, 0, $width, $height, $bg);

        $blue = imagecolorallocate($img, 30, 64, 175);
        $dark = imagecolorallocate($img, 15, 23, 42);
        imagefilledrectangle($img, 80, 80, $width - 80, 220, $blue);
        for ($i = 0; $i < 24; $i++) {
            $y = 280 + ($i * 45);
            imagerectangle($img, 100, $y, $width - 100, $y + 20, $dark);
        }

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('tiny_png_', true) . '.png';
        // Save at zlib level 0 (uncompressed) to simulate heavy screenshot/scan PNG before TinyIMG compression
        imagepng($img, $tmpPath, 0);
        imagedestroy($img);

        return new UploadedFile($tmpPath, $filename, 'image/png', null, true);
    }

    private function createRawJpegUploadedFile(string $filename, int $width = 2400, int $height = 1600): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, $width, $height, $bg);

        for ($i = 0; $i < 120; $i++) {
            $col = imagecolorallocate($img, ($i * 19) % 255, ($i * 47) % 255, ($i * 83) % 255);
            imagefilledrectangle($img, ($i * 17) % $width, ($i * 13) % $height, (($i * 17) % $width) + 120, (($i * 13) % $height) + 80, $col);
        }

        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('tiny_jpg_', true) . '.jpg';
        imagejpeg($img, $tmpPath, 100);
        imagedestroy($img);

        return new UploadedFile($tmpPath, $filename, 'image/jpeg', null, true);
    }

    private function createFakePdfUploadedFile(string $filename): UploadedFile
    {
        $pdfContent = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\nxref\n0 3\n0000000000 65535 f \ntrailer << /Size 3 /Root 1 0 R >>\nstartxref\n109\n%%EOF\n";
        return UploadedFile::fake()->createWithContent($filename, $pdfContent);
    }

    public function test_gd_tinyimg_compresses_oversized_png_and_jpeg_while_keeping_legible_dimensions(): void
    {
        config(['services.tinify.key' => null]);
        $service = app(ImageCompressionService::class);

        $pngUpload = $this->createRawPngUploadedFile('surat-cuti.png', 2400, 1600);
        $pngRes = $service->storeEvidence($pngUpload, 'cuti-evidence/2027/01');

        $this->assertSame('gd_tinyimg', $pngRes['engine']);
        $this->assertSame('image/png', $pngRes['mime_type']);
        $this->assertLessThan($pngRes['original_size'], $pngRes['size']);
        Storage::disk('public')->assertExists($pngRes['path']);

        $pngInfo = getimagesizefromstring(Storage::disk('public')->get($pngRes['path']));
        $this->assertNotFalse($pngInfo);
        $this->assertSame(1800, $pngInfo[0]);
        $this->assertSame(1200, $pngInfo[1]);

        $jpgUpload = $this->createRawJpegUploadedFile('foto-surat-lahir.jpg', 2400, 1600);
        $jpgRes = $service->storeEvidence($jpgUpload, 'cuti-evidence/2027/01');

        $this->assertSame('gd_tinyimg', $jpgRes['engine']);
        $this->assertSame('image/jpeg', $jpgRes['mime_type']);
        $this->assertLessThan($jpgRes['original_size'], $jpgRes['size']);
        Storage::disk('public')->assertExists($jpgRes['path']);

        $jpgInfo = getimagesizefromstring(Storage::disk('public')->get($jpgRes['path']));
        $this->assertNotFalse($jpgInfo);
        $this->assertSame(1800, $jpgInfo[0]);
        $this->assertSame(1200, $jpgInfo[1]);
    }

    public function test_tinify_api_compresses_when_key_configured(): void
    {
        $service = app(ImageCompressionService::class);

        config(['services.tinify.key' => 'fake-tinify-key']);
        $jpgUpload1 = $this->createRawJpegUploadedFile('buku-nikah.jpg', 1200, 800);
        $tinyStubBytes = 'MINI_TINY_IMG_BYTES';

        Http::fake([
            'https://api.tinify.com/shrink' => Http::response([
                'output' => [
                    'url'  => 'https://api.tinify.com/output/compressed-123',
                    'type' => 'image/jpeg',
                ],
            ], 201),
            'https://api.tinify.com/output/compressed-123' => Http::response($tinyStubBytes, 200),
        ]);

        $tinifyRes = $service->storeEvidence($jpgUpload1, 'cuti-evidence/2027/01');
        $this->assertSame('tinify', $tinifyRes['engine']);
        $this->assertSame(strlen($tinyStubBytes), $tinifyRes['size']);
        Storage::disk('public')->assertExists($tinifyRes['path']);
    }

    public function test_tinify_api_falls_back_to_gd_tinyimg_on_failure(): void
    {
        $service = app(ImageCompressionService::class);
        config(['services.tinify.key' => 'fake-tinify-key']);

        Http::fake([
            'https://api.tinify.com/*' => Http::response(['error' => 'Limit reached'], 429),
        ]);
        $jpgUpload2 = $this->createRawJpegUploadedFile('fallback-test.jpg', 2400, 1600);
        $fallbackRes = $service->storeEvidence($jpgUpload2, 'cuti-evidence/2027/01');

        $this->assertSame('gd_tinyimg', $fallbackRes['engine']);
        $this->assertLessThan($fallbackRes['original_size'], $fallbackRes['size']);
        $info = getimagesizefromstring(Storage::disk('public')->get($fallbackRes['path']));
        $this->assertNotFalse($info);
        $this->assertSame(1800, $info[0]);
    }

    public function test_requests_with_image_and_pdf_evidence_are_stored_monitored_and_secured(): void
    {
        config(['services.tinify.key' => null]);
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 0, 0, 'Asia/Jakarta'));

        $dc = User::factory()->create(['name' => 'DC Dewi', 'jabatan' => 'DESK CONTROL']);
        $dc->assignRole('DC');

        $agentA = User::factory()->create(['name' => 'Budi Agent', 'jabatan' => 'CSO INBOUND']);
        $agentA->assignRole('Agent');

        $agentB = User::factory()->create(['name' => 'Siti Agent', 'jabatan' => 'CSO INBOUND']);
        $agentB->assignRole('Agent');

        foreach ([$agentA, $agentB] as $ag) {
            foreach ([2026, 2027] as $yr) {
                CutiKuota::create([
                    'user_id'             => $ag->id,
                    'nama'                => $ag->name,
                    'layanan'             => $ag->jabatan,
                    'tahun'               => $yr,
                    'hak_cuti'            => 12,
                    'cuti_diambil'        => 0,
                    'sisa_cuti'           => 12,
                    'kehadiran_pct'       => 100,
                    'ketepatan_hadir_pct' => 100,
                ]);
            }
        }

        // Agent A mengajukan Cuti Tahunan (PNG) + CTSK Menikah (PDF) sekaligus via multipart/form-data
        $pngEvidence = $this->createRawPngUploadedFile('bukti-cuti-budi.png', 2200, 1400);
        $pdfEvidence = $this->createFakePdfUploadedFile('buku-nikah-budi.pdf');

        $resA = $this->actingAs($agentA, 'sanctum')->post('/api/cuti/requests', [
            'nama'    => $agentA->name,
            'layanan' => $agentA->jabatan,
            'alasan'  => 'Cuti tahunan dan menikah',
            'items'   => [
                [
                    'request_type'    => 'CUTI_TAHUNAN',
                    'start_date'      => '2027-01-12',
                    'end_date'        => '2027-01-12',
                    'dates_requested' => ['2027-01-12'],
                    'total_days'      => 1,
                    'evidence'        => $pngEvidence,
                ],
                [
                    'request_type'    => 'CTSK_MENIKAH',
                    'start_date'      => '2027-01-20',
                    'end_date'        => '2027-01-22',
                    'dates_requested' => ['2027-01-20', '2027-01-21', '2027-01-22'],
                    'total_days'      => 3,
                    'evidence'        => $pdfEvidence,
                ],
            ],
        ]);
        $resA->assertStatus(201);

        // Agent B mengajukan CTSK Melahirkan (JPEG)
        $jpgEvidence = $this->createRawJpegUploadedFile('surat-lahir-siti.jpg', 2400, 1600);
        $resB = $this->actingAs($agentB, 'sanctum')->post('/api/cuti/requests', [
            'nama'    => $agentB->name,
            'layanan' => $agentB->jabatan,
            'alasan'  => 'CTSK Melahirkan',
            'items'   => [
                [
                    'request_type'    => 'CTSK_MELAHIRKAN',
                    'start_date'      => '2027-01-05',
                    'end_date'        => '2027-02-05',
                    'dates_requested' => ['2027-01-05', '2027-01-06'],
                    'total_days'      => 2,
                    'evidence'        => $jpgEvidence,
                ],
            ],
        ]);
        $resB->assertStatus(201);

        // Agent A mengajukan CTD (opsional PDF evidence)
        $ctdPdf = $this->createFakePdfUploadedFile('surat-dokter-budi.pdf');
        $resCtd = $this->actingAs($agentA, 'sanctum')->post('/api/cuti/ctd', [
            'nama'     => $agentA->name,
            'layanan'  => $agentA->jabatan,
            'tanggal'  => '2026-12-10',
            'alasan'   => 'Demam tinggi',
            'evidence' => $ctdPdf,
        ]);
        $resCtd->assertStatus(201);

        $cutiReq = CutiRequest::where('user_id', $agentA->id)->where('request_type', 'CUTI_TAHUNAN')->firstOrFail();
        $nikahReq = CutiRequest::where('user_id', $agentA->id)->where('request_type', 'CTSK_MENIKAH')->firstOrFail();
        $ctdReq = CutiRequest::where('user_id', $agentA->id)->where('request_type', 'CTD')->firstOrFail();

        $this->assertTrue($cutiReq->has_evidence);
        $this->assertSame('image', $cutiReq->evidence_kind);
        $this->assertSame('gd_tinyimg', $cutiReq->evidence_compression_engine);
        $this->assertGreaterThan(0, $cutiReq->evidence_savings_pct);
        Storage::disk('public')->assertExists($cutiReq->evidence_path);

        $this->assertTrue($nikahReq->has_evidence);
        $this->assertSame('pdf', $nikahReq->evidence_kind);
        $this->assertSame('pdf_raw', $nikahReq->evidence_compression_engine);
        Storage::disk('public')->assertExists($nikahReq->evidence_path);

        $this->assertTrue($ctdReq->has_evidence);
        $this->assertSame('pdf', $ctdReq->evidence_kind);

        // DC memonitor pengajuan & evidence pada Rekap Bulanan (?tahun=2027&bulan=1&has_evidence=1)
        $monAll = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/requests?tahun=2027&bulan=1&has_evidence=1');
        $monAll->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('counts.with_evidence', 3)
            ->assertJsonPath('counts.pending', 3);

        // Filter khusus CTSK
        $monCtsk = $this->actingAs($dc, 'sanctum')->getJson('/api/cuti/requests?tahun=2027&request_type=CTSK');
        $monCtsk->assertOk()->assertJsonPath('total', 2);

        // Hak akses endpoint viewer evidence:
        // Pemilik (Agent A) boleh lihat (via header maupun signed token param)
        $this->actingAs($agentA, 'sanctum')
            ->get("/api/cuti/requests/{$cutiReq->id}/evidence?inline=1")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $tokenStr = $agentA->createToken('test')->plainTextToken;
        $this->get("/api/cuti/requests/{$nikahReq->id}/evidence?token=" . urlencode($tokenStr) . '&inline=1')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Agent B tidak boleh mengakses evidence milik Agent A
        $this->actingAs($agentB, 'sanctum')
            ->getJson("/api/cuti/requests/{$cutiReq->id}/evidence")
            ->assertStatus(403);

        // DC berhak melihat seluruh evidence
        $this->actingAs($dc, 'sanctum')
            ->get("/api/cuti/requests/{$nikahReq->id}/evidence?download=1")
            ->assertOk();
    }

    public function test_invalid_evidence_file_extension_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 0, 0, 'Asia/Jakarta'));

        $agent = User::factory()->create(['name' => 'Test Agent', 'jabatan' => 'CSO INBOUND']);
        $agent->assignRole('Agent');

        CutiKuota::create([
            'user_id'             => $agent->id,
            'nama'                => $agent->name,
            'layanan'             => $agent->jabatan,
            'tahun'               => 2027,
            'hak_cuti'            => 12,
            'cuti_diambil'        => 0,
            'sisa_cuti'           => 12,
            'kehadiran_pct'       => 100,
            'ketepatan_hadir_pct' => 100,
        ]);

        $badFile = UploadedFile::fake()->create('malware.exe', 100, 'application/octet-stream');

        $res = $this->actingAs($agent, 'sanctum')
            ->withHeaders(['Accept' => 'application/json'])
            ->post('/api/cuti/requests', [
            'nama'    => $agent->name,
            'layanan' => $agent->jabatan,
            'alasan'  => 'Test invalid file',
            'items'   => [
                [
                    'request_type'    => 'CUTI_TAHUNAN',
                    'start_date'      => '2027-01-12',
                    'end_date'        => '2027-01-12',
                    'dates_requested' => ['2027-01-12'],
                    'total_days'      => 1,
                    'evidence'        => $badFile,
                ],
            ],
        ]);

        $res->assertStatus(422);
    }
}
