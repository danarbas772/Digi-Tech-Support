<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserImportBatch;
use App\Models\UserImportItem;
use App\Services\CutiRuleService;
use App\Services\UserImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UserController extends Controller
{
    public function __construct(
        private CutiRuleService $ruleService,
        private UserImportService $importService
    ) {
    }
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->with('roles');

        if ($request->filled('role')) {
            $query->role($request->input('role'));
        }

        if ($request->filled('layanan')) {
            $query->where('jabatan', $request->input('layanan'));
        }

        if ($request->filled('search')) {
            $q = '%' . $request->input('search') . '%';
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', $q)
                  ->orWhere('email', 'like', $q)
                  ->orWhere('jabatan', 'like', $q);
            });
        }

        $users = $query->orderBy('name')->get();

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'email'       => 'required|string|email|max:255|unique:users',
            'password'    => 'required|string|min:5',
            'gender'      => 'nullable|string|max:30',
            'jabatan'     => 'nullable|string|max:255',
            'join_date'   => 'nullable|date',
            'finger_id'   => 'nullable|string|max:50',
            'team_leader' => 'nullable|string|max:255',
            'role'        => 'nullable|string|in:Admin,SPV,DC,Management,TS,Agent,Non-CSO'
        ]);

        $cleanGender = $this->ruleService->normalizeGender($validated['gender'] ?? null);
        $cleanJabatan = isset($validated['jabatan']) && $this->ruleService->hasOperationalLayanan($validated['jabatan'])
            ? trim((string)$validated['jabatan'])
            : null;

        $user = User::create([
            'name'        => trim($validated['name']),
            'email'       => strtolower(trim($validated['email'])),
            'password'    => Hash::make($validated['password']),
            'gender'      => $cleanGender,
            'jabatan'     => $cleanJabatan,
            'join_date'   => $this->ruleService->parseJoinDate($validated['join_date'] ?? null),
            'finger_id'   => isset($validated['finger_id']) ? (trim((string)$validated['finger_id']) ?: null) : null,
            'team_leader' => isset($validated['team_leader']) ? (trim((string)$validated['team_leader']) ?: null) : null,
        ]);

        $assignedRole = !empty($validated['role'])
            ? $validated['role']
            : $this->ruleService->resolveRoleFromLayanan($cleanJabatan);
        $user->assignRole($assignedRole);
        $this->syncUserCutiKuota($user);

        return response()->json([
            'message' => "Akun {$user->name} berhasil ditambahkan.",
            'user'    => $user->fresh('roles'),
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'email'       => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password'    => ['nullable', 'string', 'min:5'],
            'gender'      => ['nullable', 'string', 'max:30'],
            'jabatan'     => ['nullable', 'string', 'max:255'],
            'join_date'   => ['nullable', 'date'],
            'finger_id'   => ['nullable', 'string', 'max:50'],
            'team_leader' => ['nullable', 'string', 'max:255'],
            'role'        => ['required', 'string', 'in:Admin,SPV,DC,Management,TS,Agent,Non-CSO'],
        ]);

        $user->load('roles');
        $oldRole = $user->roles->first()?->name ?: 'Agent';
        $newRole = $validated['role'];

        if ($request->user()?->id === $user->id && $oldRole === 'Admin' && $newRole !== 'Admin') {
            return response()->json(['message' => 'Tidak dapat menurunkan role Admin milik akun sendiri.'], 422);
        }

        $oldJabatan = trim((string)($user->jabatan ?? ''));
        $newJabatan = isset($validated['jabatan']) && $this->ruleService->hasOperationalLayanan($validated['jabatan'])
            ? trim((string)$validated['jabatan'])
            : null;
        $cleanGender = $this->ruleService->normalizeGender($validated['gender'] ?? null);

        $user->name = trim($validated['name']);
        $user->email = strtolower(trim($validated['email']));
        $user->gender = $cleanGender;
        $user->jabatan = $newJabatan;
        if (array_key_exists('join_date', $validated)) {
            $user->join_date = $this->ruleService->parseJoinDate($validated['join_date']);
        }
        if (array_key_exists('finger_id', $validated)) {
            $user->finger_id = trim((string)($validated['finger_id'] ?? '')) ?: null;
        }
        if (array_key_exists('team_leader', $validated)) {
            $user->team_leader = trim((string)($validated['team_leader'] ?? '')) ?: null;
        }
        if (!empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $layananChanged = $oldJabatan !== '' && $newJabatan !== null && !$this->ruleService->areSameLayanan($oldJabatan, $newJabatan);
        $roleChanged = $oldRole !== $newRole;
        if ($layananChanged || ($roleChanged && ($oldJabatan !== '' || $newJabatan !== null))) {
            $actorName = $request->user()?->name ?: 'User Management';
            $nowWib = \Carbon\Carbon::now('Asia/Jakarta');
            $evType = ($layananChanged && $roleChanged)
                ? 'role_and_layanan_changed'
                : ($layananChanged ? 'layanan_changed' : 'role_changed');

            $this->ruleService->appendUserPlotingHistory($user, [
                'event_type'   => $evType,
                'source'       => 'user_management',
                'period_label' => $this->ruleService->formatMonthYearLabel((int)$nowWib->year, (int)$nowWib->month),
                'from_jabatan' => $oldJabatan !== '' ? $oldJabatan : null,
                'to_jabatan'   => $newJabatan,
                'from_role'    => $oldRole,
                'to_role'      => $newRole,
                'changed_by'   => $actorName,
                'notes'        => 'Diperbarui via User Management',
            ]);
        }

        $user->save();
        $user->syncRoles([$newRole]);
        $this->syncUserCutiKuota($user->fresh('roles'));

        return response()->json([
            'message' => "Akun {$user->name} berhasil diperbarui.",
            'user'    => $user->fresh('roles'),
        ]);
    }

    /**
     * Sinkronkan data kuota cuti tahunan naker berdasarkan rules & TMT masa kerja aktif.
     * User tanpa layanan (akun dummy / support) dikecualikan dari kuota & headcount naker.
     */
    private function syncUserCutiKuota(User $user): void
    {
        if (!$this->ruleService->isOperationalNakerUser($user)) {
            $this->ruleService->purgeUnusedKuotasForSupportUser($user);
            return;
        }

        $currentYear = (int)\Carbon\Carbon::now('Asia/Jakarta')->year;
        $kuota = $this->ruleService->ensureKuotaForNaker($user->name, $user, $user->jabatan, $currentYear);
        $normGender = $this->ruleService->normalizeGender($user->gender);
        if ($normGender !== null && $kuota->gender !== $normGender) {
            $kuota->gender = $normGender;
            $kuota->save();
        }
    }

    /**
     * Generate standard SIP format from person's name (e.g. "GUSTIAN VICKY HERNANDY" -> "GUSTIAN.HERNANDY")
     */
    private function generateSipFromName(string $name): string
    {
        $parts = preg_split('/[\s\.\'\-]+/', trim($name));
        $parts = array_values(array_filter($parts));
        if (empty($parts)) return 'USER';
        if (count($parts) === 1) return strtoupper($parts[0]);
        return strtoupper($parts[0] . '.' . $parts[count($parts) - 1]);
    }

    /**
     * Normalisasi account, email, role, TL, dan finger untuk satu baris import naker (Excel/CSV).
     */
    private function buildNormalizedImportRow(
        string $name,
        string $gender,
        string $layanan,
        string $rawAccount,
        string $password,
        mixed $rawJoinDate,
        string $fingerId,
        string $teamLeader,
        string $statusText = ''
    ): ?array {
        $cleanName = trim($name);
        if ($cleanName === '' || strtoupper($cleanName) === 'NAMA') {
            return null;
        }

        $accountInput = trim($rawAccount) !== '' ? trim($rawAccount) : $this->generateSipFromName($cleanName);
        if (str_contains($accountInput, '@')) {
            $parts = explode('@', $accountInput, 2);
            $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '_', $parts[0]));
            $email = strtolower($localPart) . '@' . trim($parts[1]);
        } else {
            $localPart = preg_replace('/[^a-zA-Z0-9._\-]/', '', str_replace(' ', '.', $accountInput));
            $email = strtolower($localPart) . '@ts.internal';
        }

        if (empty($email) || strlen($email) < 3) {
            return null;
        }

        $cleanLayanan = trim($layanan);
        $upperLay = strtoupper($cleanLayanan);
        $upperStat = strtoupper(trim($statusText));
        $isResign = str_contains($upperLay, 'RESIGN')
            || str_contains($upperStat, 'RESIGN')
            || in_array($upperStat, ['NON-AKTIF', 'NON AKTIF', 'KELUAR', 'OFFBOARD'], true);

        $role = $this->ruleService->resolveRoleFromLayanan($cleanLayanan);

        return [
            'name'          => $cleanName,
            'gender'        => $this->ruleService->normalizeGender($gender) ?? '',
            'jabatan'       => $isResign && $upperLay === 'RESIGN' ? '' : $cleanLayanan,
            'account'       => $localPart,
            'email'         => $email,
            'role'          => $role,
            'join_date'     => $this->ruleService->parseJoinDate($rawJoinDate),
            'finger_id'     => trim($fingerId) ?: null,
            'team_leader'   => trim($teamLeader) ?: null,
            'password'      => trim($password) !== '' ? trim($password) : '12345',
            'is_resign_row' => $isResign,
        ];
    }

    /**
     * Konversi huruf kolom Excel (A, B, ..., AA) ke indeks 0-based.
     */
    private function excelColLettersToIndex(string $letters): int
    {
        $col = strtoupper(preg_replace('/[^A-Z]/', '', $letters));
        $idx = 0;
        for ($i = 0, $len = strlen($col); $i < $len; $i++) {
            $idx = ($idx * 26) + (ord($col[$i]) - ord('A') + 1);
        }
        return max(0, $idx - 1);
    }

    /**
     * Baca seluruh sheet dari file .xlsx secara native via ZipArchive + SimpleXML
     * tanpa bergantung pada PhpOffice\PhpSpreadsheet (untuk server tanpa ext-gd / vendor lengkap).
     *
     * @return array<int, array<int, array<int, mixed>>>
     */
    private function readXlsxSheetsNative(string $filePath): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new \RuntimeException('File .xlsx tidak dapat dibuka sebagai arsip ZIP yang valid.');
        }

        try {
            // 1. Baca Shared Strings
            $sharedStrings = [];
            $sstContent = $zip->getFromName('xl/sharedStrings.xml');
            if ($sstContent !== false) {
                $sstXml = @simplexml_load_string($sstContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($sstXml !== false) {
                    foreach ($sstXml->si as $si) {
                        if (isset($si->t)) {
                            $sharedStrings[] = (string)$si->t;
                        } elseif (isset($si->r)) {
                            $buf = '';
                            foreach ($si->r as $run) {
                                $buf .= (string)($run->t ?? '');
                            }
                            $sharedStrings[] = $buf;
                        } else {
                            $sharedStrings[] = '';
                        }
                    }
                }
            }

            // 2. Peta urutan sheet dari workbook.xml + workbook.xml.rels
            $sheetPaths = [];
            $wbContent = $zip->getFromName('xl/workbook.xml');
            $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($wbContent !== false && $relsContent !== false) {
                $wbXml = @simplexml_load_string($wbContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                $relsXml = @simplexml_load_string($relsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wbXml !== false && $relsXml !== false) {
                    $relTargets = [];
                    foreach ($relsXml->Relationship as $rel) {
                        $id = (string)($rel['Id'] ?? '');
                        $target = ltrim(str_replace('\\', '/', (string)($rel['Target'] ?? '')), '/');
                        if ($id !== '' && $target !== '') {
                            $relTargets[$id] = str_starts_with($target, 'xl/') ? $target : ('xl/' . $target);
                        }
                    }
                    if (isset($wbXml->sheets->sheet)) {
                        foreach ($wbXml->sheets->sheet as $sheetNode) {
                            $rAttrs = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                            $rId = (string)($rAttrs['id'] ?? '');
                            if ($rId !== '' && isset($relTargets[$rId])) {
                                $sheetPaths[] = $relTargets[$rId];
                            }
                        }
                    }
                }
            }

            if (empty($sheetPaths)) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name)) {
                        $sheetPaths[] = $name;
                    }
                }
                natsort($sheetPaths);
                $sheetPaths = array_values($sheetPaths);
            }

            // 3. Parse setiap worksheet menjadi matriks baris 0-based
            $sheets = [];
            foreach ($sheetPaths as $path) {
                $wsContent = $zip->getFromName($path);
                if ($wsContent === false) continue;
                $wsXml = @simplexml_load_string($wsContent, 'SimpleXMLElement', LIBXML_NOCDATA);
                if ($wsXml === false || !isset($wsXml->sheetData->row)) continue;

                $rows = [];
                $maxCol = 0;
                foreach ($wsXml->sheetData->row as $rowNode) {
                    $rIdx = isset($rowNode['r']) ? max(0, ((int)$rowNode['r']) - 1) : count($rows);
                    while (count($rows) < $rIdx) {
                        $rows[] = [];
                    }

                    $rowArr = [];
                    $cursor = 0;
                    foreach ($rowNode->c as $cellNode) {
                        $ref = (string)($cellNode['r'] ?? '');
                        if ($ref !== '' && preg_match('/^([A-Z]+)\d+$/i', $ref, $m)) {
                            $cIdx = $this->excelColLettersToIndex($m[1]);
                        } else {
                            $cIdx = $cursor;
                        }
                        $cursor = $cIdx + 1;

                        $type = (string)($cellNode['t'] ?? '');
                        if ($type === 's') {
                            $val = $sharedStrings[(int)$cellNode->v] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cellNode->is->t)) {
                                $val = (string)$cellNode->is->t;
                            } elseif (isset($cellNode->is->r)) {
                                $val = '';
                                foreach ($cellNode->is->r as $run) {
                                    $val .= (string)($run->t ?? '');
                                }
                            } else {
                                $val = '';
                            }
                        } elseif ($type === 'b') {
                            $val = ((string)($cellNode->v ?? '') === '1') ? 'TRUE' : 'FALSE';
                        } else {
                            $val = isset($cellNode->v) ? (string)$cellNode->v : '';
                        }

                        $rowArr[$cIdx] = $val;
                        if ($cIdx > $maxCol) $maxCol = $cIdx;
                    }

                    // Normalisasi sparse index menjadi array padat 0..lastCol
                    if (!empty($rowArr)) {
                        $lastKey = max(array_keys($rowArr));
                        $dense = [];
                        for ($k = 0; $k <= $lastKey; $k++) {
                            $dense[] = $rowArr[$k] ?? '';
                        }
                        $rows[$rIdx] = $dense;
                    } else {
                        $rows[$rIdx] = [];
                    }
                }
                if (!empty($rows)) {
                    $sheets[] = $rows;
                }
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /**
     * Ekstrak matriks sheet Excel menggunakan PhpSpreadsheet (bila tersedia) atau parser native ZIP+XML.
     *
     * @return array<int, array<int, array<int, mixed>>>
     */
    private function extractExcelSheetMatrices(string $filePath, string $ext): array
    {
        if (class_exists(IOFactory::class)) {
            $spreadsheet = IOFactory::load($filePath);
            $sheets = [];
            foreach ($spreadsheet->getAllSheets() as $ws) {
                $hRow = $ws->getHighestDataRow();
                $hColIdx = $this->excelColLettersToIndex($ws->getHighestDataColumn());
                $rows = [];
                for ($r = 1; $r <= $hRow; $r++) {
                    $rowArr = [];
                    for ($c = 0; $c <= $hColIdx; $c++) {
                        $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1);
                        $cell = $ws->getCell($colLetter . $r);
                        $rawVal = $cell->getValue();
                        if (is_string($rawVal) && str_starts_with($rawVal, '=')) {
                            $calc = $cell->getOldCalculatedValue();
                            $rowArr[] = $calc !== null ? $calc : $rawVal;
                        } else {
                            $rowArr[] = $rawVal;
                        }
                    }
                    $rows[] = $rowArr;
                }
                $sheets[] = $rows;
            }
            return $sheets;
        }

        // Fallback tanpa PhpSpreadsheet: dukung .xlsx melalui ZipArchive + SimpleXML bawaan PHP
        $headerBytes = @file_get_contents($filePath, false, null, 0, 4);
        $isZipArchive = $headerBytes === "PK\x03\x04";
        if (($ext === 'xlsx' || $isZipArchive) && class_exists(\ZipArchive::class)) {
            return $this->readXlsxSheetsNative($filePath);
        }

        if ($ext === 'xls' && !$isZipArchive) {
            throw new \RuntimeException(
                'Format .xls lama memerlukan package PhpSpreadsheet yang belum terpasang di server. Silakan simpan template sebagai .xlsx atau .csv lalu unggah kembali.'
            );
        }

        throw new \RuntimeException(
            'Parser Excel di server membutuhkan PhpSpreadsheet atau ekstensi PHP ZipArchive untuk membaca .xlsx. Silakan jalankan composer install atau unggah format .csv.'
        );
    }

    /**
     * Parse Excel (.xlsx, .xls) file into structured naker records.
     * Supports multi-sheet template with 'DATA CA' SIP scorecard mapping & main plotting sheet.
     */
    private function parseExcelFile(string $filePath, string $ext = 'xlsx'): array
    {
        $sheets = $this->extractExcelSheetMatrices($filePath, $ext);
        if (empty($sheets)) {
            return [];
        }

        // 1. Build SIP lookup map from any sheet that contains SIP & NAMA (e.g. 'DATA CA')
        $sipMap = [];
        foreach ($sheets as $rows) {
            $namaCol = null;
            $sipCol = null;
            $scanRows = min(3, count($rows));

            for ($r = 0; $r < $scanRows; $r++) {
                foreach ($rows[$r] as $cIdx => $rawCell) {
                    $val = strtoupper(trim((string)$rawCell));
                    if ($val === 'NAMA' || $val === 'NAME') $namaCol = $cIdx;
                    if (in_array($val, ['SIP', 'ACCOUNT', 'AKUN', 'USERNAME', 'USERNAME SIP'])) $sipCol = $cIdx;
                }
                if ($namaCol !== null && $sipCol !== null) break;
            }

            if ($namaCol !== null && $sipCol !== null) {
                for ($r = 1, $total = count($rows); $r < $total; $r++) {
                    $n = trim((string)($rows[$r][$namaCol] ?? ''));
                    $s = trim((string)($rows[$r][$sipCol] ?? ''));
                    if ($n !== '' && $s !== '') {
                        $sipMap[strtoupper($n)] = $s;
                    }
                }
            }
        }

        // 2. Locate main plotting sheet (sheet containing NAMA and LAYANAN/JABATAN)
        $targetRows = null;
        foreach ($sheets as $rows) {
            $scanRows = min(3, count($rows));
            for ($r = 0; $r < $scanRows; $r++) {
                $headers = [];
                foreach ($rows[$r] as $rawCell) {
                    $val = strtoupper(trim((string)$rawCell));
                    if ($val !== '') $headers[] = $val;
                }
                if (in_array('NAMA', $headers) && (in_array('LAYANAN', $headers) || in_array('JABATAN', $headers))) {
                    $targetRows = $rows;
                    break 2;
                }
            }
        }
        if ($targetRows === null) {
            $targetRows = $sheets[0];
        }

        // 3. Detect column indices in target sheet
        $colMap = ['nama' => null, 'jk' => null, 'layanan' => null, 'account' => null, 'password' => null, 'join_date' => null, 'finger_id' => null, 'team_leader' => null, 'status' => null];
        $headerRowIdx = 0;
        $maxHeaderScan = min(5, count($targetRows));
        for ($r = 0; $r < $maxHeaderScan; $r++) {
            foreach ($targetRows[$r] as $cIdx => $rawCell) {
                $val = strtoupper(trim((string)$rawCell));
                if ($val === 'NAMA' || $val === 'NAME') { $colMap['nama'] = $cIdx; $headerRowIdx = $r; }
                if (in_array($val, ['JK', 'GENDER', 'JENIS KELAMIN'])) $colMap['jk'] = $cIdx;
                if (in_array($val, ['LAYANAN', 'JABATAN', 'KANAL'])) $colMap['layanan'] = $cIdx;
                if (in_array($val, ['SIP', 'ACCOUNT', 'AKUN', 'EMAIL', 'USERNAME', 'USERNAME SIP'])) $colMap['account'] = $cIdx;
                if (in_array($val, ['PASSWORD', 'PASS'])) $colMap['password'] = $cIdx;
                if (in_array($val, ['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG'])) $colMap['join_date'] = $cIdx;
                if (in_array($val, ['FINGER', 'NO AKUN FINGER', 'NO FINGER', 'FINGER ID', 'ID FINGER'])) $colMap['finger_id'] = $cIdx;
                if (in_array($val, ['TEAM LEADER', 'TL', 'TEAM_LEADER'])) $colMap['team_leader'] = $cIdx;
                if (in_array($val, ['STATUS', 'KETERANGAN', 'STATUS NAKER', 'KEAKTIFAN'])) $colMap['status'] = $cIdx;
            }
            if ($colMap['nama'] !== null) break;
        }

        // Fallbacks (B, C, D -> index 1, 2, 3)
        if ($colMap['nama'] === null) $colMap['nama'] = 1;
        if ($colMap['jk'] === null) $colMap['jk'] = 2;
        if ($colMap['layanan'] === null) $colMap['layanan'] = 3;

        $parsed = [];
        for ($r = $headerRowIdx + 1, $total = count($targetRows); $r < $total; $r++) {
            $row = $targetRows[$r];
            $nama = trim((string)($row[$colMap['nama']] ?? ''));
            if ($nama === '' || strtoupper($nama) === 'NAMA') continue;

            $gender = $colMap['jk'] !== null ? trim((string)($row[$colMap['jk']] ?? '')) : '';
            $layanan = $colMap['layanan'] !== null ? trim((string)($row[$colMap['layanan']] ?? '')) : '';
            $customAccount = $colMap['account'] !== null ? trim((string)($row[$colMap['account']] ?? '')) : '';
            $customPassword = $colMap['password'] !== null ? trim((string)($row[$colMap['password']] ?? '')) : '';
            $rawJoinDate = $colMap['join_date'] !== null ? ($row[$colMap['join_date']] ?? null) : null;
            $fingerId = $colMap['finger_id'] !== null ? trim((string)($row[$colMap['finger_id']] ?? '')) : '';
            $teamLeader = $colMap['team_leader'] !== null ? trim((string)($row[$colMap['team_leader']] ?? '')) : '';
            $statusText = $colMap['status'] !== null ? trim((string)($row[$colMap['status']] ?? '')) : '';

            $rawAccount = $customAccount !== ''
                ? $customAccount
                : ($sipMap[strtoupper($nama)] ?? '');

            $normalized = $this->buildNormalizedImportRow(
                $nama,
                $gender,
                $layanan,
                $rawAccount,
                $customPassword,
                $rawJoinDate,
                $fingerId,
                $teamLeader,
                $statusText
            );
            if ($normalized !== null) {
                $parsed[] = $normalized;
            }
        }

        return $parsed;
    }

    /**
     * Parse CSV file content and return structured user data.
     */
    private function parseCsvContent(string $content): array|\Illuminate\Http\JsonResponse
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $firstLine = fgets($handle);
        if ($firstLine === false) {
            fclose($handle);
            return response()->json(['message' => 'File kosong atau tidak valid.'], 422);
        }

        // Deteksi delimiter dari baris pertama
        $delimiter = ',';
        $commaCount = substr_count($firstLine, ',');
        $semicolonCount = substr_count($firstLine, ';');
        $tabCount = substr_count($firstLine, "\t");

        if ($semicolonCount > $commaCount && $semicolonCount > $tabCount) {
            $delimiter = ';';
        } elseif ($tabCount > $commaCount && $tabCount > $semicolonCount) {
            $delimiter = "\t";
        }

        rewind($handle);
        // Lewati BOM (Byte Order Mark) jika ada
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $parsedUsers = [];
        $isFirstLine = true;
        $map = ['name' => -1, 'gender' => -1, 'jabatan' => -1, 'account' => -1, 'password' => -1, 'join_date' => -1, 'finger_id' => -1, 'team_leader' => -1, 'status' => -1];

        while (($row = fgetcsv($handle, 10000, $delimiter)) !== false) {
            if (empty(array_filter($row))) continue;

            if ($isFirstLine) {
                $isFirstLine = false;
                $firstCell = strtoupper(trim($row[0] ?? ''));
                if ($firstCell === 'NO' || !is_numeric($firstCell)) {
                    foreach ($row as $idx => $colName) {
                        $col = strtoupper(trim($colName));
                        if ($col === 'NAMA' || $col === 'NAME') $map['name'] = $idx;
                        elseif (in_array($col, ['JK', 'GENDER', 'JENIS KELAMIN'])) $map['gender'] = $idx;
                        elseif (in_array($col, ['LAYANAN', 'JABATAN', 'ROLE', 'KANAL'])) $map['jabatan'] = $idx;
                        elseif (in_array($col, ['SIP', 'ACCOUNT', 'AKUN', 'EMAIL', 'USERNAME', 'USER', 'USERNAME SIP'])) $map['account'] = $idx;
                        elseif (in_array($col, ['PASSWORD', 'PASS'])) $map['password'] = $idx;
                        elseif (in_array($col, ['TMT', 'TANGGAL MASUK', 'TGL MASUK', 'JOIN DATE', 'JOIN_DATE', 'MULAI KERJA', 'TANGGAL BERGABUNG'])) $map['join_date'] = $idx;
                        elseif (in_array($col, ['FINGER', 'NO AKUN FINGER', 'NO FINGER', 'FINGER ID', 'ID FINGER'])) $map['finger_id'] = $idx;
                        elseif (in_array($col, ['TEAM LEADER', 'TL', 'TEAM_LEADER'])) $map['team_leader'] = $idx;
                        elseif (in_array($col, ['STATUS', 'KETERANGAN', 'STATUS NAKER', 'KEAKTIFAN'])) $map['status'] = $idx;
                    }
                    continue;
                }
            }

            $name = ''; $gender = ''; $jabatan = ''; $account = ''; $password = ''; $rawJoinDate = null; $fingerId = ''; $teamLeader = ''; $statusText = '';

            if ($map['name'] !== -1) {
                $name        = trim($row[$map['name']] ?? '');
                $gender      = $map['gender'] !== -1 ? trim($row[$map['gender']] ?? '') : '';
                $jabatan     = $map['jabatan'] !== -1 ? trim($row[$map['jabatan']] ?? '') : '';
                $account     = $map['account'] !== -1 ? trim($row[$map['account']] ?? '') : '';
                $password    = $map['password'] !== -1 && !empty(trim($row[$map['password']] ?? ''))
                    ? trim($row[$map['password']]) : '12345';
                $rawJoinDate = $map['join_date'] !== -1 ? trim($row[$map['join_date']] ?? '') : null;
                $fingerId    = $map['finger_id'] !== -1 ? trim($row[$map['finger_id']] ?? '') : '';
                $teamLeader  = $map['team_leader'] !== -1 ? trim($row[$map['team_leader']] ?? '') : '';
                $statusText  = $map['status'] !== -1 ? trim($row[$map['status']] ?? '') : '';
            } else {
                if (count($row) >= 5 && (is_numeric($row[0]) || empty($row[0]))) {
                    [$_, $name, $gender, $jabatan, $account] = $row;
                    $password = !empty(trim($row[5] ?? '')) ? trim($row[5]) : '12345';
                } elseif (count($row) >= 4) {
                    [$name, $gender, $jabatan, $account] = $row;
                    $password = !empty(trim($row[4] ?? '')) ? trim($row[4]) : '12345';
                } else {
                    $name = trim($row[1] ?? $row[0] ?? '');
                    $gender = trim($row[2] ?? '');
                    $jabatan = trim($row[3] ?? '');
                    $account = '';
                    $password = '12345';
                }
            }

            $normalized = $this->buildNormalizedImportRow(
                $name,
                $gender,
                $jabatan,
                $account,
                $password,
                $rawJoinDate,
                $fingerId,
                $teamLeader,
                $statusText
            );
            if ($normalized !== null) {
                $parsedUsers[] = $normalized;
            }
        }
        fclose($handle);

        return $parsedUsers;
    }

    /**
     * Preview import (Excel or CSV parse only, no DB write).
     */
    public function previewImport(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:15360']]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['xlsx', 'xls', 'csv', 'txt'])) {
            return response()->json(['message' => 'Format file tidak didukung. Harap unggah file .xlsx, .xls, atau .csv.'], 422);
        }

        try {
            if (in_array($ext, ['xlsx', 'xls'])) {
                $result = $this->parseExcelFile($file->getRealPath(), $ext);
            } else {
                $content = $file->get();
                if ($content === false) {
                    return response()->json(['message' => 'Gagal membaca isi file.'], 500);
                }
                $result = $this->parseCsvContent($content);
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Gagal memproses file template Excel/CSV: ' . $e->getMessage()], 422);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;

        if (empty($result)) {
            return response()->json(['message' => 'Tidak ada data tenaga kerja yang valid ditemukan pada template.'], 422);
        }

        // Fetch existing users and index by LOWER(TRIM(name)) AND LOWER(email)
        $existingUsers = User::with('roles')->get();
        $byName = [];
        $byEmail = [];
        foreach ($existingUsers as $u) {
            $norm = strtolower(preg_replace('/\s+/', ' ', trim($u->name)));
            if (!empty($norm)) {
                $byName[$norm] = $u;
            }
            $e = strtolower(trim($u->email));
            if (!empty($e)) {
                $byEmail[$e] = $u;
            }
        }

        $existingCount = 0;
        $tsCount = 0;
        $dcCount = 0;
        $agentCount = 0;
        $spvCount = 0;
        $managementCount = 0;
        $nonCsoCount = 0;
        $layananChangedCount = 0;
        $roleChangedCount = 0;
        $resignCount = 0;
        $newCount = 0;

        foreach ($result as &$row) {
            $lowerEmail = strtolower(trim($row['email']));
            $normName   = strtolower(preg_replace('/\s+/', ' ', trim($row['name'])));

            $existingUser = null;
            $matchedBy = null;

            // Prioritaskan pencocokan nama lengkap (identitas fisik naker)
            if (isset($byName[$normName])) {
                $existingUser = $byName[$normName];
                $matchedBy = 'name';
            } elseif (isset($byEmail[$lowerEmail])) {
                $existingUser = $byEmail[$lowerEmail];
                $matchedBy = 'email';
            }

            if ($existingUser) {
                $existingCount++;
                $row['exists'] = true;
                $row['matched_by'] = $matchedBy;
                $row['preserved_email'] = $existingUser->email;

                $prevRole = $existingUser->roles->first()?->name ?? 'Agent';
                $prevJabatan = trim($existingUser->jabatan ?? '');
                $targetRole = $row['role']; // 'TS', 'DC', atau 'Agent' dari sheet

                $row['prev_role'] = $prevRole;
                $row['prev_jabatan'] = $prevJabatan;
                $row['prev_join_date'] = $existingUser->join_date?->format('Y-m-d');
                if (empty($row['join_date']) && $row['prev_join_date']) {
                    $row['join_date'] = $row['prev_join_date'];
                }

                $alreadyResigned = (bool)($existingUser->resigned_year && $existingUser->resigned_month);
                $row['already_resigned'] = $alreadyResigned;

                if (!empty($row['is_resign_row'])) {
                    $resignCount++;
                    $row['is_spv'] = false;
                    $row['role'] = $prevRole;
                    $row['jabatan'] = $row['jabatan'] ?: $prevJabatan;
                    $row['is_layanan_changed'] = false;
                    $row['is_role_changed'] = false;
                    $row['status'] = 'resign';
                    $row['status_label'] = 'Resign (Non-Aktif bln depan)';
                    $row['status_desc'] = 'Ditandai resign; tereliminasi otomatis mulai bulan berikutnya & arsip tetap utuh.';
                } elseif ($existingUser->hasRole('SPV') || $existingUser->hasRole('Admin')) {
                    $row['is_spv'] = true;
                    $row['role'] = $existingUser->hasRole('SPV') ? 'SPV' : 'Admin';
                    $row['status'] = 'spv_tetap';
                    $row['status_label'] = 'SPV (Tetap)';
                    $row['status_desc'] = 'Role SPV/Admin & kredensial login terlindungi.';
                } else {
                    $row['is_spv'] = false;
                    $row['role'] = $targetRole;

                    $newRowJabatan = trim((string)($row['jabatan'] ?? ''));
                    $isLayananChanged = ($prevJabatan !== '' && $newRowJabatan !== '' && !$this->ruleService->areSameLayanan($prevJabatan, $newRowJabatan));
                    $isRoleChanged = ($prevRole !== $targetRole);

                    $row['is_layanan_changed'] = $isLayananChanged;
                    $row['is_role_changed'] = $isRoleChanged;

                    if ($isLayananChanged) $layananChangedCount++;
                    if ($isRoleChanged) $roleChangedCount++;

                    if ($isRoleChanged && $isLayananChanged) {
                        $row['status'] = 'role_and_layanan_changed';
                        $row['status_label'] = "Assesment & Pindah ({$prevRole} → {$targetRole})";
                        $row['status_desc'] = "Dari {$prevJabatan} ke {$row['jabatan']} (kredensial, link eskalasi & template tetap aman)";
                    } elseif ($isRoleChanged) {
                        $row['status'] = 'role_changed';
                        $row['status_label'] = "Assesment ({$prevRole} → {$targetRole})";
                        $row['status_desc'] = "Role berubah dari {$prevRole} ke {$targetRole}";
                    } elseif ($isLayananChanged) {
                        $row['status'] = 'layanan_changed';
                        $row['status_label'] = 'Pindah Layanan';
                        $row['status_desc'] = "Pindah dari {$prevJabatan} ke {$row['jabatan']} (kredensial, link eskalasi & template tetap aman)";
                    } else {
                        $row['status'] = 'tetap';
                        $row['status_label'] = 'Tetap';
                        $row['status_desc'] = 'Layanan & role sama; data login/template/link aman';
                    }
                }
            } else {
                if (!empty($row['is_resign_row'])) {
                    $resignCount++;
                } else {
                    $newCount++;
                }
                $row['exists'] = false;
                $row['is_spv'] = false;
                $row['matched_by'] = null;
                $row['prev_role'] = null;
                $row['prev_jabatan'] = null;
                $row['is_layanan_changed'] = false;
                $row['is_role_changed'] = false;
                $row['status'] = !empty($row['is_resign_row']) ? 'resign' : 'baru';
                $row['status_label'] = !empty($row['is_resign_row']) ? 'Resign' : 'Baru';
                $row['status_desc'] = !empty($row['is_resign_row'])
                    ? 'Ditandai resign (non-aktif bulan depan)'
                    : 'Naker baru terdaftar di sistem';
            }

            if ($row['role'] === 'SPV') $spvCount++;
            elseif ($row['role'] === 'Management') $managementCount++;
            elseif ($row['role'] === 'Non-CSO') $nonCsoCount++;
            elseif ($row['role'] === 'TS') $tsCount++;
            elseif ($row['role'] === 'DC') $dcCount++;
            elseif ($row['role'] === 'Agent') $agentCount++;
        }

        $detectedPeriod = $this->importService->detectPeriodFromFilename((string)$file->getClientOriginalName());

        return response()->json([
            'data'                  => $result,
            'total'                 => count($result),
            'existing_count'        => $existingCount,
            'new_count'             => $newCount,
            'layanan_changed_count' => $layananChangedCount,
            'role_changed_count'    => $roleChangedCount,
            'resign_count'          => $resignCount,
            'spv_count'             => $spvCount,
            'management_count'      => $managementCount,
            'non_cso_count'         => $nonCsoCount,
            'ts_count'              => $tsCount,
            'dc_count'              => $dcCount,
            'agent_count'           => $agentCount,
            'detected_tahun'        => $detectedPeriod['tahun'],
            'detected_bulan'        => $detectedPeriod['bulan'],
            'detected_period_label' => $detectedPeriod['period_label'],
            'original_filename'     => $file->getClientOriginalName(),
        ]);
    }

    /**
     * Daftar riwayat batch upload data naker (per upload & per plotingan bulan).
     */
    public function listImportBatches(Request $request): JsonResponse
    {
        $query = UserImportBatch::query();

        if ($request->filled('tahun')) {
            $query->where('tahun', (int)$request->input('tahun'));
        }
        if ($request->filled('bulan')) {
            $query->where('bulan', (int)$request->input('bulan'));
        }
        if ($request->filled('status') && in_array($request->input('status'), ['active', 'rolled_back'], true)) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $q = trim((string)$request->input('search'));
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'LIKE', "%{$q}%")
                    ->orWhere('period_label', 'LIKE', "%{$q}%")
                    ->orWhere('original_filename', 'LIKE', "%{$q}%")
                    ->orWhere('uploader_name', 'LIKE', "%{$q}%")
                    ->orWhere('notes', 'LIKE', "%{$q}%");
            });
        }

        $items = $query
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->orderByDesc('id')
            ->get()
            ->map(function (UserImportBatch $b) {
                $b->has_file = (bool)($b->file_path && Storage::disk('public')->exists($b->file_path));
                return $b;
            });

        $periods = UserImportBatch::select('tahun', 'bulan', 'period_label')
            ->selectRaw("COUNT(*) as total_batches")
            ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_batches")
            ->groupBy('tahun', 'bulan', 'period_label')
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->get();

        return response()->json([
            'success'           => true,
            'data'              => $items,
            'available_periods' => $periods,
        ]);
    }

    /**
     * Detail riwayat perubahan per-naker di dalam 1 batch upload.
     */
    public function showImportBatch(UserImportBatch $batch, Request $request): JsonResponse
    {
        $itemsQuery = UserImportItem::where('batch_id', $batch->id);

        if ($request->filled('action_type')) {
            $itemsQuery->where('action_type', $request->input('action_type'));
        }
        if ($request->filled('search')) {
            $q = trim((string)$request->input('search'));
            $itemsQuery->where(function ($sub) use ($q) {
                $sub->where('user_name', 'LIKE', "%{$q}%")
                    ->orWhere('user_email', 'LIKE', "%{$q}%");
            });
        }

        $items = $itemsQuery->orderBy('id')->get();
        $batch->has_file = (bool)($batch->file_path && Storage::disk('public')->exists($batch->file_path));

        return response()->json([
            'success' => true,
            'batch'   => $batch,
            'items'   => $items,
        ]);
    }

    /**
     * Unduh file Excel/CSV asli yang diarsipkan pada upload batch.
     */
    public function downloadImportBatchFile(Request $request, UserImportBatch $batch): BinaryFileResponse|JsonResponse
    {
        $user = $request->user() ?: auth('sanctum')->user();
        if (!$user && $request->filled('token')) {
            $token = PersonalAccessToken::findToken((string)$request->query('token'));
            if ($token) {
                $user = $token->tokenable;
            }
        }

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (!$user->hasAnyRole(['Admin', 'SPV', 'TS', 'DC'])) {
            return response()->json(['message' => 'Anda tidak memiliki izin mengunduh arsip upload user.'], 403);
        }

        if (!$batch->file_path || !Storage::disk('public')->exists($batch->file_path)) {
            return response()->json(['message' => 'File arsip upload tidak ditemukan di server.'], 404);
        }

        $fullPath = Storage::disk('public')->path($batch->file_path);
        $filename = str_replace('"', '', $batch->original_filename ?: 'import-naker.xlsx');
        $mimeType = $batch->mime_type ?: (@mime_content_type($fullPath) ?: 'application/octet-stream');

        return response()->file($fullPath, [
            'Content-Type'        => $mimeType,
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * Mulai sesi batch upload data naker (menyimpan file asli & periode plotingan bulan).
     */
    public function startImportBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun'             => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'             => ['required', 'integer', 'min:1', 'max:12'],
            'title'             => ['nullable', 'string', 'max:255'],
            'notes'             => ['nullable', 'string', 'max:1000'],
            'original_filename' => ['nullable', 'string', 'max:255'],
            'file'              => ['nullable', 'file', 'max:20480'],
        ]);

        $tahun = (int)$validated['tahun'];
        $bulan = (int)$validated['bulan'];
        $periodLabel = $this->ruleService->formatMonthYearLabel($tahun, $bulan);
        $title = trim((string)($validated['title'] ?? '')) ?: "Plotingan Naker {$periodLabel}";

        $filePath = null;
        $origName = trim((string)($validated['original_filename'] ?? '')) ?: null;
        $mimeType = null;
        $fileSize = 0;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $origName = $file->getClientOriginalName() ?: $origName;
            $ext = strtolower($file->getClientOriginalExtension() ?: 'xlsx');
            $mimeType = $file->getClientMimeType();
            $fileSize = (int)$file->getSize();
            $slug = Str::slug(pathinfo((string)$origName, PATHINFO_FILENAME)) ?: 'import-naker';
            $storedName = sprintf('%s_%s.%s', now()->format('YmdHis'), substr($slug, 0, 60), $ext);
            $dir = sprintf('user-imports/%04d-%02d', $tahun, $bulan);
            $filePath = $file->storeAs($dir, $storedName, 'public');
        }

        $actor = $request->user();
        $batch = UserImportBatch::create([
            'tahun'             => $tahun,
            'bulan'             => $bulan,
            'period_label'      => $periodLabel,
            'title'             => $title,
            'original_filename' => $origName,
            'file_path'         => $filePath,
            'mime_type'         => $mimeType,
            'file_size'         => $fileSize,
            'status'            => 'active',
            'notes'             => isset($validated['notes']) ? (trim((string)$validated['notes']) ?: null) : null,
            'uploaded_by'       => $actor?->id,
            'uploader_name'     => $actor?->name ?: 'Import Data Naker',
        ]);

        return response()->json([
            'success' => true,
            'batch'   => $batch,
        ], 201);
    }

    /**
     * Simulasi dampak tarik data (rollback) untuk 1 batch upload sebelum dieksekusi.
     */
    public function previewRollbackBatch(UserImportBatch $batch): JsonResponse
    {
        if ($batch->status !== 'active') {
            return response()->json([
                'message' => 'Upload ini sudah pernah ditarik / di-rollback.',
            ], 422);
        }

        $preview = $this->importService->previewRollbackBatches(collect([$batch]));

        return response()->json([
            'success'       => true,
            'mode'          => 'single_batch',
            'batch'         => $batch,
            'summary'       => $preview['summary'],
            'period_impact' => $preview['period_impact'],
            'items'         => $preview['items'],
        ]);
    }

    /**
     * Eksekusi tarik data (rollback) untuk 1 batch upload.
     */
    public function rollbackBatch(UserImportBatch $batch, Request $request): JsonResponse
    {
        if ($batch->status !== 'active') {
            return response()->json([
                'message' => 'Upload ini sudah pernah ditarik / di-rollback.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->importService->executeRollbackBatches(
            collect([$batch]),
            $request->user(),
            $validated['reason'] ?? null
        );

        $s = $result['summary'];

        return response()->json([
            'success'       => true,
            'message'       => "Berhasil menarik upload {$batch->period_label}: {$s['restored']} dipulihkan, {$s['deleted_safe']} akun baru dihapus bersih, {$s['deactivated_preserve']} dinonaktifkan low-impact.",
            'batch'         => $batch->fresh(),
            'summary'       => $s,
            'period_impact' => $result['period_impact'],
        ]);
    }

    /**
     * Simulasi dampak tarik data untuk seluruh upload aktif dalam 1 plotingan bulan (mis. Februari -> Januari).
     */
    public function previewRollbackPeriod(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun' => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $batches = UserImportBatch::where('tahun', (int)$validated['tahun'])
            ->where('bulan', (int)$validated['bulan'])
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        if ($batches->isEmpty()) {
            return response()->json([
                'message' => 'Tidak ada upload aktif pada periode plotingan bulan yang dipilih.',
            ], 422);
        }

        $preview = $this->importService->previewRollbackBatches($batches);
        $periodLabel = $this->ruleService->formatMonthYearLabel((int)$validated['tahun'], (int)$validated['bulan']);

        return response()->json([
            'success'       => true,
            'mode'          => 'period',
            'period_label'  => $periodLabel,
            'batches'       => $batches,
            'summary'       => $preview['summary'],
            'period_impact' => $preview['period_impact'],
            'items'         => $preview['items'],
        ]);
    }

    /**
     * Eksekusi tarik data (rollback) seluruh upload aktif pada 1 periode plotingan bulan.
     */
    public function rollbackPeriod(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun'  => ['required', 'integer', 'min:2020', 'max:2050'],
            'bulan'  => ['required', 'integer', 'min:1', 'max:12'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $batches = UserImportBatch::where('tahun', (int)$validated['tahun'])
            ->where('bulan', (int)$validated['bulan'])
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        if ($batches->isEmpty()) {
            return response()->json([
                'message' => 'Tidak ada upload aktif pada periode plotingan bulan yang dipilih.',
            ], 422);
        }

        $periodLabel = $this->ruleService->formatMonthYearLabel((int)$validated['tahun'], (int)$validated['bulan']);
        $result = $this->importService->executeRollbackBatches(
            $batches,
            $request->user(),
            $validated['reason'] ?? null
        );
        $s = $result['summary'];

        return response()->json([
            'success'       => true,
            'message'       => "Berhasil menarik {$s['batches_rolled_back']} upload Plotingan {$periodLabel}: {$s['restored']} dipulihkan ke periode sebelumnya, {$s['deleted_safe']} akun baru dihapus bersih, {$s['deactivated_preserve']} dinonaktifkan low-impact.",
            'period_label'  => $periodLabel,
            'summary'       => $s,
            'period_impact' => $result['period_impact'],
        ]);
    }

    /**
     * Commit import from pre-parsed JSON payload (no file re-read needed).
     */
    public function importAgents(Request $request): JsonResponse
    {
        $request->validate([
            'import_batch_id'       => ['nullable', 'integer', 'exists:user_import_batches,id'],
            'tahun'                 => ['nullable', 'integer', 'min:2020', 'max:2050'],
            'bulan'                 => ['nullable', 'integer', 'min:1', 'max:12'],
            'notes'                 => ['nullable', 'string', 'max:1000'],
            'original_filename'     => ['nullable', 'string', 'max:255'],
            'users'                 => ['required', 'array', 'min:1'],
            'users.*.name'          => ['required', 'string'],
            'users.*.email'         => ['required', 'string', 'min:3'],  // tidak pakai rule 'email' agar @ts.internal lolos
            'users.*.gender'        => ['nullable', 'string'],
            'users.*.jabatan'       => ['nullable', 'string'],
            'users.*.role'          => ['nullable', 'string'],
            'users.*.join_date'     => ['nullable', 'date'],
            'users.*.finger_id'     => ['nullable', 'string', 'max:50'],
            'users.*.team_leader'   => ['nullable', 'string', 'max:255'],
            'users.*.password'      => ['nullable', 'string'],
            'users.*.is_resign_row' => ['nullable', 'boolean'],
        ]);

        $actor = $request->user();
        $actorName = $actor?->name ?: 'Import Data Naker';
        $nowWib = \Carbon\Carbon::now('Asia/Jakarta');

        DB::beginTransaction();
        try {
            $batch = null;
            if ($request->filled('import_batch_id')) {
                $batch = UserImportBatch::lockForUpdate()->findOrFail((int)$request->input('import_batch_id'));
                if ($batch->status !== 'active') {
                    DB::rollBack();
                    return response()->json(['message' => 'Sesi batch upload sudah tidak aktif (ditarik).'], 422);
                }
            } else {
                $batchYear = $request->filled('tahun') ? (int)$request->input('tahun') : (int)$nowWib->year;
                $batchMonth = $request->filled('bulan') ? (int)$request->input('bulan') : (int)$nowWib->month;
                $pLabel = $this->ruleService->formatMonthYearLabel($batchYear, $batchMonth);
                $batch = UserImportBatch::create([
                    'tahun'             => $batchYear,
                    'bulan'             => $batchMonth,
                    'period_label'      => $pLabel,
                    'title'             => "Plotingan Naker {$pLabel}",
                    'original_filename' => $request->input('original_filename'),
                    'status'            => 'active',
                    'notes'             => $request->input('notes'),
                    'uploaded_by'       => $actor?->id,
                    'uploader_name'     => $actorName,
                ]);
            }

            $batchYear = (int)$batch->tahun;
            $batchMonth = (int)$batch->bulan;
            $periodLabel = $batch->period_label;

            $count = 0;
            $updatedCount = 0;
            $insertedCount = 0;
            $mutatedCount = 0;
            $resignedCount = 0;

            foreach ($request->input('users') as $userData) {
                $email = strtolower(trim($userData['email']));
                $rawName = trim($userData['name']);
                $normName = strtolower(preg_replace('/\s+/', ' ', $rawName));
                $isResignRow = filter_var($userData['is_resign_row'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    || strtoupper(trim((string)($userData['jabatan'] ?? ''))) === 'RESIGN';

                // 1. Cari user existing: utamakan Nama Lengkap (identitas fisik utama), lalu fallback ke Email
                $user = User::with('roles')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [$normName])
                    ->orWhereRaw('LOWER(email) = ?', [$email])
                    ->first();

                $isNew = false;
                $beforeSnapshot = null;
                if (!$user) {
                    $user = new User();
                    $user->email = $email;
                    $isNew = true;
                    $insertedCount++;
                } else {
                    $beforeSnapshot = $this->importService->captureUserSnapshot($user);
                    $updatedCount++;
                }

                $oldJabatan = $user->jabatan;
                $oldRole = $user->roles->first()?->name ?? 'Agent';
                $oldTl = $user->team_leader;

                $user->name = $rawName;
                $importedGender = $this->ruleService->normalizeGender($userData['gender'] ?? null);
                $user->gender = $importedGender ?? $this->ruleService->normalizeGender($user->gender);
                if (!$isResignRow && isset($userData['jabatan']) && trim((string)$userData['jabatan']) !== '') {
                    $user->jabatan = trim((string)$userData['jabatan']);
                }
                if (!empty($userData['join_date'])) {
                    $parsedJd = $this->ruleService->parseJoinDate($userData['join_date']);
                    if ($parsedJd !== null) {
                        $user->join_date = $parsedJd;
                    }
                }
                if (!empty($userData['finger_id'])) {
                    $user->finger_id = trim((string)$userData['finger_id']);
                }
                if (!empty($userData['team_leader'])) {
                    $user->team_leader = trim((string)$userData['team_leader']);
                }

                // JAGA KREDENSIAL LOGIN & DATA TERKAIT USER EXISTING:
                // Jangan menimpa email/SIP login maupun password user yang sudah terdaftar agar Link Eskalasi,
                // Template, dan sesi/kredensial login tetap utuh saat upload plottingan bulanan.
                if ($isNew || empty(trim((string)$user->email))) {
                    $user->email = $email;
                }
                if ($isNew) {
                    $user->password = Hash::make(!empty($userData['password']) ? $userData['password'] : '12345');
                } elseif (empty($user->password)) {
                    $user->password = Hash::make('12345');
                }

                // Role handling:
                // "role yang tidak berubah adalah spv":
                // If user is SPV or Admin (atau baris resign), do NOT overwrite their role!
                if ($user->hasRole('SPV') || $user->hasRole('Admin')) {
                    $newRole = $user->hasRole('SPV') ? 'SPV' : 'Admin';
                } elseif ($isResignRow && !$isNew) {
                    $newRole = $oldRole;
                } else {
                    $targetRole = !empty($userData['role']) ? trim($userData['role']) : null;
                    if (!$targetRole) {
                        $targetRole = $this->ruleService->resolveRoleFromLayanan($user->jabatan);
                    }
                    Role::firstOrCreate(['name' => $targetRole, 'guard_name' => 'sanctum']);
                    $user->syncRoles([$targetRole]);
                    $newRole = $targetRole;
                }

                // Catat audit trail ploting_history jika ada perubahan layanan / role / TL pada naker existing
                $layananChanged = !$isNew && !$isResignRow && !empty($oldJabatan) && !empty($user->jabatan) && !$this->ruleService->areSameLayanan((string)$oldJabatan, (string)$user->jabatan);
                $roleChanged = !$isNew && !$isResignRow && ($oldRole !== $newRole);
                $tlChanged = !$isNew && !$isResignRow && !empty($user->team_leader) && strcasecmp((string)$oldTl, (string)$user->team_leader) !== 0;

                if ($layananChanged || $roleChanged || $tlChanged) {
                    $eventType = ($layananChanged && $roleChanged)
                        ? 'role_and_layanan_changed'
                        : ($roleChanged ? 'role_changed' : ($layananChanged ? 'layanan_changed' : 'tl_changed'));

                    $descParts = [];
                    if ($layananChanged) {
                        $descParts[] = "Layanan: " . ($oldJabatan ?: '-') . " → {$user->jabatan}";
                    }
                    if ($roleChanged) {
                        $descParts[] = "Role: {$oldRole} → {$newRole}";
                    }
                    if ($tlChanged) {
                        $descParts[] = "TL: " . ($oldTl ?: '-') . " → {$user->team_leader}";
                    }

                    $this->ruleService->appendUserPlotingHistory($user, [
                        'event_type'   => $eventType,
                        'source'       => 'import_naker',
                        'from_jabatan' => $oldJabatan,
                        'to_jabatan'   => $user->jabatan,
                        'from_role'    => $oldRole,
                        'to_role'      => $newRole,
                        'from_tl'      => $oldTl,
                        'to_tl'        => $user->team_leader,
                        'period_label' => $periodLabel,
                        'notes'        => implode(' • ', $descParts) . ' (Upload Data Naker)',
                        'changed_by'   => $actorName,
                    ], false);

                    if ($layananChanged || $roleChanged) {
                        $mutatedCount++;
                    }
                } elseif ($isNew) {
                    $this->ruleService->appendUserPlotingHistory($user, [
                        'event_type'   => 'baru',
                        'source'       => 'import_naker',
                        'from_jabatan' => null,
                        'to_jabatan'   => $user->jabatan,
                        'from_role'    => null,
                        'to_role'      => $newRole,
                        'to_tl'        => $user->team_leader,
                        'period_label' => $periodLabel,
                        'notes'        => "Terdaftar di layanan {$user->jabatan} melalui Upload Data Naker",
                        'changed_by'   => $actorName,
                    ], false);
                }

                $user->save();

                if ($isResignRow) {
                    $this->ruleService->markNakerResigned(
                        $user,
                        $user->name,
                        $batchYear,
                        $batchMonth,
                        'import_naker',
                        null,
                        $actorName
                    );
                    $resignedCount++;
                }

                $this->syncUserCutiKuota($user);

                $freshUser = $user->fresh('roles');
                $afterSnapshot = [
                    'name'           => $freshUser->name,
                    'email'          => $freshUser->email,
                    'gender'         => $freshUser->gender,
                    'jabatan'        => $freshUser->jabatan,
                    'role'           => $freshUser->roles->first()?->name ?? $newRole,
                    'join_date'      => $freshUser->join_date?->format('Y-m-d'),
                    'finger_id'      => $freshUser->finger_id,
                    'team_leader'    => $freshUser->team_leader,
                    'resigned_year'  => $freshUser->resigned_year ? (int)$freshUser->resigned_year : null,
                    'resigned_month' => $freshUser->resigned_month ? (int)$freshUser->resigned_month : null,
                    'is_resign_row'  => $isResignRow,
                ];
                $diffs = $this->importService->buildFieldDiffs($beforeSnapshot, $afterSnapshot, $isNew, $isResignRow);
                $actionType = $isNew
                    ? 'inserted'
                    : ($isResignRow
                        ? 'resigned'
                        : (($layananChanged || $roleChanged)
                            ? 'mutated'
                            : (!empty($diffs) ? 'updated' : 'unchanged')));

                UserImportItem::create([
                    'batch_id'        => $batch->id,
                    'user_id'         => $freshUser->id,
                    'action_type'     => $actionType,
                    'user_name'       => $freshUser->name,
                    'user_email'      => $freshUser->email,
                    'before_snapshot' => $beforeSnapshot,
                    'after_snapshot'  => $afterSnapshot,
                    'changes'         => $diffs,
                ]);

                $count++;
            }

            $batch->total_count = (int)$batch->total_count + $count;
            $batch->inserted_count = (int)$batch->inserted_count + $insertedCount;
            $batch->updated_count = (int)$batch->updated_count + $updatedCount;
            $batch->mutated_count = (int)$batch->mutated_count + $mutatedCount;
            $batch->resigned_count = (int)$batch->resigned_count + $resignedCount;
            $batch->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Gagal memproses import: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'message'        => "Berhasil memproses {$count} data naker ({$insertedCount} baru, {$updatedCount} diperbarui, {$mutatedCount} mutasi layanan, {$resignedCount} resign). Kredensial, Link Eskalasi & Template tetap utuh.",
            'batch_id'       => $batch->id,
            'batch'          => $batch->fresh(),
            'count'          => $count,
            'inserted_count' => $insertedCount,
            'updated_count'  => $updatedCount,
            'mutated_count'  => $mutatedCount,
            'resigned_count' => $resignedCount,
        ]);
    }

    /**
     * Upload signature image for logged-in user or specified user.
     */
    public function uploadSignature(Request $request): JsonResponse
    {
        $request->validate([
            'signature' => ['required', 'image', 'mimes:png,jpg,jpeg,svg,webp', 'max:2048'],
        ]);

        $user = $request->user();

        // Optional target user_id for Admin/SPV uploading on behalf of user
        if ($request->has('user_id') && ($user->hasRole('Admin') || $user->hasRole('SPV'))) {
            $targetUser = User::find($request->input('user_id'));
            if ($targetUser) $user = $targetUser;
        }

        $path = $request->file('signature')->store('signatures', 'public');

        if ($user->signature && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature);
        }

        $user->signature = $path;
        $user->save();

        return response()->json([
            'message'       => 'Tanda tangan berhasil diunggah.',
            'signature_url' => asset('storage/' . $path),
            'user'          => $user,
        ]);
    }

    /**
     * Delete signature image for logged-in user.
     */
    public function deleteSignature(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->signature && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature);
        }

        $user->signature = null;
        $user->save();

        return response()->json([
            'message' => 'Tanda tangan akun Anda berhasil dihapus.',
            'user'    => $user,
        ]);
    }

    public function destroy(User $user, Request $request): JsonResponse
    {
        // Prevent deleting yourself
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'Tidak dapat menghapus akun sendiri.'], 422);
        }

        // Bersihkan kuota kosong milik akun dummy/support sebelum akun dihapus
        $this->ruleService->purgeUnusedKuotasForSupportUser($user);

        // Remove tokens before deleting
        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => "Akun {$user->name} berhasil dihapus."]);
    }
}
