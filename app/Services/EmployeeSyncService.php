<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Models\WashEmployee;

class EmployeeSyncService
{
    public static function positionRoleDepartmentMap(): array
    {
        return [
            // Layanan Internet & Jaringan (dsBilling)
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'field-technician', 'position' => 'Teknisi Lapangan',  'department' => 'Teknis & Jaringan', 'role_label' => 'Teknisi Lapangan'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'field-leader',     'position' => 'NOC / Monitoring',   'department' => 'Teknis & Jaringan', 'role_label' => 'Leader Jaringan / NOC'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Customer Service',   'department' => 'Layanan Pelanggan', 'role_label' => 'Customer Service & Billing'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Kasir Billing',      'department' => 'Keuangan & Billing','role_label' => 'Finance / Kasir Billing'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Marketing Internet', 'department' => 'Penjualan & Kemitraan', 'role_label' => 'Marketing & Kemitraan'],

            // MStore GTWash
            ['group' => 'MStore GTWash', 'role' => 'atk-cashier',      'position' => 'Kasir Toko',       'department' => 'ATK',          'role_label' => 'Kasir Toko'],
            ['group' => 'MStore GTWash', 'role' => 'wash-operator',    'position' => 'Operator Cuci',     'department' => 'Wash',         'role_label' => 'Operator Cuci'],
            ['group' => 'MStore GTWash', 'role' => 'warehouse-staff',  'position' => 'Staff Gudang',      'department' => 'Operasional',  'role_label' => 'Staff Gudang'],
            ['group' => 'MStore GTWash', 'role' => 'finance',          'position' => 'Admin & Keuangan',  'department' => 'Administrasi', 'role_label' => 'Finance / Admin Keuangan'],

            // Kantor & Manajemen (HRD & Manajerial)
            ['group' => 'Kantor & Manajemen', 'role' => 'supervisor',     'position' => 'Staff HRD',                 'department' => 'HRD',               'role_label' => 'Staff HRD / Personalia'],
            ['group' => 'Kantor & Manajemen', 'role' => 'manager',        'position' => 'HRD Manager',               'department' => 'HRD',               'role_label' => 'HRD Manager'],
            ['group' => 'Kantor & Manajemen', 'role' => 'supervisor',     'position' => 'HRD',                       'department' => 'HRD',               'role_label' => 'Staff HRD'],
            ['group' => 'Kantor & Manajemen', 'role' => 'supervisor',     'position' => 'Staff Personalia',          'department' => 'HRD',               'role_label' => 'Staff HRD / Personalia'],
            ['group' => 'Kantor & Manajemen', 'role' => 'supervisor',     'position' => 'Supervisor Operasional',    'department' => 'Operasional',       'role_label' => 'Supervisor Operasional'],
            ['group' => 'Kantor & Manajemen', 'role' => 'manager',        'position' => 'Manager Operasional',       'department' => 'Manajemen',         'role_label' => 'Manager'],
            ['group' => 'Kantor & Manajemen', 'role' => 'manager',        'position' => 'Manager',                   'department' => 'Manajemen',         'role_label' => 'Manager'],
            ['group' => 'Kantor & Manajemen', 'role' => 'manager',        'position' => 'Direktur',                  'department' => 'Manajemen',         'role_label' => 'Manager'],

            // Legacy & Backward-compatible mappings
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'field-leader',     'position' => 'NOC / Monitoring Jaringan', 'department' => 'Teknis & Jaringan', 'role_label' => 'Leader Jaringan / NOC'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'field-leader',     'position' => 'Koordinator Jaringan',       'department' => 'Teknis & Jaringan', 'role_label' => 'Leader Jaringan'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Customer Service & Helpdesk','department' => 'Layanan Pelanggan', 'role_label' => 'Customer Service'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Kasir Loket Billing',       'department' => 'Keuangan & Billing','role_label' => 'Finance / Kasir Billing'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Kolektor Tagihan Lapangan',  'department' => 'Keuangan & Billing','role_label' => 'Kolektor'],
            ['group' => 'Layanan Internet & Jaringan', 'role' => 'finance',          'position' => 'Sales / Marketing Internet', 'department' => 'Penjualan & Kemitraan', 'role_label' => 'Sales'],
            ['group' => 'MStore GTWash', 'role' => 'atk-cashier',      'position' => 'Kasir POS ATK',             'department' => 'ATK',               'role_label' => 'Kasir POS ATK'],
            ['group' => 'MStore GTWash', 'role' => 'atk-cashier',      'position' => 'Kasir ATK',                 'department' => 'ATK',               'role_label' => 'Kasir ATK'],
            ['group' => 'MStore GTWash', 'role' => 'wash-cashier',     'position' => 'Kasir POS Wash',            'department' => 'Wash',              'role_label' => 'Kasir POS Wash'],
            ['group' => 'MStore GTWash', 'role' => 'wash-cashier',     'position' => 'Kasir Wash',                'department' => 'Wash',              'role_label' => 'Kasir Wash'],
            ['group' => 'MStore GTWash', 'role' => 'wash-operator',    'position' => 'Operator Wash',             'department' => 'Wash',              'role_label' => 'Operator Wash'],
            ['group' => 'MStore GTWash', 'role' => 'warehouse-staff',  'position' => 'Staff Gudang & Logistik',   'department' => 'Operasional',       'role_label' => 'Staff Gudang'],
            ['group' => 'MStore GTWash', 'role' => 'finance',          'position' => 'Keuangan / Finance',        'department' => 'Keuangan',          'role_label' => 'Finance / Admin Keuangan'],
            ['group' => 'MStore GTWash', 'role' => 'finance',          'position' => 'Keuangan',                  'department' => 'Keuangan',          'role_label' => 'Finance / Admin Keuangan'],
            ['group' => 'MStore GTWash', 'role' => 'finance',          'position' => 'Administrasi Kantor',       'department' => 'Administrasi',      'role_label' => 'Finance / Admin Keuangan'],
            ['group' => 'MStore GTWash', 'role' => 'finance',          'position' => 'Administrasi',              'department' => 'Administrasi',      'role_label' => 'Finance / Admin Keuangan'],
        ];
    }

