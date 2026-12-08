var karyawanMap = new Map();
var isKaryawanExporting = false;

function escHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function getKaryawanStatusBadge(status) {
    const norm = String(status || '').toLowerCase();
    switch (norm) {
        case 'aktif':
            return '<span class="px-2.5 py-0.5 inline-flex text-xs leading-5 font-semibold rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">Aktif</span>';
        case 'probation':
            return '<span class="px-2.5 py-0.5 inline-flex text-xs leading-5 font-semibold rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">Probation</span>';
        case 'kontrak':
            return '<span class="px-2.5 py-0.5 inline-flex text-xs leading-5 font-semibold rounded-full bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300">Kontrak</span>';
        case 'nonaktif':
            return '<span class="px-2.5 py-0.5 inline-flex text-xs leading-5 font-semibold rounded-full bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300">Nonaktif</span>';
        default:
            return `<span class="px-2.5 py-0.5 inline-flex text-xs leading-5 font-semibold rounded-full bg-slate-100 text-slate-800 dark:bg-slate-700 dark:text-slate-300">${escHtml(norm || '-')}</span>`;
    }
}

function getContractBadge(label, state) {
    switch (state) {
        case 'expired':
            return `<span class="px-2 py-0.5 inline-flex text-[11px] font-semibold rounded-full bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300">${escHtml(label)}</span>`;
        case 'expiring':
            return `<span class="px-2 py-0.5 inline-flex text-[11px] font-semibold rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">${escHtml(label)}</span>`;
        case 'ok':
            return `<span class="px-2 py-0.5 inline-flex text-[11px] font-semibold rounded-full bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300">${escHtml(label)}</span>`;
        default:
            return `<span class="text-slate-500 dark:text-slate-400">${escHtml(label || '-')}</span>`;
    }
}

function formatRupiahPlain(amount) {
    const num = Number(amount || 0);
    return 'Rp ' + new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(num);
}

function initKaryawanPage() {
    if (document.getElementById('karyawan-table-body')) {
        loadKaryawan();
        loadJabatanOptions();
        loadDivisiOptions();
        loadAtasanOptions();
        loadJadwalKerjaOptions();
        loadKantorOptions();
        loadGolonganGajiOptions();

        const searchInput = document.getElementById('search-karyawan');
        if (searchInput && !searchInput.dataset.bound) {
            searchInput.dataset.bound = '1';
            searchInput.addEventListener('input', debounce(loadKaryawan, 400));
        }

        ['filter-status', 'filter-divisi', 'filter-kantor'].forEach(id => {
            const el = document.getElementById(id);
            if (el && !el.dataset.bound) {
                el.dataset.bound = '1';
                el.addEventListener('change', loadKaryawan);
            }
        });

        const saveBtn = document.getElementById('save-karyawan-btn');
        if (saveBtn && !saveBtn.dataset.bound) {
            saveBtn.dataset.bound = '1';
            saveBtn.addEventListener('click', saveKaryawan);
        }

        // Report modal filter auto-refresh
        const repSearch = document.getElementById('report-filter-search');
        if (repSearch && !repSearch.dataset.bound) {
            repSearch.dataset.bound = '1';
            repSearch.addEventListener('input', debounce(loadMasterReport, 400));
        }
        ['report-filter-divisi', 'report-filter-jabatan', 'report-filter-kantor', 'report-filter-status'].forEach(id => {
            const el = document.getElementById(id);
            if (el && !el.dataset.bound) {
                el.dataset.bound = '1';
                el.addEventListener('change', loadMasterReport);
            }
        });
    }

    const offboardingForm = document.getElementById('initiate-offboarding-form');
    if (offboardingForm && !offboardingForm.dataset.bound) {
        offboardingForm.dataset.bound = '1';
        offboardingForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const submitBtn = offboardingForm.querySelector('button[type="submit"]');
            if (submitBtn && submitBtn.disabled) return;
            if (submitBtn) submitBtn.disabled = true;

            const formData = new FormData(e.target);
            try {
                const response = await fetch(`${basePath}/api/hr/offboarding`, { method: 'POST', body: formData });
                const text = await response.text();
                let result;
                try {
                    result = JSON.parse(text);
                } catch (parseErr) {
                    throw new Error('Respons server tidak valid.');
                }
                if (response.ok && result.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil',
                        text: result.message,
                        confirmButtonColor: '#10B981',
                        timer: 2000,
                        timerProgressBar: true
                    });
                    closeModal('initiateOffboardingModal');
                    loadKaryawan();
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal',
                        text: result.message || 'Gagal memulai proses offboarding',
                        confirmButtonColor: '#EF4444'
                    });
                }
            } catch (error) {
                console.error(error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: error.message || 'Terjadi kesalahan saat memproses offboarding',
                    confirmButtonColor: '#EF4444'
                });
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }

    const probationForm = document.getElementById('probation-form');
    if (probationForm && !probationForm.dataset.bound) {
        probationForm.dataset.bound = '1';
        probationForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            const submitBtn = probationForm.querySelector('button[type="submit"]');
            if (submitBtn && submitBtn.disabled) return;
            if (submitBtn) submitBtn.disabled = true;

            const formData = new FormData(e.target);
            try {
                const response = await fetch(`${basePath}/api/hr/karyawan`, { method: 'POST', body: formData });
                const text = await response.text();
                let result;
                try {
                    result = JSON.parse(text);
                } catch (parseErr) {
                    throw new Error('Respons server tidak valid.');
                }
                if (response.ok && result.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil',
                        text: result.message,
                        confirmButtonColor: '#10B981',
                        timer: 2000,
                        timerProgressBar: true
                    });
                    closeModal('probationModal');
                    loadKaryawan();
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal',
                        text: result.message || 'Gagal menyimpan evaluasi probation',
                        confirmButtonColor: '#EF4444'
                    });
                }
            } catch (error) {
                console.error(error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: error.message || 'Terjadi kesalahan saat memproses evaluasi probation',
                    confirmButtonColor: '#EF4444'
                });
            } finally {
                if (submitBtn) submitBtn.disabled = false;
            }
        });
    }
}

