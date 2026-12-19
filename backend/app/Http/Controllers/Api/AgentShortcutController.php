<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentShortcut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AgentShortcutController extends Controller
{
    /**
     * Ambil daftar link shortcut milik user yang sedang login.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = AgentShortcut::query()->where('user_id', $user->id);

        if ($request->filled('category') && $request->input('category') !== 'Semua') {
            $query->where('category', (string) $request->input('category'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('category', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('url', 'like', "%{$search}%");
                });
            }
        }

        return response()->json([
            'success' => true,
            'data'    => $query->orderByDesc('id')->get(),
        ]);
    }

    /**
     * Simpan link shortcut baru ke database untuk user yang sedang login.
     */
    public function store(Request $request): JsonResponse
    {
        $payload = $this->validateAndNormalizePayload($request);

        $shortcut = AgentShortcut::create([
            'user_id'     => $request->user()->id,
            'name'        => $payload['name'],
            'url'         => $payload['url'],
            'icon_url'    => $payload['icon_url'],
            'category'    => $payload['category'],
            'description' => $payload['description'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Link shortcut berhasil disimpan.',
            'data'    => $shortcut,
        ], 201);
    }

    /**
     * Perbarui link shortcut milik user yang sedang login.
     */
    public function update(Request $request, AgentShortcut $agentShortcut): JsonResponse
    {
        if ((int) $agentShortcut->user_id !== (int) $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk mengubah link shortcut ini.',
            ], 403);
        }

        $payload = $this->validateAndNormalizePayload($request);
        $agentShortcut->update($payload);

        return response()->json([
            'success' => true,
            'message' => 'Link shortcut berhasil diperbarui.',
            'data'    => $agentShortcut->fresh(),
        ]);
    }

    /**
     * Hapus link shortcut milik user yang sedang login.
     */
    public function destroy(Request $request, AgentShortcut $agentShortcut): JsonResponse
    {
        if ((int) $agentShortcut->user_id !== (int) $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk menghapus link shortcut ini.',
            ], 403);
        }

        $agentShortcut->delete();

        return response()->json([
            'success' => true,
            'message' => 'Link shortcut berhasil dihapus.',
        ]);
    }

    /**
     * Sinkronisasi satu kali daftar shortcut dari localStorage browser ke database akun user.
     */
    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items'               => ['required', 'array', 'max:100'],
            'items.*.name'        => ['required', 'string', 'max:255'],
            'items.*.url'         => ['required', 'string', 'max:2048'],
            'items.*.icon_url'    => ['nullable', 'string', 'max:2048'],
            'items.*.category'    => ['nullable', 'string', 'max:100'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $imported = 0;

        DB::transaction(function () use ($user, $validated, &$imported) {
            $existingUrls = AgentShortcut::query()
                ->where('user_id', $user->id)
                ->pluck('url')
                ->map(fn ($u) => strtolower(trim((string) $u)))
                ->flip()
                ->all();

            foreach ($validated['items'] as $rawItem) {
                $name = trim((string) ($rawItem['name'] ?? ''));
                $normalizedUrl = $this->normalizeHttpUrl((string) ($rawItem['url'] ?? ''));

                if ($name === '' || $normalizedUrl === null) {
                    continue;
                }

                $urlKey = strtolower($normalizedUrl);
                if (isset($existingUrls[$urlKey])) {
                    continue;
                }

                $category = trim((string) ($rawItem['category'] ?? 'Eskalasi'));
                if ($category === '') {
                    $category = 'Eskalasi';
                }

                AgentShortcut::create([
                    'user_id'     => $user->id,
                    'name'        => mb_substr($name, 0, 255),
                    'url'         => mb_substr($normalizedUrl, 0, 2048),
                    'icon_url'    => $this->normalizeHttpUrl((string) ($rawItem['icon_url'] ?? '')),
                    'category'    => mb_substr($category, 0, 100),
                    'description' => isset($rawItem['description']) && trim((string) $rawItem['description']) !== ''
                        ? trim((string) $rawItem['description'])
                        : null,
                ]);

                $existingUrls[$urlKey] = true;
                $imported++;
            }
        });

        return response()->json([
            'success'        => true,
            'imported_count' => $imported,
            'data'           => AgentShortcut::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    /**
     * Validasi dan normalisasi payload create/update shortcut link.
     *
     * @throws ValidationException
     */
    private function validateAndNormalizePayload(Request $request): array
    {
        $validated = $request->validate([
            'name'        => ['required', 'string', 'max:255'],
            'url'         => ['required', 'string', 'max:2048'],
            'icon_url'    => ['nullable', 'string', 'max:2048'],
            'category'    => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $normalizedUrl = $this->normalizeHttpUrl($validated['url']);
        if ($normalizedUrl === null) {
            throw ValidationException::withMessages([
                'url' => ['Format URL tidak valid. Gunakan protokol http:// atau https://.'],
            ]);
        }

        $category = trim((string) ($validated['category'] ?? 'Eskalasi'));
        $description = isset($validated['description']) ? trim((string) $validated['description']) : '';

        return [
            'name'        => trim($validated['name']),
            'url'         => $normalizedUrl,
            'icon_url'    => $this->normalizeHttpUrl((string) ($validated['icon_url'] ?? '')),
            'category'    => $category !== '' ? $category : 'Eskalasi',
            'description' => $description !== '' ? $description : null,
        ];
    }

    /**
     * Normalisasi string URL menjadi URL http/https yang valid, atau null bila tidak valid.
     */
    private function normalizeHttpUrl(string $rawUrl): ?string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return null;
        }

        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $trimmed)) {
            $trimmed = 'https://' . $trimmed;
        }

        if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $trimmed;
    }
}
