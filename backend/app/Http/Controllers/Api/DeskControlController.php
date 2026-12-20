<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gangguan;
use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DeskControlController extends Controller
{
    public function __construct(private CutiRuleService $ruleService)
    {
    }
    /**
     * Get comprehensive Desk Control operational overview.
     */
    public function overview(Request $request): JsonResponse
    {
        // 1. Role distribution counts (hanya hitung naker operasional yang memiliki layanan; akun dummy/support tanpa layanan dikecualikan)
        $allUsers = User::with('roles')->get();
        $users = $allUsers->filter(fn($u) => $this->ruleService->isOperationalNakerUser($u))->values();
        $supportAccountsCount = $allUsers->count() - $users->count();
        $totalUsers = $users->count();

        $dcUsers = [];
        $tsUsers = [];
        $agentUsers = [];
        $adminSpvCount = 0;

        foreach ($users as $u) {
            $roleNames = $u->roles->pluck('name')->toArray();
            if (in_array('Admin', $roleNames) || in_array('SPV', $roleNames)) {
                $adminSpvCount++;
            }
            if (in_array('DC', $roleNames)) {
                $dcUsers[] = [
                    'id'       => $u->id,
                    'name'     => $u->name,
                    'account'  => str_replace('@ts.internal', '', $u->email),
                    'email'    => $u->email,
                    'gender'   => $u->gender,
                    'jabatan'  => $u->jabatan,
                    'roles'    => $roleNames,
                ];
            }
            if (in_array('TS', $roleNames)) {
                $tsUsers[] = $u;
            }
            if (in_array('Agent', $roleNames)) {
                $agentUsers[] = $u;
            }
        }

        // 2. Layanan breakdown
        $layananMap = [];
        foreach ($users as $u) {
            $lay = trim((string)$u->jabatan);
            if (empty($lay)) {
                $lay = 'Tanpa Layanan';
            }
            if (!isset($layananMap[$lay])) {
                $category = 'Lainnya';
                $uLay = strtoupper($lay);
                if (str_starts_with($uLay, 'CSO')) {
                    $category = 'Kanal CSO';
                } elseif (str_starts_with($uLay, 'NON CSO') || str_contains($uLay, 'MANAGEMENT')) {
                    $category = 'Non-CSO & Manajemen';
                }

                $layananMap[$lay] = [
                    'name'           => $lay,
                    'category'       => $category,
                    'total_count'    => 0,
                    'dc_count'       => 0,
                    'ts_count'       => 0,
                    'agent_count'    => 0,
                    'affected_count' => 0,
                ];
            }

            $layananMap[$lay]['total_count']++;
            $rNames = $u->roles->pluck('name')->toArray();
            if (in_array('DC', $rNames)) $layananMap[$lay]['dc_count']++;
            if (in_array('TS', $rNames)) $layananMap[$lay]['ts_count']++;
            if (in_array('Agent', $rNames)) $layananMap[$lay]['agent_count']++;
        }

        // 3. Active incidents (Open & In Progress)
        $activeIncidents = Gangguan::with(['creator', 'affectedAgents.user'])
            ->whereIn('status', ['open', 'in_progress'])
            ->orderByRaw("CASE WHEN priority = 'critical' THEN 1 WHEN priority = 'high' THEN 2 WHEN priority = 'medium' THEN 3 ELSE 4 END")
            ->orderBy('created_at', 'desc')
            ->take(20)
            ->get();

        // Calculate affected agents by layanan
        $affectedUserIds = [];
        foreach ($activeIncidents as $inc) {
            if ($inc->created_by) {
                $affectedUserIds[$inc->created_by] = true;
            }
            foreach ($inc->affectedAgents as $aa) {
                if ($aa->user_id) {
                    $affectedUserIds[$aa->user_id] = true;
                }
            }
        }

        $affectedAgentsList = [];
        if (!empty($affectedUserIds)) {
            $affUsers = User::whereIn('id', array_keys($affectedUserIds))->get();
            foreach ($affUsers as $au) {
                $lay = trim((string)$au->jabatan) ?: 'Tanpa Layanan';
                if (isset($layananMap[$lay])) {
                    $layananMap[$lay]['affected_count']++;
                }
                $affectedAgentsList[] = [
                    'id'      => $au->id,
                    'name'    => $au->name,
                    'jabatan' => $au->jabatan,
                    'account' => str_replace('@ts.internal', '', $au->email),
                ];
            }
        }

        $formattedIncidents = $activeIncidents->map(function ($inc) {
            $totalAff = 1 + ($inc->affectedAgents ? $inc->affectedAgents->count() : 0);
            if ($inc->jumlah_agent_terdampak && $inc->jumlah_agent_terdampak > $totalAff) {
                $totalAff = $inc->jumlah_agent_terdampak;
            }
            return [
                'id'                     => $inc->id,
                'ticket_number'          => $inc->ticket_number,
                'judul'                  => $inc->judul,
                'status'                 => $inc->status,
                'priority'               => $inc->priority,
                'kategori'               => $inc->kategori,
                'jenis_gangguan'         => $inc->jenis_gangguan,
                'is_potential_massal'    => (bool)$inc->is_potential_massal,
                'creator_name'           => $inc->creator?->name ?? 'System',
                'creator_jabatan'        => $inc->creator?->jabatan ?? '-',
                'total_affected'         => $totalAff,
                'created_at'             => $inc->created_at?->toIso8601String(),
                'durasi_menit'           => $inc->created_at ? max(0, round(now()->diffInMinutes($inc->created_at))) : 0,
            ];
        });

        // Sort layanan: CSO first, then Non-CSO, sorted descending by total_count
        $sortedLayanan = array_values($layananMap);
        usort($sortedLayanan, function ($a, $b) {
            if ($a['category'] === $b['category']) {
                return $b['total_count'] <=> $a['total_count'];
            }
            if ($a['category'] === 'Kanal CSO') return -1;
            if ($b['category'] === 'Kanal CSO') return 1;
            return strcmp($a['category'], $b['category']);
        });

        return response()->json([
            'summary' => [
                'total_naker'            => $totalUsers,
                'total_support_accounts' => $supportAccountsCount,
                'total_dc'               => count($dcUsers),
                'total_ts'               => count($tsUsers),
                'total_agent'            => count($agentUsers),
                'total_spv_admin'        => $adminSpvCount,
                'active_incidents_count' => $activeIncidents->count(),
                'affected_agents_count'  => count($affectedUserIds),
                'server_time'            => now()->format('Y-m-d H:i:s'),
            ],
            'dc_roster'         => $dcUsers,
            'layanan_breakdown' => $sortedLayanan,
            'active_incidents'  => $formattedIncidents,
            'affected_agents'   => $affectedAgentsList,
        ]);
    }
}