function getActiveKaryawanFilters() {
    return {
        search: (document.getElementById('search-karyawan')?.value || '').trim(),
        status: document.getElementById('filter-status')?.value || '',
        divisi_id: document.getElementById('filter-divisi')?.value || '',
        kantor_id: document.getElementById('filter-kantor')?.value || ''
    };
}

function resetKaryawanFilters() {
    const searchEl = document.getElementById('search-karyawan');
    const statusEl = document.getElementById('filter-status');
    const divisiEl = document.getElementById('filter-divisi');
    const kantorEl = document.getElementById('filter-kantor');
    if (searchEl) searchEl.value = '';
    if (statusEl) statusEl.value = '';
    if (divisiEl) divisiEl.value = '';
    if (kantorEl) kantorEl.value = '';
    loadKaryawan();
}

function loadKaryawan() {
    const filters = getActiveKaryawanFilters();
    const tbody = document.getElementById('karyawan-table-body');
    if (!tbody) return;

    // Load stats
    fetch(`${basePath}/api/hr/karyawan?action=get_stats`)
        .then(response => response.json())
        .then(data => {
            if (data.success && data.data) {
                const statAktif = document.getElementById('stat-aktif');
                const statNonaktif = document.getElementById('stat-nonaktif');
                const statProbation = document.getElementById('stat-probation');
                const statKontrak = document.getElementById('stat-kontrak');
                const statTotal = document.getElementById('stat-total');
                if (statAktif) statAktif.textContent = data.data.aktif || 0;
                if (statNonaktif) statNonaktif.textContent = data.data.nonaktif || 0;
                if (statProbation) statProbation.textContent = data.data.probation || 0;
                if (statKontrak) statKontrak.textContent = data.data.kontrak || 0;
                if (statTotal) statTotal.textContent = data.data.total || 0;
            }
        })
        .catch(err => console.error('Stats error:', err));

    const params = new URLSearchParams();
    if (filters.search) params.set('search', filters.search);
    if (filters.status) params.set('status', filters.status);
    if (filters.divisi_id) params.set('divisi_id', filters.divisi_id);
    if (filters.kantor_id) params.set('kantor_id', filters.kantor_id);

    fetch(`${basePath}/api/hr/karyawan?${params.toString()}`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                tbody.innerHTML = '';
                if (!data.data || data.data.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">Tidak ada data karyawan sesuai filter.</td></tr>';
                    return;
                }
                karyawanMap.clear();
                data.data.forEach(item => {
                    const itemId = Number(item.id);
                    karyawanMap.set(itemId, item);
                    const badgeHtml = getKaryawanStatusBadge(item.status);

                    const row = `
                        <tr id="karyawan-${itemId}" class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors">
                            <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escHtml(item.nip)}</td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-gray-800 dark:text-gray-200">${escHtml(item.nama_lengkap)}</td>
                            <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                                <div class="font-medium text-gray-900 dark:text-white">${escHtml(item.nama_jabatan || '-')}</div>
                                <div class="text-xs text-gray-500 mb-1">${escHtml(item.nama_divisi || '-')} &bull; ${escHtml(item.nama_kantor || '-')}</div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300 mr-1" title="Golongan Gaji"><i class="bi bi-cash-coin mr-1"></i> ${escHtml(item.nama_golongan_gaji || '-')}</span>
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-blue-50 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300" title="Tanggal Masuk"><i class="bi bi-calendar-event mr-1"></i> ${escHtml(formatDate(item.tanggal_masuk))}</span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${escHtml(item.nama_jadwal || '-')}</td>
                            <td class="px-6 py-4 whitespace-nowrap text-center">${badgeHtml}</td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                <div class="flex justify-end gap-2">
                                    <button type="button" onclick="editKaryawan(${itemId})" class="p-1.5 bg-indigo-50 text-indigo-600 hover:bg-indigo-100 rounded-md transition-colors" title="Edit"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" onclick="deleteKaryawan(${itemId})" class="p-1.5 bg-red-50 text-red-600 hover:bg-red-100 rounded-md transition-colors" title="Hapus"><i class="bi bi-trash"></i></button>
                                ${item.status === 'aktif' || item.status === 'kontrak' ?
                            `<button type="button" onclick="initiateOffboardingById(${itemId})" class="p-1.5 bg-orange-50 text-orange-600 hover:bg-orange-100 rounded-md transition-colors" title="Mulai Offboarding"><i class="bi bi-person-dash"></i></button>`
                            : ''}
                                ${item.status === 'probation' ?
                            `<button type="button" onclick="evaluateProbationById(${itemId})" class="p-1.5 bg-blue-50 text-blue-600 hover:bg-blue-100 rounded-md transition-colors" title="Evaluasi Probation"><i class="bi bi-clipboard-check"></i></button>`
                            : ''}
                                ${item.latest_probation_evaluation_id ?
                            `<button type="button" onclick="cetakEvaluasiProbation(${Number(item.latest_probation_evaluation_id)})" class="p-1.5 bg-green-50 text-green-600 hover:bg-green-100 rounded-md transition-colors" title="Cetak Evaluasi"><i class="bi bi-printer"></i></button>`
                            : ''}
                                ${item.probation_history_count > 0 ?
                            `<button type="button" onclick="viewProbationHistoryById(${itemId})" class="p-1.5 bg-purple-50 text-purple-600 hover:bg-purple-100 rounded-md transition-colors" title="Riwayat Evaluasi"><i class="bi bi-clock-history"></i></button>`
                            : ''}
                                ${item.salary_history_count > 0 ?
                            `<button type="button" onclick="viewSalaryHistoryById(${itemId})" class="p-1.5 bg-teal-50 text-teal-600 hover:bg-teal-100 rounded-md transition-colors" title="Riwayat Gaji"><i class="bi bi-cash-stack"></i></button>`
                            : ''}
                                </div>
                            </td>
                        </tr>
                    `;
                    tbody.insertAdjacentHTML('beforeend', row);
                });
            } else {
                tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escHtml(data.message)}</td></tr>`;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = '<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">Terjadi kesalahan saat memuat data.</td></tr>';
        });
}

function applySelectPendingOrPrev(select, prev) {
    if (!select) return;
    const target = select.dataset.pendingValue !== undefined && select.dataset.pendingValue !== ''
        ? select.dataset.pendingValue
        : prev;
    if (target) {
        select.value = target;
    }
}

function setSelectValueSafe(selectId, value, fallbackLabel = null) {
    const select = document.getElementById(selectId);
    if (!select) return;
    const valStr = value !== null && value !== undefined ? String(value) : '';
    select.dataset.pendingValue = valStr;
    if (valStr !== '') {
        const hasOption = Array.from(select.options).some(opt => String(opt.value) === valStr);
        if (!hasOption && fallbackLabel) {
            select.insertAdjacentHTML('beforeend', `<option value="${escHtml(valStr)}">${escHtml(fallbackLabel)}</option>`);
        }
    }
    select.value = valStr;
}

function loadJabatanOptions() {
    fetch(`${basePath}/api/hr/jabatan`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('jabatan_id');
                if (select) {
                    const prev = select.value;
                    select.innerHTML = '<option value="">Pilih Jabatan</option>';
                    data.data.forEach(jabatan => {
                        select.insertAdjacentHTML('beforeend', `<option value="${jabatan.id}">${escHtml(jabatan.nama_jabatan)}</option>`);
                    });
                    applySelectPendingOrPrev(select, prev);
                }
                const repSelect = document.getElementById('report-filter-jabatan');
                if (repSelect) {
                    const prevRep = repSelect.value;
                    repSelect.innerHTML = '<option value="">Semua Jabatan</option>';
                    data.data.forEach(jabatan => {
                        repSelect.insertAdjacentHTML('beforeend', `<option value="${jabatan.id}">${escHtml(jabatan.nama_jabatan)}</option>`);
                    });
                    if (prevRep) repSelect.value = prevRep;
                }
            }
        })
        .catch(err => console.error('Load jabatan error:', err));
}

function loadAtasanOptions() {
    fetch(`${basePath}/api/hr/karyawan?status=aktif`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('atasan_id');
                if (select) {
                    const prev = select.value;
                    const pending = select.dataset.pendingValue;
                    select.innerHTML = '<option value="">Pilih Atasan</option>';
                    data.data.forEach(karyawan => {
                        select.insertAdjacentHTML('beforeend', `<option value="${karyawan.id}">${escHtml(karyawan.nama_lengkap)} - ${escHtml(karyawan.nama_jabatan || '')}</option>`);
                    });
                    const target = pending !== undefined && pending !== '' ? pending : prev;
                    if (target) {
                        const hasOpt = Array.from(select.options).some(opt => String(opt.value) === String(target));
                        if (!hasOpt && select.dataset.pendingLabel) {
                            select.insertAdjacentHTML('beforeend', `<option value="${escHtml(target)}">${escHtml(select.dataset.pendingLabel)}</option>`);
                        }
                        select.value = target;
                    }
                    const currentId = document.getElementById('karyawan-id')?.value;
                    syncAtasanSelfDisabled(currentId ? Number(currentId) : null);
                }
            }
        })
        .catch(err => console.error('Load atasan error:', err));
}

function initiateOffboardingById(id) {
    const item = karyawanMap.get(Number(id));
    initiateOffboarding(id, item ? item.nama_lengkap : '');
}

function evaluateProbationById(id) {
    const item = karyawanMap.get(Number(id));
    evaluateProbation(id, item ? item.nama_lengkap : '');
}

function viewProbationHistoryById(id) {
    const item = karyawanMap.get(Number(id));
    viewProbationHistory(id, item ? item.nama_lengkap : '');
}

function viewSalaryHistoryById(id) {
    const item = karyawanMap.get(Number(id));
    viewSalaryHistory(id, item ? item.nama_lengkap : '');
}

function initiateOffboarding(id, nama) {
    const form = document.getElementById('initiate-offboarding-form');
    if (form) form.reset();
    document.getElementById('offboarding_karyawan_id').value = id;
    document.getElementById('offboarding_karyawan_nama').textContent = nama;
    openModal('initiateOffboardingModal');
}

function evaluateProbation(id, nama) {
    const form = document.getElementById('probation-form');
    if (form) form.reset();
    document.getElementById('probation_karyawan_id').value = id;
    document.getElementById('probation_karyawan_nama').textContent = nama;
    openModal('probationModal');
}

function cetakEvaluasiProbation(id) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = `${basePath}/api/pdf`;
    form.target = '_blank';

    const params = { report: 'evaluasi-probation', id: id };
    params.csrf_token = getCsrfToken();
    for (const key in params) {
        const hiddenField = document.createElement('input');
        hiddenField.type = 'hidden';
        hiddenField.name = key;
        hiddenField.value = params[key];
        form.appendChild(hiddenField);
    }
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
}

async function viewProbationHistory(id, nama) {
    document.getElementById('history_karyawan_nama').textContent = nama;
    const thead = document.getElementById('probation-history-head');
    const tbody = document.getElementById('probation-history-body');

    thead.innerHTML = `
        <tr>
            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Tanggal</th>
            <th class="px-4 py-2 text-center text-xs font-medium text-gray-500 uppercase">Skor Teknis</th>
            <th class="px-4 py-2 text-center text-xs font-medium text-gray-500 uppercase">Skor Budaya</th>
            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Rekomendasi</th>
            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Penilai</th>
            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">Aksi</th>
        </tr>
    `;
    tbody.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-center text-gray-500">Memuat riwayat...</td></tr>';

    openModal('probationHistoryModal');

    const formData = new FormData();
    formData.append('action', 'get_probation_history');
    formData.append('karyawan_id', id);
    addCsrfToken(formData);

    try {
        const response = await fetch(`${basePath}/api/hr/karyawan`, { method: 'POST', body: formData });
        const result = await response.json();

        if (result.success && result.data.length > 0) {
            tbody.innerHTML = result.data.map(item => {
                let rekText = String(item.rekomendasi || '').replace(/_/g, ' ').toUpperCase();
                let rekClass = item.rekomendasi === 'angkat_tetap' ? 'text-green-600' : (item.rekomendasi === 'terminasi' ? 'text-red-600' : 'text-yellow-600');

                return `
                    <tr>
                        <td class="px-4 py-2 text-sm text-gray-900 dark:text-white">${escHtml(formatDate(item.tanggal_evaluasi))}</td>
                        <td class="px-4 py-2 text-sm text-center text-gray-900 dark:text-white">${escHtml(item.skor_teknis)}</td>
                        <td class="px-4 py-2 text-sm text-center text-gray-900 dark:text-white">${escHtml(item.skor_budaya)}</td>
                        <td class="px-4 py-2 text-sm font-medium ${rekClass}">${escHtml(rekText)}</td>
                        <td class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">${escHtml(item.nama_penilai || '-')}</td>
                        <td class="px-4 py-2 text-sm text-right">
                            <button type="button" onclick="cetakEvaluasiProbation(${Number(item.id)})" class="text-blue-600 hover:text-blue-900" title="Cetak PDF"><i class="bi bi-printer"></i></button>
                        </td>
                    </tr>
                `;
            }).join('');
        } else {
            tbody.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-center text-gray-500">Tidak ada riwayat evaluasi.</td></tr>';
        }
    } catch (error) {
        console.error(error);
        tbody.innerHTML = '<tr><td colspan="6" class="px-4 py-4 text-center text-red-500">Gagal memuat data.</td></tr>';
    }
}

async function viewSalaryHistory(id, nama) {
    document.getElementById('salary_history_karyawan_nama').textContent = nama;
    const thead = document.getElementById('salary-history-head');
    const tbody = document.getElementById('salary-history-body');

    thead.innerHTML = `
        <tr>
            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Tanggal</th>
            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">Gaji Lama</th>
            <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 uppercase">Gaji Baru</th>
            <th class="px-4 py-2 text-center text-xs font-medium text-gray-500 uppercase">Kenaikan</th>
            <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 uppercase">Keterangan</th>
        </tr>
    `;
    tbody.innerHTML = '<tr><td colspan="5" class="px-4 py-4 text-center text-gray-500">Memuat riwayat...</td></tr>';

    openModal('salaryHistoryModal');

    const formData = new FormData();
    formData.append('action', 'get_salary_history');
    formData.append('karyawan_id', id);
    addCsrfToken(formData);

    try {
        const response = await fetch(`${basePath}/api/hr/karyawan`, { method: 'POST', body: formData });
        const result = await response.json();

        if (result.success && result.data.length > 0) {
            tbody.innerHTML = result.data.map(item => {
                const diff = parseFloat(item.gaji_baru) - parseFloat(item.gaji_lama);
                const diffClass = diff >= 0 ? 'text-green-600' : 'text-red-600';
                const diffIcon = diff >= 0 ? 'bi-arrow-up' : 'bi-arrow-down';

                return `
                    <tr>
                        <td class="px-4 py-2 text-sm text-gray-900 dark:text-white">${escHtml(formatDate(item.tanggal_perubahan))}</td>
                        <td class="px-4 py-2 text-sm text-right text-gray-500 dark:text-gray-400">${formatCurrencyAccounting(item.gaji_lama)}</td>
                        <td class="px-4 py-2 text-sm text-right font-medium text-gray-900 dark:text-white">${formatCurrencyAccounting(item.gaji_baru)}</td>
                        <td class="px-4 py-2 text-sm text-center ${diffClass}">
                            <i class="bi ${diffIcon}"></i> ${formatCurrencyAccounting(diff)}
                        </td>
                        <td class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">${escHtml(item.keterangan || '-')}</td>
                    </tr>
                `;
            }).join('');
        } else {
            tbody.innerHTML = '<tr><td colspan="5" class="px-4 py-4 text-center text-gray-500">Tidak ada riwayat perubahan gaji.</td></tr>';
        }
    } catch (error) {
        console.error(error);
        tbody.innerHTML = '<tr><td colspan="5" class="px-4 py-4 text-center text-red-500">Gagal memuat data.</td></tr>';
    }
}

function loadDivisiOptions() {
    fetch(`${basePath}/api/hr/divisi`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('divisi_id');
                if (select) {
                    const prev = select.value;
                    select.innerHTML = '<option value="">Pilih Divisi</option>';
                    data.data.forEach(divisi => {
                        select.insertAdjacentHTML('beforeend', `<option value="${divisi.id}">${escHtml(divisi.nama_divisi)}</option>`);
                    });
                    applySelectPendingOrPrev(select, prev);
                }
                ['filter-divisi', 'report-filter-divisi'].forEach(filterId => {
                    const fEl = document.getElementById(filterId);
                    if (fEl) {
                        const prev = fEl.value;
                        fEl.innerHTML = '<option value="">Semua Divisi</option>';
                        data.data.forEach(divisi => {
                            fEl.insertAdjacentHTML('beforeend', `<option value="${divisi.id}">${escHtml(divisi.nama_divisi)}</option>`);
                        });
                        if (prev) fEl.value = prev;
                    }
                });
            }
        })
        .catch(err => console.error('Load divisi error:', err));
}

function loadJadwalKerjaOptions() {
    fetch(`${basePath}/api/hr/jadwal-kerja`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('jadwal_kerja_id');
                if (select) {
                    const prev = select.value;
                    select.innerHTML = '<option value="">Pilih Jadwal</option>';
                    data.data.forEach(jadwal => {
                        select.insertAdjacentHTML('beforeend', `<option value="${jadwal.id}">${escHtml(jadwal.nama_jadwal)} (${escHtml(jadwal.jam_masuk)} - ${escHtml(jadwal.jam_pulang)})</option>`);
                    });
                    applySelectPendingOrPrev(select, prev);
                }
            }
        })
        .catch(err => console.error('Load jadwal error:', err));
}

function loadKantorOptions() {
    fetch(`${basePath}/api/hr/kantor`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('kantor_id');
                if (select) {
                    const prev = select.value;
                    select.innerHTML = '<option value="">Pilih Kantor</option>';
                    data.data.forEach(kantor => {
                        select.insertAdjacentHTML('beforeend', `<option value="${kantor.id}">${escHtml(kantor.nama_kantor)} (${escHtml(kantor.jenis_kantor)})</option>`);
                    });
                    applySelectPendingOrPrev(select, prev);
                }
                ['filter-kantor', 'report-filter-kantor'].forEach(filterId => {
                    const fEl = document.getElementById(filterId);
                    if (fEl) {
                        const prev = fEl.value;
                        fEl.innerHTML = '<option value="">Semua Kantor</option>';
                        data.data.forEach(kantor => {
                            fEl.insertAdjacentHTML('beforeend', `<option value="${kantor.id}">${escHtml(kantor.nama_kantor)}</option>`);
                        });
                        if (prev) fEl.value = prev;
                    }
                });
            }
        })
        .catch(err => console.error('Load kantor error:', err));
}

function loadGolonganGajiOptions() {
    fetch(`${basePath}/api/hr/golongan-gaji`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('golongan_gaji_id');
                if (select) {
                    const prev = select.value;
                    select.innerHTML = '<option value="">Pilih Golongan Gaji</option>';
                    data.data.forEach(golongan => {
                        select.insertAdjacentHTML('beforeend', `<option value="${golongan.id}">${escHtml(golongan.nama_golongan)}</option>`);
                    });
                    applySelectPendingOrPrev(select, prev);
                }
            }
        })
        .catch(err => console.error('Load golongan gaji error:', err));
}

function loadAvailableUsers(karyawanId = null, userIdToSelect = null) {
    const url = `${basePath}/api/hr/karyawan?action=get_available_users&karyawan_id=${karyawanId || ''}`;

    fetch(url)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                const select = document.getElementById('user_id');
                if (select) {
                    const currentVal = select.value;
                    select.innerHTML = '<option value="">Belum Dihubungkan</option>';
                    data.data.forEach(user => {
                        const option = `<option value="${user.id}">${escHtml(user.username)} - ${escHtml(user.nama_lengkap || 'N/A')}</option>`;
                        select.insertAdjacentHTML('beforeend', option);
                    });
                    const targetVal = (userIdToSelect !== null && userIdToSelect !== '') ? String(userIdToSelect) : currentVal;
                    if (targetVal) {
                        select.value = targetVal;
                    }
                }
            }
        })
        .catch(error => {
            console.error('Failed to load available users:', error);
        });
}

function syncAtasanSelfDisabled(currentId = null) {
    const select = document.getElementById('atasan_id');
    if (!select) return;
    Array.from(select.options).forEach(opt => {
        opt.disabled = currentId !== null && opt.value !== '' && Number(opt.value) === Number(currentId);
    });
}

function openKaryawanModal(reset = true) {
    if (reset) {
        document.getElementById('karyawan-form').reset();
        document.getElementById('karyawan-id').value = '';
        document.getElementById('karyawan-action').value = 'save';
        document.getElementById('modal-title').innerHTML = '<i class="bi bi-person-plus-fill text-blue-500"></i> Tambah Karyawan';
        ['jabatan_id', 'atasan_id', 'divisi_id', 'kantor_id', 'golongan_gaji_id', 'jadwal_kerja_id', 'user_id'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                delete el.dataset.pendingValue;
                delete el.dataset.pendingLabel;
            }
        });
        syncAtasanSelfDisabled(null);

        const autoInfo = document.getElementById('user-auto-info');
        const selectWrapper = document.getElementById('user-select-wrapper');
        if (autoInfo) autoInfo.classList.remove('hidden');
        if (selectWrapper) selectWrapper.classList.add('hidden');
    }
    document.getElementById('karyawanModal').classList.remove('hidden');
}

function closeKaryawanModal() {
    document.getElementById('karyawanModal').classList.add('hidden');
}

function editKaryawan(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : karyawanMap.get(Number(idOrItem));
    if (!item) return;
    openKaryawanModal(false);
    document.getElementById('karyawan-id').value = item.id;
    document.getElementById('karyawan-action').value = 'save';
    document.getElementById('modal-title').innerHTML = '<i class="bi bi-pencil-square text-blue-500"></i> Edit Karyawan';
    document.getElementById('nip').value = item.nip || '';
    document.getElementById('nama_lengkap').value = item.nama_lengkap || '';

    setSelectValueSafe('jabatan_id', item.jabatan_id || '', item.nama_jabatan || null);
    syncAtasanSelfDisabled(item.id);
    const atasanEl = document.getElementById('atasan_id');
    if (atasanEl) {
        atasanEl.dataset.pendingLabel = item.nama_atasan || '';
    }
    setSelectValueSafe('atasan_id', item.atasan_id || '', item.nama_atasan || (item.atasan_id ? `Atasan #${item.atasan_id}` : null));
    setSelectValueSafe('divisi_id', item.divisi_id || '', item.nama_divisi || null);
    setSelectValueSafe('kantor_id', item.kantor_id || '', item.nama_kantor || null);
    setSelectValueSafe('golongan_gaji_id', item.golongan_gaji_id || '', item.nama_golongan_gaji || null);
    setSelectValueSafe('jadwal_kerja_id', item.jadwal_kerja_id || '', item.nama_jadwal || null);

    document.getElementById('tanggal_lahir').value = item.tanggal_lahir || '';
    document.getElementById('no_hp').value = item.no_hp || '';
    document.getElementById('email').value = item.email || '';
    document.getElementById('tanggal_masuk').value = item.tanggal_masuk || '';
    document.getElementById('tanggal_berakhir_kontrak').value = item.tanggal_berakhir_kontrak || '';
    document.getElementById('status').value = item.status || 'aktif';
    document.getElementById('npwp').value = item.npwp || '';
    document.getElementById('status_ptkp').value = item.status_ptkp || 'TK/0';
    document.getElementById('ikut_bpjs_kes').checked = item.ikut_bpjs_kes == 1;
    document.getElementById('ikut_bpjs_tk').checked = item.ikut_bpjs_tk == 1;

    const autoInfo = document.getElementById('user-auto-info');
    const selectWrapper = document.getElementById('user-select-wrapper');
    if (autoInfo) autoInfo.classList.add('hidden');
    if (selectWrapper) selectWrapper.classList.remove('hidden');

    // Pre-populate current user_id immediately so fast-save before async fetch completes cannot unlink account
    const userSelect = document.getElementById('user_id');
    if (userSelect) {
        userSelect.innerHTML = '<option value="">Belum Dihubungkan</option>';
        if (item.user_id) {
            userSelect.insertAdjacentHTML('beforeend', `<option value="${escHtml(item.user_id)}">${escHtml(item.username_user || ('Akun #' + item.user_id))}</option>`);
            userSelect.value = String(item.user_id);
        }
    }

    loadAvailableUsers(item.id, item.user_id || '');
}

