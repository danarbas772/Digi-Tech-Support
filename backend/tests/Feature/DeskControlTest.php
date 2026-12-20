<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\UserController;
use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DeskControlTest extends TestCase
{
    use RefreshDatabase;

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
    }

    public function test_dc_role_can_access_dc_overview(): void
    {
        $dcUser = User::factory()->create([
            'name' => 'DC Operator Test',
            'email' => 'dc.operator@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $dcUser->assignRole('DC');

        $response = $this->actingAs($dcUser, 'sanctum')->getJson('/api/dc/overview');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'summary' => [
                    'total_naker',
                    'total_dc',
                    'total_ts',
                    'total_agent',
                    'active_incidents_count',
                    'affected_agents_count',
                    'server_time',
                ],
                'dc_roster',
                'layanan_breakdown',
                'active_incidents',
                'affected_agents',
            ]);
    }

    public function test_import_agents_assigns_dc_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $payload = [
            'users' => [
                [
                    'name' => 'Testing Desk Control Naker',
                    'email' => 'test.dc@ts.internal',
                    'gender' => 'PRIA',
                    'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
                    'role' => 'DC',
                    'password' => '12345',
                ]
            ]
        ];

        $response = $this->actingAs($admin, 'sanctum')->postJson('/api/users/import', $payload);

        $response->assertStatus(200);

        $created = User::where('email', 'test.dc@ts.internal')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('DC'));

        $this->assertDatabaseHas('cuti_kuotas', [
            'user_id'  => $created->id,
            'nama'     => 'Testing Desk Control Naker',
            'hak_cuti' => 12,
            'sisa_cuti'=> 12,
        ]);
    }

    public function test_creating_naker_users_provisions_12_day_cuti_kuota(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Panel']);
        $admin->assignRole('Admin');

        foreach (['DC', 'TS', 'Agent'] as $role) {
            $email = strtolower($role) . '.naker@ts.internal';
            $res = $this->actingAs($admin, 'sanctum')->postJson('/api/users', [
                'name'     => "Naker {$role} Test",
                'email'    => $email,
                'role'     => $role,
                'jabatan'  => $role === 'DC' ? 'NON CSO - DESK CONTROL' : 'CSO INBOUND',
                'gender'   => 'PRIA',
                'password' => 'secret123',
            ]);
            $res->assertStatus(201);

            $user = User::where('email', $email)->first();
            $this->assertNotNull($user);
            $this->assertDatabaseHas('cuti_kuotas', [
                'user_id'      => $user->id,
                'nama'         => "Naker {$role} Test",
                'hak_cuti'     => 12,
                'cuti_diambil' => 0,
                'sisa_cuti'    => 12,
            ]);
        }
    }

    public function test_preview_import_parses_xlsx_natively_and_csv_without_account_column(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Importer']);
        $admin->assignRole('Admin');

        // 1. Buat arsip .xlsx minimal multi-sheet (DATA CA + Sheet Utama)
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'naker_test_') . '.xlsx';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmpXlsx, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="DATA CA" sheetId="1" r:id="rId1"/>
    <sheet name="PLOTTING" sheetId="2" r:id="rId2"/>
  </sheets>
</workbook>');
        $strings = [
            'NAMA', 'SIP', 'Dewi Sri Septiani', 'dewi.kurniawati',
            'JK', 'LAYANAN', 'TMT', 'FINGER', 'TEAM LEADER',
            'WANITA', 'NON CSO - TECHNICAL SUPPORT', '9912', 'AGUNG FAUZI BACHTIAR',
        ];
        $siXml = implode('', array_map(fn($s) => '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>', $strings));
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">' . $siXml . '</sst>');
        // Sheet 1: DATA CA (NAMA -> SIP)
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
  <row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>
  <row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>3</v></c></row>
</sheetData></worksheet>');
        // Sheet 2: PLOTTING (NAMA, JK, LAYANAN, TMT=45292 (2024-01-01), FINGER, TEAM LEADER)
        $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
  <row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>4</v></c><c r="C1" t="s"><v>5</v></c><c r="D1" t="s"><v>6</v></c><c r="E1" t="s"><v>7</v></c><c r="F1" t="s"><v>8</v></c></row>
  <row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>9</v></c><c r="C2" t="s"><v>10</v></c><c r="D2"><v>45292</v></c><c r="E2" t="s"><v>11</v></c><c r="F2" t="s"><v>12</v></c></row>
