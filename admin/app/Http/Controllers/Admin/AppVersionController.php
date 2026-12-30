<?php

namespace App\Http\Controllers\Admin;

use App\Common;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AppVersionController extends Controller
{
    public static function ensureColumns(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (! Schema::hasTable('users')) {
            return;
        }
        foreach ([
            'app_version' => 'VARCHAR(32) NULL',
            'app_version_code' => 'INT NULL',
            'app_version_updated_at' => 'DATETIME NULL',
            'last_device_name' => 'VARCHAR(120) NULL',
        ] as $column => $definition) {
            try {
                if (! Schema::hasColumn('users', $column)) {
                    DB::statement("ALTER TABLE `users` ADD COLUMN `{$column}` {$definition}");
                }
            } catch (\Throwable $e) {
            }
        }
    }

    public static function formatLabel($row): string
    {
        $version = trim((string) ($row->app_version ?? ''));
        $code = $row->app_version_code ?? null;
        $hasCode = $code !== null && $code !== '';
        if ($version === '' && ! $hasCode) {
            return 'Old / Unknown';
        }
        if ($version !== '' && $hasCode) {
            return $version.' ('.$code.')';
        }
        if ($version !== '') {
            return $version;
        }

        return '(code '.$code.')';
    }

    public function index(Request $request)
    {
        self::ensureColumns();

        $filters = [
            'app_version' => trim((string) $request->input('app_version', 'all')),
            'role_id' => (int) $request->input('role_id', 0),
            'keyword' => trim((string) $request->input('keyword', '')),
        ];
        if ($filters['app_version'] === '') {
            $filters['app_version'] = 'all';
        }

        $hasVersion = Schema::hasColumn('users', 'app_version');
        $hasCode = Schema::hasColumn('users', 'app_version_code');
        $hasUpdated = Schema::hasColumn('users', 'app_version_updated_at');
        $hasDevice = Schema::hasColumn('users', 'last_device_name');

        $base = DB::table('users')->where('deleted_at', 0)->whereNotIn('role_id', [1, 2]);

        $counts = [];
        $unknownCount = 0;
        $totalUsers = (clone $base)->count();
        if ($hasVersion) {
            $unknownCount = (clone $base)
                ->where(function ($q) {
                    $q->whereNull('app_version')->orWhere('app_version', '');
                })
                ->count();
            $counts = (clone $base)
                ->whereNotNull('app_version')
                ->where('app_version', '!=', '')
                ->select('app_version')
                ->selectRaw('COUNT(*) as cnt')
                ->groupBy('app_version')
                ->orderByDesc('cnt')
                ->get();
        } else {
            $unknownCount = $totalUsers;
        }

        $query = clone $base;
        $query->leftJoin('roles', 'roles.id', '=', 'users.role_id');
        $select = [
            'users.id',
            'users.role_id',
            'users.first_name',
            'users.last_name',
            'users.outlet_name',
            'users.mobile_number',
            'users.status',
            'roles.role_name',
        ];
        if ($hasVersion) {
            $select[] = 'users.app_version';
        }
        if ($hasCode) {
            $select[] = 'users.app_version_code';
        }
        if ($hasUpdated) {
            $select[] = 'users.app_version_updated_at';
        }
        if ($hasDevice) {
            $select[] = 'users.last_device_name';
        }
        $query->select($select);

        if ($filters['role_id'] > 0) {
            $query->where('users.role_id', $filters['role_id']);
        }
        if ($filters['keyword'] !== '') {
            $kw = $filters['keyword'];
            $userIdFromCode = Common::findUserIdByCode($kw);
            if ($userIdFromCode) {
                $query->where('users.id', $userIdFromCode);
            } else {
                $query->where(function ($q) use ($kw) {
                    $q->where('users.mobile_number', 'LIKE', '%'.$kw.'%')
                        ->orWhere('users.first_name', 'LIKE', '%'.$kw.'%')
                        ->orWhere('users.last_name', 'LIKE', '%'.$kw.'%')
                        ->orWhere('users.outlet_name', 'LIKE', '%'.$kw.'%');
                    if (ctype_digit($kw)) {
                        $q->orWhere('users.id', (int) $kw);
                    }
                });
            }
        }
        if ($hasVersion) {
            if ($filters['app_version'] === 'unknown') {
                $query->where(function ($q) {
                    $q->whereNull('users.app_version')->orWhere('users.app_version', '');
                });
            } elseif ($filters['app_version'] !== 'all') {
                $query->where('users.app_version', $filters['app_version']);
            }
        }

        if ($hasUpdated) {
            $query->orderByRaw('users.app_version_updated_at IS NULL, users.app_version_updated_at DESC');
        } else {
            $query->orderByDesc('users.id');
        }

        $users = $query->paginate(40)->withQueryString();
        $roleSeqMap = Common::getUserRoleSequencesForIds($users->pluck('id')->all());

        $roles = DB::table('roles')->whereNotIn('id', [1, 2])->where('status', 1)->orderBy('id')->get(['id', 'role_name']);

        return view('admin.extras.app-versions', [
            'users' => $users,
            'filters' => $filters,
            'counts' => $counts,
            'unknownCount' => $unknownCount,
            'totalUsers' => $totalUsers,
            'roles' => $roles,
            'roleSeqMap' => $roleSeqMap,
            'hasVersion' => $hasVersion,
        ]);
    }
}