function saveKaryawan() {
    const form = document.getElementById('karyawan-form');
    if (form && !form.reportValidity()) {
        return;
    }

    const tglMasuk = document.getElementById('tanggal_masuk')?.value || '';
    const tglAkhir = document.getElementById('tanggal_berakhir_kontrak')?.value || '';
    if (tglMasuk && tglAkhir && tglAkhir < tglMasuk) {
        Swal.fire({
            icon: 'warning',
            title: 'Validasi Tanggal',
            text: 'Tanggal berakhir kontrak tidak boleh lebih awal dari tanggal masuk.',
            confirmButtonColor: '#3B82F6'
        });
        return;
    }

    const formData = new FormData(form);
    addCsrfToken(formData);

    const saveBtn = document.getElementById('save-karyawan-btn');
    if (saveBtn && saveBtn.disabled) return;
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/karyawan`, {
        method: 'POST',
        body: formData
    })
        .then(async response => {
            const text = await response.text();
            let parsed;
            try {
                parsed = JSON.parse(text);
            } catch (e) {
                if (!response.ok) {
                    console.error('Server Error Response:', text);
                    throw new Error('Terjadi kesalahan pada server.');
                }
                throw e;
            }
            if (!response.ok && !parsed.message) {
                throw new Error('Terjadi kesalahan pada server.');
            }
            return parsed;
        })
        .then(data => {
            if (data.success) {
                closeKaryawanModal();
                loadKaryawan();
                loadAtasanOptions();
                Swal.fire({
                    icon: 'success',
                    title: 'Berhasil',
                    text: data.message || 'Data karyawan berhasil disimpan',
                    confirmButtonColor: '#10B981',
                    timer: 4000,
                    timerProgressBar: true
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal',
                    text: data.message,
                    confirmButtonColor: '#EF4444'
                });
            }
        })
        .catch(error => {
            console.error('Error:', error);
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: error.message || 'Terjadi kesalahan saat menyimpan data',
                confirmButtonColor: '#EF4444'
            });
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteKaryawan(id) {
    Swal.fire({
        title: 'Hapus Karyawan',
        text: 'Apakah Anda yakin ingin menghapus data karyawan ini?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#EF4444',
        cancelButtonColor: '#6B7280',
        confirmButtonText: 'Ya, Hapus',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (result.isConfirmed) {
            const formData = new FormData();
            formData.append('action', 'delete');
            formData.append('id', id);
            addCsrfToken(formData);

            fetch(`${basePath}/api/hr/karyawan`, {
                method: 'POST',
                body: formData
            })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        loadKaryawan();
                        loadAtasanOptions();
                        Swal.fire({
                            icon: 'success',
                            title: 'Terhapus',
                            text: 'Data karyawan berhasil dihapus',
                            confirmButtonColor: '#10B981',
                            timer: 2000,
                            timerProgressBar: true
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Gagal',
                            text: data.message || 'Gagal menghapus data karyawan',
                            confirmButtonColor: '#EF4444'
                        });
                    }
                })
                .catch(error => {
                    console.error('Delete Error:', error);
                    Swal.fire({
                        icon: 'error',
                        title: 'Error',
                        text: 'Terjadi kesalahan jaringan saat menghapus karyawan.',
                        confirmButtonColor: '#EF4444'
                    });
                });
        }
    });
}

// =====================================================================
// MASTER EMPLOYEE REPORT MODAL & EXCEL EXPORT (.XLSX)
// =====================================================================

window.openMasterReportModal = function() {
    // Sync filter awal dari halaman utama ke modal laporan
    const mainFilters = getActiveKaryawanFilters();
    const repSearch = document.getElementById('report-filter-search');
    const repDivisi = document.getElementById('report-filter-divisi');
    const repKantor = document.getElementById('report-filter-kantor');
    const repStatus = document.getElementById('report-filter-status');
    const repJabatan = document.getElementById('report-filter-jabatan');

    if (repSearch) repSearch.value = mainFilters.search;
    if (repDivisi) repDivisi.value = mainFilters.divisi_id;
    if (repKantor) repKantor.value = mainFilters.kantor_id;
    if (repStatus) repStatus.value = mainFilters.status;
    if (repJabatan) repJabatan.value = '';

    switchMasterReportTab('detail');
    openModal('masterReportModal');
    loadMasterReport();
};

window.switchMasterReportTab = function(tab) {
    const detailPanel = document.getElementById('rep-tab-detail');
    const summaryPanel = document.getElementById('rep-tab-summary');
    const detailBtn = document.getElementById('rep-tab-detail-btn');
    const summaryBtn = document.getElementById('rep-tab-summary-btn');
    if (!detailPanel || !summaryPanel || !detailBtn || !summaryBtn) return;

    const activeCls = ['border-b-2', 'border-indigo-600', 'text-indigo-600', 'dark:text-indigo-400', 'font-semibold'];
    const inactiveCls = ['border-b-2', 'border-transparent', 'text-slate-500', 'dark:text-slate-400', 'font-medium'];

    if (tab === 'summary') {
        detailPanel.classList.add('hidden');
        summaryPanel.classList.remove('hidden');
        detailBtn.classList.remove(...activeCls);
        detailBtn.classList.add(...inactiveCls);
        summaryBtn.classList.remove(...inactiveCls);
        summaryBtn.classList.add(...activeCls);
    } else {
        summaryPanel.classList.add('hidden');
        detailPanel.classList.remove('hidden');
        summaryBtn.classList.remove(...activeCls);
        summaryBtn.classList.add(...inactiveCls);
        detailBtn.classList.remove(...inactiveCls);
        detailBtn.classList.add(...activeCls);
    }
};

function getMasterReportFilters() {
    return {
        search: (document.getElementById('report-filter-search')?.value || '').trim(),
        divisi_id: document.getElementById('report-filter-divisi')?.value || '',
        jabatan_id: document.getElementById('report-filter-jabatan')?.value || '',
        kantor_id: document.getElementById('report-filter-kantor')?.value || '',
        status: document.getElementById('report-filter-status')?.value || ''
    };
}

let masterReportRequestId = 0;

window.loadMasterReport = async function() {
    const tbody = document.getElementById('master-report-table-body');
    const subtitle = document.getElementById('master-report-subtitle');
    if (!tbody) return;

    const requestId = ++masterReportRequestId;

    tbody.innerHTML = '<tr><td colspan="16" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400"><i class="bi bi-hourglass-split mr-2"></i>Memuat laporan master karyawan...</td></tr>';

    const filters = getMasterReportFilters();
    const params = new URLSearchParams();
    params.set('action', 'master_report');
    Object.entries(filters).forEach(([k, v]) => {
        if (v !== null && v !== undefined && String(v).trim() !== '') {
            params.set(k, String(v).trim());
        }
    });

    try {
        const response = await fetch(`${basePath}/api/hr/karyawan?${params.toString()}`, {
            credentials: 'same-origin'
        });
        const result = await response.json();
        if (requestId !== masterReportRequestId) return;
        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Gagal memuat laporan data karyawan.');
        }

        const report = result.data;
        const s = report.summary;
        const f = report.filters;

        if (subtitle) {
            subtitle.textContent = `Divisi: ${f.divisi_label} | Kantor: ${f.kantor_label} | Jabatan: ${f.jabatan_label} | Status: ${f.status_label} | Dicetak: ${report.generated_at}`;
        }

        document.getElementById('rep-kpi-total').textContent = s.total_karyawan;
        document.getElementById('rep-kpi-status-mix').textContent = `${s.aktif} / ${s.probation} / ${s.kontrak}`;
        document.getElementById('rep-kpi-nonaktif-kontrak').textContent = `${s.nonaktif} / ${s.kontrak_segera_berakhir + s.kontrak_lewat}`;
        document.getElementById('rep-kpi-bpjs').textContent = `${s.ikut_bpjs_kes} / ${s.ikut_bpjs_tk}`;
        document.getElementById('rep-kpi-payroll').textContent = formatRupiahPlain(s.total_estimasi_payroll);

        if (!report.rows || report.rows.length === 0) {
            tbody.innerHTML = '<tr><td colspan="16" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">Tidak ada data karyawan sesuai filter yang dipilih.</td></tr>';
        } else {
            tbody.innerHTML = report.rows.map((emp, idx) => {
                const contactLines = [];
                if (emp.no_hp && emp.no_hp !== '-') contactLines.push(`<div>${escHtml(emp.no_hp)}</div>`);
                if (emp.email && emp.email !== '-') contactLines.push(`<div class="text-[11px] text-slate-400">${escHtml(emp.email)}</div>`);
                const contactHtml = contactLines.length ? contactLines.join('') : '-';

                const bpjsBadges = `
                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold ${emp.ikut_bpjs_kes ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}">Kes: ${emp.bpjs_kes_label}</span>
                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold ${emp.ikut_bpjs_tk ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300' : 'bg-slate-100 text-slate-500 dark:bg-slate-700 dark:text-slate-400'}">TK: ${emp.bpjs_tk_label}</span>
                `;

                return `
                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-700/40">
                        <td class="px-3 py-2 text-center text-slate-500 dark:text-slate-400">${idx + 1}</td>
                        <td class="px-3 py-2 font-mono font-semibold text-slate-800 dark:text-white whitespace-nowrap">${escHtml(emp.nip)}</td>
                        <td class="px-3 py-2 font-medium text-slate-900 dark:text-white whitespace-nowrap">${escHtml(emp.nama_lengkap)}</td>
                        <td class="px-3 py-2 text-center whitespace-nowrap">${getKaryawanStatusBadge(emp.status)}</td>
                        <td class="px-3 py-2 text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.divisi)}</td>
                        <td class="px-3 py-2 text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.jabatan)}</td>
                        <td class="px-3 py-2 text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.kantor)}</td>
                        <td class="px-3 py-2 text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.golongan_gaji)}</td>
                        <td class="px-3 py-2 text-slate-600 dark:text-slate-400 whitespace-nowrap">${escHtml(emp.atasan)}</td>
                        <td class="px-3 py-2 text-center text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.tanggal_masuk_formatted)}</td>
                        <td class="px-3 py-2 text-center text-slate-700 dark:text-slate-300 whitespace-nowrap">${escHtml(emp.masa_kerja_label)}</td>
                        <td class="px-3 py-2 text-center whitespace-nowrap">
                            <div>${escHtml(emp.tanggal_berakhir_formatted)}</div>
                            <div class="mt-0.5">${getContractBadge(emp.status_kontrak_label, emp.status_kontrak_state)}</div>
                        </td>
                        <td class="px-3 py-2 text-slate-700 dark:text-slate-300 whitespace-nowrap">${contactHtml}</td>
                        <td class="px-3 py-2 text-center text-slate-700 dark:text-slate-300 whitespace-nowrap">
                            <span class="font-semibold">${escHtml(emp.status_ptkp)}</span>
                            <div class="text-[11px] text-slate-400">${escHtml(emp.npwp)}</div>
                        </td>
                        <td class="px-3 py-2 text-center whitespace-nowrap space-x-1">${bpjsBadges}</td>
                        <td class="px-3 py-2 text-right font-semibold text-slate-800 dark:text-white whitespace-nowrap">
                            ${formatRupiahPlain(emp.estimasi_gaji)}
                        </td>
                    </tr>
                `;
            }).join('');
        }

        // Render Breakdown Tables
        const divBody = document.getElementById('rep-breakdown-divisi');
        if (divBody) {
            const divs = report.breakdowns?.divisi || [];
            divBody.innerHTML = divs.length === 0
                ? '<tr><td colspan="5" class="px-3 py-4 text-center text-slate-400">Tidak ada data.</td></tr>'
                : divs.map(d => `
                    <tr>
                        <td class="px-3 py-2 font-medium text-slate-800 dark:text-slate-200">${escHtml(d.nama)}</td>
                        <td class="px-3 py-2 text-right font-semibold text-slate-900 dark:text-white">${d.total}</td>
                        <td class="px-3 py-2 text-right text-emerald-600 dark:text-emerald-400">${d.aktif}</td>
                        <td class="px-3 py-2 text-right text-amber-600 dark:text-amber-400">${d.probation + d.kontrak}</td>
                        <td class="px-3 py-2 text-right font-medium text-slate-800 dark:text-slate-200">${formatRupiahPlain(d.total_payroll)}</td>
                    </tr>
                `).join('');
        }

        const kanBody = document.getElementById('rep-breakdown-kantor');
        if (kanBody) {
            const kans = report.breakdowns?.kantor || [];
            kanBody.innerHTML = kans.length === 0
                ? '<tr><td colspan="5" class="px-3 py-4 text-center text-slate-400">Tidak ada data.</td></tr>'
                : kans.map(k => `
                    <tr>
                        <td class="px-3 py-2 font-medium text-slate-800 dark:text-slate-200">${escHtml(k.nama)}</td>
                        <td class="px-3 py-2 text-right font-semibold text-slate-900 dark:text-white">${k.total}</td>
                        <td class="px-3 py-2 text-right text-emerald-600 dark:text-emerald-400">${k.aktif}</td>
                        <td class="px-3 py-2 text-right text-rose-600 dark:text-rose-400">${k.nonaktif}</td>
                        <td class="px-3 py-2 text-right font-medium text-slate-800 dark:text-slate-200">${formatRupiahPlain(k.total_payroll)}</td>
                    </tr>
                `).join('');
        }

        const jabBody = document.getElementById('rep-breakdown-jabatan');
        if (jabBody) {
            const jabs = report.breakdowns?.jabatan || [];
            jabBody.innerHTML = jabs.length === 0
                ? '<tr><td colspan="4" class="px-3 py-4 text-center text-slate-400">Tidak ada data.</td></tr>'
                : jabs.map(j => `
                    <tr>
                        <td class="px-3 py-2 font-medium text-slate-800 dark:text-slate-200">${escHtml(j.nama)}</td>
                        <td class="px-3 py-2 text-right font-semibold text-slate-900 dark:text-white">${j.total}</td>
                        <td class="px-3 py-2 text-right text-slate-600 dark:text-slate-300">${formatRupiahPlain(j.tunjangan)}</td>
                        <td class="px-3 py-2 text-right font-medium text-slate-800 dark:text-slate-200">${formatRupiahPlain(j.total_payroll)}</td>
                    </tr>
                `).join('');
        }
    } catch (error) {
        if (requestId !== masterReportRequestId) return;
        console.error('Master Report Error:', error);
        tbody.innerHTML = `<tr><td colspan="16" class="px-4 py-8 text-center text-rose-500">${escHtml(error.message)}</td></tr>`;
    }
};

function setKaryawanExportLoading(loading) {
    isKaryawanExporting = loading;
    const buttons = [
        { btn: document.getElementById('btn-export-karyawan'), label: document.getElementById('btn-export-karyawan-label'), text: 'Export Excel' },
        { btn: document.getElementById('btn-export-karyawan-modal'), label: document.getElementById('btn-export-karyawan-modal-label'), text: 'Export Excel (.xlsx)' }
    ];
    buttons.forEach(({ btn, label, text }) => {
        if (btn) {
            btn.disabled = loading;
            btn.classList.toggle('opacity-70', loading);
            btn.classList.toggle('cursor-not-allowed', loading);
        }
        if (label) {
            label.textContent = loading ? 'Menyiapkan Excel...' : text;
        }
    });
}

window.exportKaryawanExcelFromReport = function() {
    exportKaryawanExcel(getMasterReportFilters());
};

window.exportKaryawanExcel = async function(customFilters = null) {
    if (isKaryawanExporting) return;

    const filters = customFilters || getActiveKaryawanFilters();
    const params = new URLSearchParams();
    Object.entries(filters).forEach(([k, v]) => {
        if (v !== null && v !== undefined && String(v).trim() !== '') {
            params.set(k, String(v).trim());
        }
    });

    setKaryawanExportLoading(true);
    try {
        const response = await fetch(`${basePath}/api/hr/karyawan-export?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin'
        });

        const contentType = response.headers.get('content-type') || '';
        if (!response.ok || !contentType.toLowerCase().includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')) {
            let errMsg = `Gagal mengekspor data karyawan (HTTP ${response.status}).`;
            try {
                const errJson = await response.json();
                if (errJson && errJson.message) errMsg = errJson.message;
            } catch (e) {}
            throw new Error(errMsg);
        }

        const blob = await response.blob();
        if (blob.size < 4) {
            throw new Error('File Excel yang diterima kosong atau rusak. Silakan coba lagi.');
        }
        const signature = new Uint8Array(await blob.slice(0, 4).arrayBuffer());
        if (signature[0] !== 0x50 || signature[1] !== 0x4B) {
            throw new Error('Respons server bukan file Excel yang valid.');
        }
        let filename = 'Laporan_Master_Data_Karyawan.xlsx';
        const disposition = response.headers.get('content-disposition') || '';
        const match = disposition.match(/filename="?([^";\n]+)"?/i);
        if (match && match[1]) {
            filename = match[1].trim();
        }

        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.style.display = 'none';
        a.href = url;
        a.download = filename;
        a.setAttribute('data-spa-ignore', '');
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        // Biarkan browser memulai transfer sebelum melepas object URL.
        window.setTimeout(() => window.URL.revokeObjectURL(url), 60000);

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'success',
                title: 'Export Excel Berhasil',
                text: `File "${filename}" berhasil diunduh.`,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 3500,
                timerProgressBar: true
            });
        }
    } catch (error) {
        console.error('Export Karyawan Excel Error:', error);
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'error',
                title: 'Export Gagal',
                text: error.message || 'Terjadi kesalahan saat membuat file Excel.'
            });
        } else {
            alert(error.message || 'Gagal mengekspor Excel.');
        }
    } finally {
        setKaryawanExportLoading(false);
    }
};


// =====================================================================
