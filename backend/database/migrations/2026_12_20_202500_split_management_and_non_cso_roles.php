<?php

use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $mgmtRole = Role::firstOrCreate(['name' => 'Management', 'guard_name' => 'sanctum']);
        $nonCsoRole = Role::firstOrCreate(['name' => 'Non-CSO', 'guard_name' => 'sanctum']);
        Role::firstOrCreate(['name' => 'SPV', 'guard_name' => 'sanctum']);

        $ruleService = app(CutiRuleService::class);

        $users = User::with('roles')
            ->whereNotNull('jabatan')
            ->where('jabatan', '!=', '')
            ->get();

        foreach ($users as $user) {
            if ($user->hasAnyRole(['Admin', 'SPV', 'DC', 'TS'])) {
                continue;
            }

            $target = $ruleService->resolveRoleFromLayanan($user->jabatan);
            if ($target === 'Management' && !$user->hasRole($mgmtRole->name)) {
                $user->syncRoles([$mgmtRole->name]);
            } elseif ($target === 'Non-CSO' && !$user->hasRole($nonCsoRole->name)) {
                $user->syncRoles([$nonCsoRole->name]);
            }
        }
    }

    public function down(): void
    {
        // Tidak membalikkan role agar konfigurasi role berjalan tetap aman.
    }
};
