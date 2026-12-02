@php
    $pullRedirect = $redirectTo ?? 'index';
    $serverToday = now()->toDateString();
    $serverYesterday = now()->subDay()->toDateString();
    $serverLast7Start = now()->subDays(6)->toDateString();
    $serverMonthStart = now()->startOfMonth()->toDateString();

    $rawStart = $defaultStartDate ?? ($start_date ?? ($startDate ?? ''));
    $rawEnd = $defaultEndDate ?? ($end_date ?? ($endDate ?? ''));

    $initStart = $rawStart instanceof \Carbon\Carbon ? $rawStart->toDateString() : trim((string) $rawStart);
    $initEnd = $rawEnd instanceof \Carbon\Carbon ? $rawEnd->toDateString() : trim((string) $rawEnd);

    if ($initStart === '') {
        $initStart = $serverToday;
    }
    if ($initEnd === '') {
        $initEnd = $initStart;
    }

    $pullEmployeeOptions = ($employeeOptions ?? \App\Models\User::query()
        ->with(['employee', 'role'])
        ->where('is_active', true)
        ->whereHas('role', fn ($q) => $q->whereNotIn('name', ['customer', 'pelanggan', 'partner', 'mitra', 'reseller']))
        ->orderBy('name')
        ->get())
        ->sortBy(function ($u) {
            $roleName = strtolower((string) ($u->role?->name ?? ''));
            $pos = strtolower((string) ($u->employee?->position ?? $u->job_title ?? ''));
            $isTech = in_array($roleName, ['field-technician', 'technician'], true) || str_contains($pos, 'teknisi');
            $label = strtolower((string) ($u->employee?->full_name ?? $u->name));

            return ($isTech ? '0_' : '1_') . $label;
        });

    $selectedPullUserId = (string) request('user_id', '');
@endphp