    public static function groupedPositions(): array
    {
        $builtIn = [
            'Kantor & Manajemen' => [
                'Staff HRD',
                'HRD Manager',
                'Supervisor Operasional',
                'Manager Operasional',
            ],
            'Layanan Internet & Jaringan' => [
                'Teknisi Lapangan',
                'NOC / Monitoring',
                'Customer Service',
                'Kasir Billing',
                'Marketing Internet',
            ],
            'MStore GTWash' => [
                'Kasir Toko',
                'Operator Cuci',
                'Staff Gudang',
                'Admin & Keuangan',
            ],
        ];

        try {
            $existingCustom = Employee::query()
                ->whereNotNull('position')
                ->where('position', '!=', '')
                ->distinct()
                ->pluck('position')
                ->all();

            $allStandard = [];
            foreach ($builtIn as $items) {
                foreach ($items as $item) {
                    $allStandard[strtolower(trim($item))] = true;
                }
            }

            $customList = [];
            foreach ($existingCustom as $pos) {
                $posTrim = trim($pos);
                if ($posTrim !== '' && ! isset($allStandard[strtolower($posTrim)])) {
                    $customList[] = $posTrim;
                }
            }

            if (! empty($customList)) {
                $builtIn['Jabatan Lainnya'] = array_values(array_unique($customList));
            }
        } catch (\Throwable $e) {}

        return $builtIn;
    }

    public static function allPositions(): array
    {
        $positions = collect(self::positionRoleDepartmentMap())
            ->pluck('position')
            ->unique()
            ->values()
            ->all();

        try {
            $existing = Employee::query()
                ->whereNotNull('position')
                ->where('position', '!=', '')
                ->distinct()
                ->pluck('position')
                ->all();

            foreach ($existing as $p) {
                $pTrim = trim($p);
                if ($pTrim !== '' && ! in_array($pTrim, $positions, true)) {
                    $positions[] = $pTrim;
                }
            }
        } catch (\Throwable $e) {}

        return array_values(array_unique($positions));
    }

