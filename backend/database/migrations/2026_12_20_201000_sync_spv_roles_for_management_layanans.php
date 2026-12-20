<?php

use App\Models\User;
use App\Services\CutiRuleService;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $spvRole = Role::firstOrCreate(['name' => 'SPV', 'guard_name' => 'sanctum']);
        $ruleService = app(CutiRuleService::class);

        $users = User::with('roles')
            ->whereNotNull('jabatan')
            ->where('jabatan', '!=', '')
            ->get();

        foreach ($users as $user) {
            if ($user->hasRole('Admin') || $user->hasRole('SPV')) {
                continue;
            }
            if ($ruleService->resolveRoleFromLayanan($user->jabatan) === 'SPV') {
                $user->syncRoles([$spvRole->name]);
            }
        }
    }

    public function down(): void
    {
        // Tidak membalikkan role SPV secara otomatis agar hak akses existing tidak hilang.
    }
};