</sheetData></worksheet>');
        $zip->close();

        try {
            // Verifikasi langsung native parser ZIP+XML (tanpa PhpSpreadsheet)
            $ctrl = app(UserController::class);
            $refMethod = new \ReflectionMethod($ctrl, 'readXlsxSheetsNative');
            $refMethod->setAccessible(true);
            $nativeSheets = $refMethod->invoke($ctrl, $tmpXlsx);
            $this->assertCount(2, $nativeSheets);
            $this->assertEquals('dewi.kurniawati', $nativeSheets[0][1][1]);
            $this->assertEquals('45292', $nativeSheets[1][1][3]);

            // Upload melalui endpoint /api/users/import/preview
            $xlsxUpload = new UploadedFile($tmpXlsx, 'template-naker.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $res = $this->actingAs($admin, 'sanctum')->post('/api/users/import/preview', ['file' => $xlsxUpload], ['Accept' => 'application/json']);
            $res->assertStatus(200)
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.name', 'Dewi Sri Septiani')
                ->assertJsonPath('data.0.email', 'dewi.kurniawati@ts.internal')
                ->assertJsonPath('data.0.role', 'TS')
                ->assertJsonPath('data.0.join_date', '2024-01-01')
                ->assertJsonPath('data.0.finger_id', '9912')
                ->assertJsonPath('data.0.team_leader', 'AGUNG FAUZI BACHTIAR');
        } finally {
            @unlink($tmpXlsx);
        }

        // 2. CSV fallback tanpa kolom SIP/ACCOUNT harus tetap membaca TMT, FINGER, TEAM LEADER
        $csvBody = "NAMA,JK,LAYANAN,TMT,FINGER,TEAM LEADER\r\n"
            . "Rina Wijaya,WANITA,CSO INBOUND,2023-05-15,7788,TL BETA\r\n";
        $csvUpload = UploadedFile::fake()->createWithContent('naker.csv', $csvBody);

        $csvRes = $this->actingAs($admin, 'sanctum')->post('/api/users/import/preview', ['file' => $csvUpload], ['Accept' => 'application/json']);
        $csvRes->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.name', 'Rina Wijaya')
            ->assertJsonPath('data.0.email', 'rina.wijaya@ts.internal')
            ->assertJsonPath('data.0.role', 'Agent')
            ->assertJsonPath('data.0.join_date', '2023-05-15')
            ->assertJsonPath('data.0.finger_id', '7788')
            ->assertJsonPath('data.0.team_leader', 'TL BETA');
    }

    public function test_users_without_layanan_are_excluded_from_naker_counts_and_kuotas(): void
    {
        $adminSupport = User::factory()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'jabatan' => null]);
        $adminSupport->assignRole('Admin');

        $tsSupport = User::factory()->create(['name' => 'Technical Support', 'email' => 'ts@example.com', 'jabatan' => null]);
        $tsSupport->assignRole('TS');

        $agentDummy = User::factory()->create(['name' => 'Agent Dummy', 'email' => 'agent@ts.internal', 'jabatan' => '']);
        $agentDummy->assignRole('Agent');

        // Membuat user support baru tanpa layanan via POST /api/users tidak boleh membuat baris CutiKuota
        $createSupportRes = $this->actingAs($adminSupport, 'sanctum')->postJson('/api/users', [
            'name'     => 'Support NOC',
            'email'    => 'support.noc@ts.internal',
            'role'     => 'TS',
            'jabatan'  => null,
            'password' => 'secret123',
        ]);
        $createSupportRes->assertStatus(201);
        $createdSupport = User::where('email', 'support.noc@ts.internal')->firstOrFail();
        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $createdSupport->id]);

        // Membuat 2 Naker Site asli dengan layanan
        $realDc = User::factory()->create([
            'name'    => 'IMAM SYAFII',
            'email'   => 'imam.syafii@ts.internal',
            'jabatan' => 'NON CSO - MIDDLE MANAGEMENT DESK CONTROL',
        ]);
        $realDc->assignRole('DC');

        $realAgent = User::factory()->create([
            'name'    => 'RIJAL AMIRUDIN',
            'email'   => 'rijal.amirudin@ts.internal',
            'jabatan' => 'CSO DIGILIVE CHAT - MY ICON+',
        ]);
        $realAgent->assignRole('Agent');

        // Panggil dailyQuota sebagai akun support tanpa layanan -> tidak boleh memicu kuota palsu
        $this->actingAs($adminSupport, 'sanctum')->getJson('/api/cuti/daily-quota')->assertStatus(200);
        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $adminSupport->id]);
        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $tsSupport->id]);
        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $agentDummy->id]);

        // DeskControl overview hanya menghitung 2 naker operasional, bukan 6 total akun
        $overviewRes = $this->actingAs($realDc, 'sanctum')->getJson('/api/dc/overview');
        $overviewRes->assertStatus(200)
            ->assertJsonPath('summary.total_naker', 2)
            ->assertJsonPath('summary.total_support_accounts', 4)
            ->assertJsonPath('summary.total_dc', 1)
            ->assertJsonPath('summary.total_agent', 1)
            ->assertJsonPath('summary.total_ts', 0);

        $layananNames = collect($overviewRes->json('layanan_breakdown'))->pluck('name')->all();
        $this->assertNotContains('Tanpa Layanan', $layananNames);

        // Rekap cuti & DC dashboard hanya menghitung 2 naker operasional site
        $rekapRes = $this->actingAs($realDc, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200)->assertJsonPath('summary.total_naker', 2);

        $dcDashRes = $this->actingAs($realDc, 'sanctum')->getJson('/api/cuti/dc-dashboard');
        $dcDashRes->assertStatus(200)
            ->assertJsonPath('summary.all.total_naker', 2)
            ->assertJsonPath('pie_stats.total_naker', 2);

        $settingsRes = $this->actingAs($realDc, 'sanctum')->getJson('/api/cuti/settings');
        $settingsRes->assertStatus(200)->assertJsonPath('summary.total_naker', 2);

        // PUT /api/users/{user}: mengubah Support NOC menjadi Naker Site -> masuk kuota & hitungan (3)
        $this->actingAs($adminSupport, 'sanctum')->putJson("/api/users/{$createdSupport->id}", [
            'name'    => 'Support NOC',
            'email'   => 'support.noc@ts.internal',
            'role'    => 'TS',
            'jabatan' => 'NON CSO - TECHNICAL SUPPORT',
        ])->assertStatus(200);

        $this->assertDatabaseHas('cuti_kuotas', [
            'user_id' => $createdSupport->id,
            'layanan' => 'NON CSO - TECHNICAL SUPPORT',
        ]);
        $this->actingAs($realDc, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_naker', 3);

        // Mengosongkan kembali layanan -> otomatis kembali jadi akun support dan kuota kosong dihapus
        $this->actingAs($adminSupport, 'sanctum')->putJson("/api/users/{$createdSupport->id}", [
            'name'    => 'Support NOC',
            'email'   => 'support.noc@ts.internal',
            'role'    => 'TS',
            'jabatan' => '',
        ])->assertStatus(200);

        $this->assertDatabaseMissing('cuti_kuotas', ['user_id' => $createdSupport->id]);
        $this->actingAs($realDc, 'sanctum')->getJson('/api/cuti/rekap')
            ->assertStatus(200)
            ->assertJsonPath('summary.total_naker', 2);
    }

    public function test_management_layanans_automatically_assign_spv_role(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Panel']);
        $admin->assignRole('Admin');

        $csvBody = "NAMA,JK,LAYANAN\r\n"
            . "ERYA SARI DEWI,WANITA,NON CSO - HEAD OF SITE\r\n"
            . "AHMAD ZAENAL ARIFIN,PRIA,NON CSO - KOORDINATOR OPERASIONAL\r\n"
            . "FANNY ALDIAN PUTRA,PRIA,NON CSO - KOORDINATOR QUALITY ASSURANCE\r\n"
            . "ADELLA SUVY FAHRIYATUL,WANITA,NON CSO - MIDDLE MANAGEMENT QUALITY ASSURANCE\r\n"
            . "AGUNG FAUZI BACHTIAR,PRIA,NON CSO - MIDDLE MANAGEMENT TEAM LEADER\r\n"
            . "ADMIN SITE TESTER,PRIA,NON CSO - ADMIN SITE\r\n"
            . "PRAMULAYAN TESTER,PRIA,PRAMULAYAN\r\n"
            . "SECURITY TESTER,PRIA,SECURITY\r\n"
            . "CSO AGENT TESTER,PRIA,CSO INBOUND\r\n"
            . "DESK CONTROL TESTER,PRIA,NON CSO - MIDDLE MANAGEMENT DESK CONTROL\r\n";

        $csvUpload = UploadedFile::fake()->createWithContent('management_roles.csv', $csvBody);

        $previewRes = $this->actingAs($admin, 'sanctum')->post('/api/users/import/preview', ['file' => $csvUpload], ['Accept' => 'application/json']);
        $previewRes->assertStatus(200)
            ->assertJsonPath('total', 10)
            ->assertJsonPath('spv_count', 3)
            ->assertJsonPath('management_count', 3)
            ->assertJsonPath('non_cso_count', 2)
            ->assertJsonPath('dc_count', 1)
            ->assertJsonPath('agent_count', 1)
            ->assertJsonPath('data.0.role', 'SPV')
            ->assertJsonPath('data.1.role', 'SPV')
            ->assertJsonPath('data.2.role', 'SPV')
            ->assertJsonPath('data.3.role', 'Management')
            ->assertJsonPath('data.4.role', 'Management')
            ->assertJsonPath('data.5.role', 'Management')
            ->assertJsonPath('data.6.role', 'Non-CSO')
            ->assertJsonPath('data.7.role', 'Non-CSO')
            ->assertJsonPath('data.8.role', 'Agent')
            ->assertJsonPath('data.9.role', 'DC');

        // Import dan pastikan masing-masing role tersimpan tepat di database
        $importPayload = array_map(fn($r) => [
            'name'    => $r['name'],
            'email'   => $r['email'],
            'gender'  => $r['gender'],
            'jabatan' => $r['jabatan'],
            'role'    => $r['role'],
        ], $previewRes->json('data'));

        $this->actingAs($admin, 'sanctum')->postJson('/api/users/import', ['users' => $importPayload])
            ->assertStatus(200);

        foreach (['erya.dewi@ts.internal', 'ahmad.arifin@ts.internal', 'fanny.putra@ts.internal'] as $spvEmail) {
            $u = User::where('email', $spvEmail)->firstOrFail();
            $this->assertTrue($u->hasRole('SPV'), "Expected {$spvEmail} to have role SPV");
        }
        $mgmtUser = User::where('email', 'adella.fahriyatul@ts.internal')->firstOrFail();
        $this->assertTrue($mgmtUser->hasRole('Management'));
        $this->assertTrue(User::where('email', 'agung.bachtiar@ts.internal')->firstOrFail()->hasRole('Management'));
        $this->assertTrue(User::where('email', 'admin.tester@ts.internal')->firstOrFail()->hasRole('Management'));

        $nonCsoUser = User::where('email', 'security.tester@ts.internal')->firstOrFail();
        $this->assertTrue($nonCsoUser->hasRole('Non-CSO'));
        $this->assertTrue(User::where('email', 'pramulayan.tester@ts.internal')->firstOrFail()->hasRole('Non-CSO'));

        $csoAgent = User::where('email', 'cso.tester@ts.internal')->firstOrFail();
        $this->assertTrue($csoAgent->hasRole('Agent'));
        $this->assertTrue(User::where('email', 'desk.tester@ts.internal')->firstOrFail()->hasRole('DC'));

        // Pembuatan user satuan via POST /api/users tanpa field role juga harus otomatis memetakan SPV / Management / Non-CSO
        $this->actingAs($admin, 'sanctum')->postJson('/api/users', [
            'name'     => 'New Koord QA',
            'email'    => 'new.koordqa@ts.internal',
            'jabatan'  => 'NON CSO - KOORDINATOR QUALITY ASSURANCE',
            'password' => 'secret123',
        ])->assertStatus(201);

        $this->assertTrue(User::where('email', 'new.koordqa@ts.internal')->firstOrFail()->hasRole('SPV'));

        // Verifikasi akses Management & Non-CSO: sama dengan Agent (dashboard, cuti, template, shortcut), KECUALI tambah gangguan ditolak (403)
        foreach ([$mgmtUser, $nonCsoUser] as $nonAgentUser) {
            $this->actingAs($nonAgentUser, 'sanctum')->getJson('/api/agent/dashboard')->assertStatus(200);
            $this->actingAs($nonAgentUser, 'sanctum')->getJson('/api/operational-templates')->assertStatus(200);
            $this->actingAs($nonAgentUser, 'sanctum')->getJson('/api/agent-shortcuts')->assertStatus(200);
            $this->actingAs($nonAgentUser, 'sanctum')->getJson('/api/cuti/rekap')->assertStatus(200);
            $this->actingAs($nonAgentUser, 'sanctum')->postJson('/api/gangguan', [
                'cubicle'    => 'A1',
                'agent_name' => $nonAgentUser->name,
                'problem'    => 'Test blocked',
            ])->assertStatus(403);
        }

        // Agent CSO tetap bisa melaporkan gangguan
        $this->actingAs($csoAgent, 'sanctum')->postJson('/api/gangguan', [
            'cubicle'    => 'A1',
            'agent_name' => $csoAgent->name,
            'problem'    => 'Headset bermasalah',
        ])->assertStatus(201);
    }

    public function test_gender_inputs_normalize_consistently_across_import_and_cuti(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Panel']);
        $admin->assignRole('Admin');

        // Upload CSV campuran format L, P, LAKI-LAKI, PEREMPUAN, WANITA
        $csvBody = "NAMA,JK,LAYANAN\r\n"
            . "BUDI SINGKAT,L,CSO INBOUND\r\n"
            . "SITI SINGKAT,P,CSO INBOUND\r\n"
            . "ANDI LENGKAP,LAKI-LAKI,CSO OUTBOUND\r\n"
            . "RINA LENGKAP,PEREMPUAN,CSO EMAIL\r\n";

        $csvUpload = UploadedFile::fake()->createWithContent('gender_mix.csv', $csvBody);

        $previewRes = $this->actingAs($admin, 'sanctum')->post('/api/users/import/preview', ['file' => $csvUpload], ['Accept' => 'application/json']);
        $previewRes->assertStatus(200)
            ->assertJsonPath('data.0.gender', 'PRIA')
            ->assertJsonPath('data.1.gender', 'WANITA')
            ->assertJsonPath('data.2.gender', 'PRIA')
            ->assertJsonPath('data.3.gender', 'WANITA');

        $importPayload = array_map(fn($r) => [
            'name'    => $r['name'],
            'email'   => $r['email'],
            'gender'  => $r['gender'],
            'jabatan' => $r['jabatan'],
            'role'    => $r['role'],
        ], $previewRes->json('data'));

        $this->actingAs($admin, 'sanctum')->postJson('/api/users/import', ['users' => $importPayload])
            ->assertStatus(200);

        $this->assertDatabaseHas('users', ['name' => 'BUDI SINGKAT', 'gender' => 'PRIA']);
        $this->assertDatabaseHas('users', ['name' => 'SITI SINGKAT', 'gender' => 'WANITA']);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'ANDI LENGKAP', 'gender' => 'PRIA']);
        $this->assertDatabaseHas('cuti_kuotas', ['nama' => 'RINA LENGKAP', 'gender' => 'WANITA']);

        // Update user memakai singkatan P/L harus ikut dinormalisasi ke PRIA / WANITA
        $u1 = User::where('name', 'BUDI SINGKAT')->firstOrFail();
        $this->actingAs($admin, 'sanctum')->putJson("/api/users/{$u1->id}", [
            'name'    => $u1->name,
            'email'   => $u1->email,
            'role'    => 'Agent',
            'jabatan' => 'CSO INBOUND',
            'gender'  => 'P',
        ])->assertStatus(200);

        $this->assertDatabaseHas('users', ['id' => $u1->id, 'gender' => 'WANITA']);
        $this->assertDatabaseHas('cuti_kuotas', ['user_id' => $u1->id, 'gender' => 'WANITA']);

        $rekapRes = $this->actingAs($admin, 'sanctum')->getJson('/api/cuti/rekap');
        $rekapRes->assertStatus(200);
        $genders = collect($rekapRes->json('data'))->pluck('gender')->unique()->values()->all();
        $this->assertNotContains('L', $genders);
        $this->assertNotContains('P', $genders);
        $this->assertContains('WANITA', $genders);
        $this->assertContains('PRIA', $genders);
    }
}