    public static function allDepartments(): array
    {
        $depts = [
            'HRD',
            'Manajemen',
            'Teknis & Jaringan',
            'Layanan Pelanggan',
            'Keuangan & Billing',
            'Penjualan & Kemitraan',
            'ATK',
            'Wash',
            'Operasional',
            'Keuangan',
            'Administrasi',
        ];

        try {
            $existingDepts = Employee::query()
                ->whereNotNull('department')
                ->where('department', '!=', '')
                ->distinct()
                ->pluck('department')
                ->all();

            foreach ($existingDepts as $d) {
                $dTrim = trim($d);
                if ($dTrim !== '' && ! in_array($dTrim, $depts, true)) {
                    $depts[] = $dTrim;
                }
            }
        } catch (\Throwable $e) {}

        return array_values(array_unique($depts));
    }

    public static function employeeRolesQuery(?int $includeRoleId = null)
    {
        $excludedRoles = [
            'customer',
            'pelanggan',
            'partner',
            'mitra',
            'reseller',
        ];

        return Role::query()
            ->where(function ($q) use ($excludedRoles, $includeRoleId) {
                $q->whereNotIn('name', $excludedRoles);
                if ($includeRoleId) {
                    $q->orWhere('id', $includeRoleId);
                }
            })
            ->orderBy('label');
    }

    public function positionFromRole(?string $roleName): ?string
    {
        if ($roleName === null) {
            return null;
        }
        $roleNameLower = strtolower(trim($roleName));
        foreach (self::positionRoleDepartmentMap() as $item) {
            if (strtolower($item['role']) === $roleNameLower) {
                return $item['position'];
            }
        }

        return null;
    }

    public function roleNameFromPosition(?string $position): ?string
    {
        if ($position === null || trim($position) === '') {
            return null;
        }
        $posLower = strtolower(trim($position));
        foreach (self::positionRoleDepartmentMap() as $item) {
            if (strtolower($item['position']) === $posLower) {
                return $item['role'];
            }
        }

        if (str_contains($posLower, 'hrd manager') || str_contains($posLower, 'direktur') || str_contains($posLower, 'manager')) {
            return 'manager';
        }
        if (str_contains($posLower, 'hrd') || str_contains($posLower, 'personalia') || str_contains($posLower, 'supervisor') || str_contains($posLower, 'leader')) {
            return 'supervisor';
        }
        if (str_contains($posLower, 'teknisi') || str_contains($posLower, 'technician')) {
            return 'field-technician';
        }
        if (str_contains($posLower, 'kasir') || str_contains($posLower, 'cashier')) {
            return 'atk-cashier';
        }

        return null;
    }

    public function departmentFromPosition(?string $position): string
    {
        if ($position === null || trim($position) === '') {
            return 'Operasional';
        }
        $posLower = strtolower(trim($position));
        foreach (self::positionRoleDepartmentMap() as $item) {
            if (strtolower($item['position']) === $posLower) {
                return $item['department'];
            }
        }

        if (str_contains($posLower, 'hrd') || str_contains($posLower, 'personalia') || str_contains($posLower, 'human resource')) {
            return 'HRD';
        }
        if (str_contains($posLower, 'manajer') || str_contains($posLower, 'manager') || str_contains($posLower, 'direktur')) {
            return 'Manajemen';
        }

        return 'Operasional';
    }