<div class="modal fade" id="pullDsBillingModal" tabindex="-1" aria-labelledby="pullDsBillingModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom px-4 py-3 bg-light rounded-top-4">
                <h5 class="modal-title fs-6 fw-bold text-body-emphasis d-flex align-items-center gap-2" id="pullDsBillingModalLabel">
                    <span class="rounded-2 bg-primary bg-opacity-10 text-primary p-1.5 d-inline-flex align-items-center justify-content-center">
                        <i class="fa-solid fa-cloud-arrow-down"></i>
                    </span>
                    <span>{{ __('Tarik Presensi dsBilling') }}</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form action="{{ route('attendance.pull_dsbilling') }}"
                  method="POST"
                  id="formPullDsBilling"
                  data-loading-delay="50"
                  data-loading-message="{{ __('Menarik data absensi dari server dsBilling...') }}">
                @csrf
                <input type="hidden" name="redirect_to" value="{{ $pullRedirect }}">

                <div class="modal-body p-4">
                    <p class="text-muted small mb-3">
                        {{ __('Tarik data absensi dari server dsBilling') }} (<code>mstore.mstore.id</code>) {{ __('berdasarkan rentang tanggal dan nama karyawan.') }}
                    </p>

                    {{-- Shortcut Cepat Rentang Tanggal --}}
                    <div class="mb-3">
                        <label class="form-label x-small fw-bold text-uppercase text-muted d-block mb-1.5">{{ __('Pilih Cepat Rentang') }}</label>
                        <div class="d-flex flex-wrap gap-1.5">
                            <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1 pull-date-preset" data-start="{{ $serverToday }}" data-end="{{ $serverToday }}">
                                {{ __('Hari Ini') }}
                            </button>
                            <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1 pull-date-preset" data-start="{{ $serverYesterday }}" data-end="{{ $serverYesterday }}">
                                {{ __('Kemarin') }}
                            </button>
                            <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1 pull-date-preset" data-start="{{ $serverLast7Start }}" data-end="{{ $serverToday }}">
                                {{ __('7 Hari Terakhir') }}
                            </button>
                            <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1 pull-date-preset" data-start="{{ $serverMonthStart }}" data-end="{{ $serverToday }}">
                                {{ __('Bulan Ini') }}
                            </button>
                        </div>
                    </div>

                    {{-- Dari Tanggal s/d Sampai Tanggal --}}
                    <div class="row g-2 mb-3">
                        <div class="col-12 col-sm-6">
                            <label for="pull_start_date" class="form-label small fw-bold text-muted mb-1">
                                {{ __('Dari Tanggal') }} <span class="text-danger">*</span>
                            </label>
                            <input type="date"
                                   name="start_date"
                                   id="pull_start_date"
                                   class="form-control form-control-sm"
                                   value="{{ $initStart }}"
                                   max="{{ $serverToday }}"
                                   required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label for="pull_end_date" class="form-label small fw-bold text-muted mb-1">
                                {{ __('Sampai Tanggal') }} <span class="text-danger">*</span>
                            </label>
                            <input type="date"
                                   name="end_date"
                                   id="pull_end_date"
                                   class="form-control form-control-sm"
                                   value="{{ $initEnd }}"
                                   max="{{ $serverToday }}"
                                   required>
                        </div>
                    </div>

                    {{-- Pilihan Nama Karyawan --}}
                    <div class="mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label for="pull_employee_filter" class="form-label small fw-bold text-muted mb-0">
                                {{ __('Nama Karyawan') }}
                            </label>
                            <span id="dsbillingEmpLoadingBadge" class="badge bg-info-subtle text-info-emphasis border border-info-subtle d-none" style="font-size: 0.7rem;">
                                <span class="spinner-border spinner-border-sm me-1" style="width: 0.65rem; height: 0.65rem;"></span>{{ __('Memuat daftar dsBilling...') }}
                            </span>
                        </div>
                        <select name="employee_filter" id="pull_employee_filter" class="form-select form-select-sm js-search-select-pull">
                            <option value="">{{ __('-- Semua Karyawan (Semua Data dsBilling) --') }}</option>
                            <optgroup label="{{ __('Karyawan & Teknisi MStore') }}">
                                @foreach($pullEmployeeOptions as $empUser)
                                    @php
                                        $empName = $empUser->employee?->full_name ?: $empUser->name;
                                        $empPos = $empUser->employee?->position ?: ($empUser->job_title ?: ($empUser->role?->label ?: __('Staff')));
                                        $empNik = (string) ($empUser->employee?->nik ?? '');
                                        $empEmail = strtolower((string) ($empUser->email ?: ($empUser->employee?->email ?? '')));
                                    @endphp
                                    <option value="user:{{ $empUser->id }}"
                                            data-name="{{ strtolower(trim($empName)) }}"
                                            data-nik="{{ trim($empNik) }}"
                                            data-email="{{ $empEmail }}"
                                            {{ $selectedPullUserId !== '' && $selectedPullUserId === (string) $empUser->id ? 'selected' : '' }}>
                                        {{ $empName }} ({{ $empPos }})
                                    </option>
                                @endforeach
                            </optgroup>
                            <optgroup label="{{ __('Karyawan Lainnya di dsBilling') }}" id="dsBillingExtraOptgroup" class="d-none"></optgroup>
                        </select>
                        <div class="form-text x-small text-muted mt-1">
                            {{ __('Biarkan "-- Semua Karyawan --" untuk menarik seluruh absensi di rentang tanggal tersebut, atau pilih karyawan tertentu.') }}
                        </div>
                    </div>
                </div>

                <div class="modal-footer bg-light border-top px-4 py-3 rounded-bottom-4">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">
                        {{ __('Batal') }}
                    </button>
                    <button type="submit" class="btn btn-primary btn-sm px-3 shadow-sm" id="btnSubmitPullDsBilling">
                        <i class="fa-solid fa-cloud-arrow-down me-1"></i>{{ __('Tarik Sekarang') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    let dsBillingEmployeesLoaded = false;

    function initPullDsBillingSelect2() {
        if (typeof jQuery !== 'undefined' && typeof jQuery.fn.select2 !== 'undefined') {
            const $select = jQuery('#pull_employee_filter');
            if ($select.length && !$select.hasClass('select2-hidden-accessible')) {
                $select.select2({
                    theme: 'bootstrap-5',
                    width: '100%',
                    dropdownParent: jQuery('#pullDsBillingModal')
                });
            }
        }
    }

    function loadExtraDsBillingEmployees() {
        if (dsBillingEmployeesLoaded) return;
        dsBillingEmployeesLoaded = true;

        const badge = document.getElementById('dsbillingEmpLoadingBadge');
        const selectEl = document.getElementById('pull_employee_filter');
        const extraGroup = document.getElementById('dsBillingExtraOptgroup');
        if (!selectEl || !extraGroup) return;

        if (badge) badge.classList.remove('d-none');

        fetch(@json(route('attendance.dsbilling_employees')), {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => res.ok ? res.json() : null)
        .then(data => {
            if (!data || !Array.isArray(data.employees) || data.employees.length === 0) return;

            const existingNiks = new Set();
            const existingEmails = new Set();
            const existingNames = new Set();

            selectEl.querySelectorAll('option[data-name]').forEach(opt => {
                const n = (opt.getAttribute('data-name') || '').trim().toLowerCase();
                const nik = (opt.getAttribute('data-nik') || '').trim();
                const email = (opt.getAttribute('data-email') || '').trim().toLowerCase();
                if (n) existingNames.add(n);
                if (nik && !nik.startsWith('AUTO-')) existingNiks.add(nik);
                if (email) existingEmails.add(email);
            });

            let addedCount = 0;
            data.employees.forEach(emp => {
                const name = (emp.name || '').trim();
                const nik = (emp.nik || '').trim();
                const email = (emp.email || '').trim().toLowerCase();

                if (!name && !nik) return;
                if ((nik && existingNiks.has(nik)) || (email && existingEmails.has(email)) || (name && existingNames.has(name.toLowerCase()))) {
                    return;
                }

                const payloadJson = JSON.stringify({
                    name: emp.name || '',
                    nik: emp.nik || '',
                    email: emp.email || '',
                    phone: emp.phone || ''
                });
                const encoded = btoa(unescape(encodeURIComponent(payloadJson)));

                const opt = document.createElement('option');
                opt.value = 'dsbilling:' + encoded;
                opt.textContent = name + (nik ? ' [dsBilling · ' + nik + ']' : ' [dsBilling]');
                extraGroup.appendChild(opt);
                addedCount++;
            });

            if (addedCount > 0) {
                extraGroup.classList.remove('d-none');
                if (typeof jQuery !== 'undefined' && jQuery(selectEl).hasClass('select2-hidden-accessible')) {
                    jQuery(selectEl).trigger('change.select2');
                }
            }
        })
        .catch(() => {})
        .finally(() => {
            if (badge) badge.classList.add('d-none');
        });
    }

    window.confirmPullDsBillingAttendance = function (defaultStart = '', defaultEnd = '') {
        const modalEl = document.getElementById('pullDsBillingModal');
        if (!modalEl) return;

        const startInput = document.getElementById('pull_start_date');
        const endInput = document.getElementById('pull_end_date');

        if (startInput && defaultStart) {
            startInput.value = defaultStart;
        }
        if (endInput) {
            if (defaultEnd) {
                endInput.value = defaultEnd;
            } else if (defaultStart) {
                endInput.value = defaultStart;
            }
        }

        if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        const modalEl = document.getElementById('pullDsBillingModal');
        const formEl = document.getElementById('formPullDsBilling');
        const startInput = document.getElementById('pull_start_date');
        const endInput = document.getElementById('pull_end_date');

        if (modalEl) {
            modalEl.addEventListener('shown.bs.modal', function () {
                initPullDsBillingSelect2();
                loadExtraDsBillingEmployees();
            });
        }

        document.querySelectorAll('.pull-date-preset').forEach(btn => {
            btn.addEventListener('click', function () {
                if (startInput) startInput.value = this.getAttribute('data-start') || '';
                if (endInput) endInput.value = this.getAttribute('data-end') || '';
                document.querySelectorAll('.pull-date-preset').forEach(b => b.classList.remove('active', 'btn-primary', 'text-white'));
                this.classList.add('active', 'btn-primary', 'text-white');
            });
        });

        if (formEl && startInput && endInput) {
            formEl.addEventListener('submit', function () {
                if (startInput.value && endInput.value && startInput.value > endInput.value) {
                    const tmp = startInput.value;
                    startInput.value = endInput.value;
                    endInput.value = tmp;
                }
            });
        }
    });
})();
</script>
@endpush