    public function syncFromUser(User $user, bool $allowCreate = false): void
    {
        if (! $this->shouldSyncUser($user)) {
            return;
        }

        $employee = $this->findEmployeeForUser($user);
        if (! $employee) {
            if (! $allowCreate) {
                return;
            }
            $employee = new Employee;
        }
        $employee->user_id = $user->id;

        $employee->full_name = $user->name;
        $employee->phone = $user->phone ?: ($employee->phone ?: '-');
        $employee->email = $user->email ?: ($employee->email ?: 'user-'.$user->id.'@mstore.local');
        $mappedPosition = $this->positionFromRole($user->role?->name);
        $employee->position = $mappedPosition ?: ($user->role?->label ?: ($employee->position ?: 'Karyawan'));
        $employee->department = $this->departmentFromRole($user->role?->name);
        


        $isExemptRole = in_array(strtolower((string) ($user->role?->name ?? '')), ['super-admin', 'admin', 'direktur', 'manager'], true);

        if (! $employee->exists) {
            $employee->date_of_birth = now()->subYears(20)->format('Y-m-d');
            $employee->gender = 'Laki-laki';
            $employee->address = '-';
            $employee->nik = 'AUTO-'.$user->id;
            $employee->join_date = optional($user->created_at)->format('Y-m-d') ?: now()->format('Y-m-d');
            $employee->employment_status = 'Tetap';
            $employee->is_attendance_required = ! $isExemptRole;
        } else {
            $employee->date_of_birth = $employee->date_of_birth ?: now()->subYears(20)->format('Y-m-d');
            $employee->gender = $employee->gender ?: 'Laki-laki';
            $employee->address = $employee->address ?: '-';
            $employee->nik = $employee->nik ?: 'AUTO-'.$user->id;
            $employee->join_date = $employee->join_date ?: (optional($user->created_at)->format('Y-m-d') ?: now()->format('Y-m-d'));
            $employee->employment_status = $employee->employment_status ?: 'Tetap';
            if ($employee->is_attendance_required === null) {
                $employee->is_attendance_required = ! $isExemptRole;
            }
        }

        $employee->save();
        $this->cleanupDuplicateEmployeesByUserId($user->id);
        $this->cleanupDuplicateEmployeesByName($employee->full_name);
        $this->syncWashEmployeeFromUser($user);
    }

    public function syncWashEmployeeFromUser(User $user): void
    {
        $roleName = strtolower((string) ($user->role?->name ?? ''));
        $isKaryawanWash = $roleName === strtolower('wash-operator');
        $isActive = (bool) $user->is_active;

        try {
            $washEmployee = WashEmployee::query()->where('user_id', $user->id)->first();
            if ($isKaryawanWash && $isActive) {
                if (! $washEmployee) {
                    WashEmployee::query()->create([
                        'user_id' => $user->id,
                        'name' => $user->name,
                        'phone' => $user->phone ?: '-',
                        'status' => 'active',
                    ]);
                } else {
                    $updates = [];
                    if ($washEmployee->status !== 'active') {
                        $updates['status'] = 'active';
                    }
                    $trimmedName = trim((string) $washEmployee->name);
                    if ($trimmedName === '' && trim((string) $user->name) !== '') {
                        $updates['name'] = $user->name;
                    }
                    if (! empty($updates)) {
                        $washEmployee->update($updates);
                    }
                }
            } elseif ($washEmployee) {
                if (! $isActive && $washEmployee->status === 'active') {
                    $washEmployee->update(['status' => 'inactive']);
                } elseif (! $isKaryawanWash && $washEmployee->status === 'active') {
                    $washEmployee->update(['status' => 'inactive']);
                }
            }
        } catch (\Throwable) {
        }
    }

    public function unlinkUser(int $userId): void
    {
        Employee::query()->where('user_id', $userId)->update(['user_id' => null]);
    }

    public function syncFromWashEmployee(WashEmployee $washEmployee): void
    {
        $employee = $this->findEmployeeForWashEmployee($washEmployee) ?? new Employee;

        if (! $employee->exists) {
            $employee->date_of_birth = now()->subYears(20)->format('Y-m-d');
            $employee->gender = 'Laki-laki';
            $employee->address = '-';
            $employee->nik = 'WASH-'.$washEmployee->id;
            $employee->join_date = now()->format('Y-m-d');
            $employee->employment_status = 'Tetap';
        }

        $employee->wash_employee_id = $washEmployee->id;
        $employee->user_id = $washEmployee->user_id ?: $employee->user_id;
        $employee->full_name = $washEmployee->name ?: $employee->full_name;
        $employee->phone = $washEmployee->phone ?: ($employee->phone ?: '-');
        $employee->email = $employee->email ?: (optional($washEmployee->user)->email ?: 'wash-'.$washEmployee->id.'@mstore.local');
        if (! $employee->position || $employee->position === 'Karyawan Wash') {
            $employee->position = 'Operator Wash';
        }
        $employee->department = 'Wash';
        $employee->save();

        // Final cleanup to ensure no duplicates for this wash_employee_id or user_id or name
        $this->cleanupDuplicateEmployeesByWashEmployeeId($washEmployee->id);
        if ($employee->user_id) {
            $this->cleanupDuplicateEmployeesByUserId($employee->user_id);
        }
        $this->cleanupDuplicateEmployeesByName($employee->full_name);
    }

    private function cleanupDuplicateEmployeesByName(string $name): void
    {
        $items = Employee::query()
            ->whereRaw('LOWER(TRIM(full_name)) = ?', [strtolower(trim($name))])
            ->orderBy('id')
            ->get();

        if ($items->count() <= 1) {
            return;
        }

        $keeper = $items->sortByDesc(fn (Employee $employee) => $this->employeeQualityScore($employee))->first();
        foreach ($items as $item) {
            if ($item->id === $keeper->id) {
                continue;
            }

            if (! $keeper->user_id && $item->user_id) {
                $keeper->user_id = $item->user_id;
            }
            if (! $keeper->wash_employee_id && $item->wash_employee_id) {
                $keeper->wash_employee_id = $item->wash_employee_id;
            }
            if (($keeper->phone === null || $keeper->phone === '' || $keeper->phone === '-') && $item->phone && $item->phone !== '-') {
                $keeper->phone = $item->phone;
            }
            if (($keeper->address === null || trim((string) $keeper->address) === '' || trim((string) $keeper->address) === '-') && $item->address && trim((string) $item->address) !== '-') {
                $keeper->address = $item->address;
            }
            if (($keeper->nik === null || trim((string) $keeper->nik) === '' || str_starts_with((string) $keeper->nik, 'AUTO-') || str_starts_with((string) $keeper->nik, 'WASH-')) && $item->nik && ! str_starts_with((string) $item->nik, 'AUTO-') && ! str_starts_with((string) $item->nik, 'WASH-')) {
                $keeper->nik = $item->nik;
            }
            if (($keeper->email === null || trim((string) $keeper->email) === '') && $item->email) {
                $keeper->email = $item->email;
            }
            if (($keeper->position === null || trim((string) $keeper->position) === '' || trim((string) $keeper->position) === 'Karyawan') && $item->position) {
                $keeper->position = $item->position;
            }
            if (($keeper->department === null || trim((string) $keeper->department) === '' || trim((string) $keeper->department) === 'Operasional') && $item->department) {
                $keeper->department = $item->department;
            }
        }

        $keeper->save();
        Employee::query()
            ->whereRaw('LOWER(TRIM(full_name)) = ?', [strtolower(trim($name))])
            ->where('id', '!=', $keeper->id)
            ->delete();
    }

    public function unlinkWashEmployee(int $washEmployeeId): void
    {
        Employee::query()->where('wash_employee_id', $washEmployeeId)->update(['wash_employee_id' => null]);
    }

    public function shouldSyncUser(User $user): bool
    {
        $roleName = strtolower((string) ($user->role?->name ?? ''));
        if ($roleName === '') {
            return false;
        }

        return in_array($roleName, $this->allowedRoles(), true);
    }

    public function allowedRoles(): array
    {
        $excludedRoles = [
            'customer',
            'pelanggan',
            'partner',
            'mitra',
            'reseller',
            'noc-operator',
            'noc-legacy',
            'noc',
            'field-leader',
            'field-technician',
            'technician',
            'super-admin',
            'superadmin',
            'owner',
            'direktur',
            'investor',
            'auditor',
            'vendor',
        ];

        return Role::query()
            ->whereNotIn('name', $excludedRoles)
            ->pluck('name')
            ->map(fn ($name) => strtolower((string) $name))
            ->filter()
            ->unique()
            ->values()
            ->toArray();
    }

    public function departmentFromRole(?string $roleName): string
    {
        if ($roleName === null) {
            return 'Operasional';
        }
        $roleNameLower = strtolower(trim($roleName));
        foreach (self::positionRoleDepartmentMap() as $item) {
            if (strtolower($item['role']) === $roleNameLower) {
                return $item['department'];
            }
        }

        return match ($roleNameLower) {
            'reseller', 'owner-pendiri' => 'Operasional',
            default => 'Operasional',
        };
    }

    public function syncFromEmployee(Employee $employee, bool $respectExplicitRole = false): void
    {
        if ($respectExplicitRole || empty($employee->user_id)) {
            return;
        }

        $user = User::query()->with('role')->find($employee->user_id);
        if (! $user || $user->isSuperAdmin()) {
            return;
        }

        $roleName = $this->roleNameFromPosition($employee->position);
        if ($roleName !== null) {
            $role = \App\Models\Role::query()->where('name', $roleName)->first();
            if ($role && (string) $user->role_id !== (string) $role->id) {
                $user->role_id = $role->id;
                $user->save();
            }
        }
    }

    private function findEmployeeForUser(User $user): ?Employee
    {
        $byUserId = Employee::query()->where('user_id', $user->id)->orderByDesc('updated_at')->first();
        if ($byUserId) {
            return $byUserId;
        }

        $washEmployeeId = WashEmployee::query()
            ->where('user_id', $user->id)
            ->value('id');
        if ($washEmployeeId) {
            $byWashEmployee = Employee::query()->where('wash_employee_id', $washEmployeeId)->first();
            if ($byWashEmployee) {
                return $byWashEmployee;
            }
        }

        $email = strtolower(trim((string) $user->email));
        if ($email !== '') {
            $byEmail = Employee::query()
                ->whereNull('user_id')
                ->whereRaw('LOWER(email) = ?', [$email])
                ->orderByDesc('updated_at')
                ->first();
            if ($byEmail) {
                return $byEmail;
            }
        }

        $name = strtolower(trim((string) $user->name));
        if ($name !== '') {
            $byName = Employee::query()
                ->whereNull('user_id')
                ->whereNull('wash_employee_id')
                ->whereRaw('LOWER(TRIM(full_name)) = ?', [$name])
                ->orderByDesc('updated_at')
                ->first();
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }

    private function findEmployeeForWashEmployee(WashEmployee $washEmployee): ?Employee
    {
        $byWashId = Employee::query()->where('wash_employee_id', $washEmployee->id)->orderByDesc('updated_at')->first();
        if ($byWashId) {
            return $byWashId;
        }

        if ($washEmployee->user_id) {
            $byUserId = Employee::query()->where('user_id', $washEmployee->user_id)->orderByDesc('updated_at')->first();
            if ($byUserId) {
                return $byUserId;
            }
        }

        $name = strtolower(trim((string) $washEmployee->name));
        if ($name !== '') {
            $byName = Employee::query()
                ->whereNull('wash_employee_id')
                ->whereNull('user_id')
                ->whereRaw('LOWER(TRIM(full_name)) = ?', [$name])
                ->orderByDesc('updated_at')
                ->first();
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }

    private function cleanupDuplicateEmployeesByUserId(int $userId): void
    {
        $items = Employee::query()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get();

        if ($items->count() <= 1) {
            return;
        }

        $keeper = $items->sortByDesc(fn (Employee $employee) => $this->employeeQualityScore($employee))->first();
        foreach ($items as $item) {
            if ($item->id === $keeper->id) {
                continue;
            }

            if (! $keeper->wash_employee_id && $item->wash_employee_id) {
                $keeper->wash_employee_id = $item->wash_employee_id;
            }
            if (($keeper->phone === null || $keeper->phone === '' || $keeper->phone === '-') && $item->phone && $item->phone !== '-') {
                $keeper->phone = $item->phone;
            }
            if (($keeper->address === null || trim((string) $keeper->address) === '' || trim((string) $keeper->address) === '-') && $item->address && trim((string) $item->address) !== '-') {
                $keeper->address = $item->address;
            }
            if (($keeper->nik === null || trim((string) $keeper->nik) === '' || str_starts_with((string) $keeper->nik, 'AUTO-')) && $item->nik && ! str_starts_with((string) $item->nik, 'AUTO-')) {
                $keeper->nik = $item->nik;
            }
            if (($keeper->email === null || trim((string) $keeper->email) === '') && $item->email) {
                $keeper->email = $item->email;
            }
            if (($keeper->position === null || trim((string) $keeper->position) === '' || trim((string) $keeper->position) === 'Karyawan') && $item->position) {
                $keeper->position = $item->position;
            }
            if (($keeper->department === null || trim((string) $keeper->department) === '' || trim((string) $keeper->department) === 'Operasional') && $item->department) {
                $keeper->department = $item->department;
            }
        }

        $keeper->save();
        Employee::query()
            ->where('user_id', $userId)
            ->where('id', '!=', $keeper->id)
            ->delete();
    }

    private function cleanupDuplicateEmployeesByWashEmployeeId(int $washEmployeeId): void
    {
        $items = Employee::query()
            ->where('wash_employee_id', $washEmployeeId)
            ->orderBy('id')
            ->get();

        if ($items->count() <= 1) {
            return;
        }

        $keeper = $items->sortByDesc(fn (Employee $employee) => $this->employeeQualityScore($employee))->first();
        foreach ($items as $item) {
            if ($item->id === $keeper->id) {
                continue;
            }

            if (! $keeper->user_id && $item->user_id) {
                $keeper->user_id = $item->user_id;
            }
            if (($keeper->phone === null || $keeper->phone === '' || $keeper->phone === '-') && $item->phone && $item->phone !== '-') {
                $keeper->phone = $item->phone;
            }
            if (($keeper->address === null || trim((string) $keeper->address) === '' || trim((string) $keeper->address) === '-') && $item->address && trim((string) $item->address) !== '-') {
                $keeper->address = $item->address;
            }
            if (($keeper->nik === null || trim((string) $keeper->nik) === '' || str_starts_with((string) $keeper->nik, 'AUTO-') || str_starts_with((string) $keeper->nik, 'WASH-')) && $item->nik && ! str_starts_with((string) $item->nik, 'AUTO-') && ! str_starts_with((string) $item->nik, 'WASH-')) {
                $keeper->nik = $item->nik;
            }
            if (($keeper->email === null || trim((string) $keeper->email) === '') && $item->email) {
                $keeper->email = $item->email;
            }
            if (($keeper->position === null || trim((string) $keeper->position) === '' || trim((string) $keeper->position) === 'Karyawan') && $item->position) {
                $keeper->position = $item->position;
            }
            if (($keeper->department === null || trim((string) $keeper->department) === '' || trim((string) $keeper->department) === 'Operasional') && $item->department) {
                $keeper->department = $item->department;
            }
        }

        $keeper->save();
        Employee::query()
            ->where('wash_employee_id', $washEmployeeId)
            ->where('id', '!=', $keeper->id)
            ->delete();
    }

    public function ensureWashEmployeesFromUsers(): array
    {
        $result = ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'errors' => []];

        $roleIdKaryawanWash = Role::query()->where('name', 'wash-operator')->value('id');
        if (! $roleIdKaryawanWash) {
            $result['errors'][] = 'Role '.'wash-operator'.' tidak ditemukan';

            return $result;
        }

        $usersKaryawanWash = User::query()
            ->where('is_active', true)
            ->where('role_id', $roleIdKaryawanWash)
            ->get(['id', 'name', 'phone', 'email']);

        foreach ($usersKaryawanWash as $user) {
            try {
                $existing = WashEmployee::query()->where('user_id', $user->id)->first();
                if (! $existing) {
                    WashEmployee::query()->create([
                        'user_id' => $user->id,
                        'name' => $user->name,
                        'phone' => $user->phone ?: '-',
                        'status' => 'active',
                    ]);
                    $result['created']++;
                } else {
                    $needUpdate = false;
                    $updates = [];
                    if ($existing->status !== 'active') {
                        $updates['status'] = 'active';
                        $needUpdate = true;
                    }
                    $nameTrim = trim((string) $existing->name);
                    if ($nameTrim === '' && trim((string) $user->name) !== '') {
                        $updates['name'] = $user->name;
                        $needUpdate = true;
                    }
                    if ($needUpdate) {
                        $existing->update($updates);
                        $result['updated']++;
                    }
                }
            } catch (\Throwable $e) {
                $result['errors'][] = 'user_id='.$user->id.': '.get_class($e).': '.$e->getMessage();
            }
        }

        try {
            $toBeDeactivated = WashEmployee::query()
                ->whereNotNull('user_id')
                ->where('status', 'active')
                ->whereHas('user', function ($q) {
                    $q->where('is_active', false);
                });
            $countToDeactivate = $toBeDeactivated->count();
            if ($countToDeactivate > 0) {
                $toBeDeactivated->update(['status' => 'inactive']);
                $result['deactivated'] = $countToDeactivate;
            }
        } catch (\Throwable $e) {
            $result['errors'][] = 'deactivate: '.get_class($e).': '.$e->getMessage();
        }

        return $result;
    }

    public function getActiveWashEmployeesForDropdown()
    {
        return WashEmployee::query()
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere('status', '!=', 'inactive');
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function employeeQualityScore(Employee $employee): int
    {
        $score = 0;
        if ($employee->wash_employee_id) {
            $score += 100;
        }
        if ($employee->phone && $employee->phone !== '-') {
            $score += 20;
        }
        if ($employee->address && trim((string) $employee->address) !== '' && trim((string) $employee->address) !== '-') {
            $score += 15;
        }
        if ($employee->nik && ! str_starts_with((string) $employee->nik, 'AUTO-') && ! str_starts_with((string) $employee->nik, 'WASH-')) {
            $score += 20;
        }
        if ($employee->email && ! str_ends_with(strtolower((string) $employee->email), '@mstore.local')) {
            $score += 10;
        }
        $badPositions = ['karyawan', '', null];
        if ($employee->position && ! in_array(strtolower(trim((string) $employee->position)), $badPositions, true)) {
            $score += 5;
        }
        $score += (int) $employee->id / 1000;

        return $score;
    }

    /**
     * Kirim data karyawan ke aplikasi dsBilling (https://mstore.mstore.id/admin/employee).
     */
    public function syncToDsBilling(Employee $employee): array
    {
        $apiUrl = config('services.dsbilling.url', env('DSBILLING_API_URL', 'https://mstore.mstore.id/api/v1/employees/sync'));
        $apiToken = trim((string) (config('services.dsbilling.token') ?: env('DSBILLING_API_TOKEN', 'mstore-sync-secret-2026')));
        if ($apiToken === '' || $apiToken === 'mstore') {
            $apiToken = 'mstore-sync-secret-2026';
        }

        if (empty($apiUrl)) {
            return [
                'success' => false,
                'message' => 'URL API dsBilling belum dikonfigurasi di file .env (DSBILLING_API_URL).',
            ];
        }

        try {
            $payload = [
                'token' => $apiToken,
                'sync_token' => $apiToken,
                'api_token' => $apiToken,
                'nik' => $employee->nik,
                'name' => $employee->full_name,
                'position' => $employee->position,
                'department' => $employee->department,
                'phone' => $employee->phone,
                'email' => $employee->email,
                'join_date' => optional($employee->join_date)->format('Y-m-d') ?: now()->format('Y-m-d'),
                'base_salary' => $employee->base_salary ?: 0,
                'bank_name' => $employee->bank_name,
                'bank_account' => $employee->bank_account_number,
                'status' => 'active',
                'tenant' => 'mstore',
            ];

            $response = \Illuminate\Support\Facades\Http::timeout(10)
                ->withHeaders([
                    'X-DSBILLING-TOKEN' => $apiToken,
                    'X-MSTORE-TOKEN' => $apiToken,
                    'X-Tenant' => 'mstore',
                    'X-Forwarded-Host' => 'mstore.mstore.id',
                    'Authorization' => 'Bearer ' . $apiToken,
                    'Accept' => 'application/json',
                ])
                ->post($apiUrl, $payload);

            if ($response->successful()) {
                $data = $response->json();

                // Jika statusnya Pendaftar, ubah menjadi Tetap setelah berhasil disinkronkan
                if ($employee->employment_status === 'Pendaftar') {
                    $employee->employment_status = 'Tetap';
                    $employee->saveQuietly();
                }

                return [
                    'success' => true,
                    'message' => $data['message'] ?? "Data karyawan '{$employee->full_name}' berhasil disinkronkan ke dsBilling.",
                    'data' => $data,
                ];
            }

            $errorMessage = $response->json('message') ?? 'HTTP ' . $response->status() . ': ' . $response->body();

            return [
                'success' => false,
                'message' => 'Gagal sinkron ke dsBilling: ' . $errorMessage,
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Gagal menghubungi server dsBilling: ' . $e->getMessage(),
            ];
        }
    }
}
