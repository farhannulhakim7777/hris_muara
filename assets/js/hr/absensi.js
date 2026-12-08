var activeDateFilter = null;
var absensiMap = new Map();
var absensiChartInstance = null;
var allKaryawanAbsensi = [];
var isAbsensiExporting = false;

function escapeHtmlAbsensi(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function initAbsensiPage() {
    const tbody = document.getElementById('absensi-table-body');
    if (!tbody) return;

    activeDateFilter = null;
    absensiMap.clear();
    if (absensiChartInstance) {
        try { absensiChartInstance.destroy(); } catch (e) {}
        absensiChartInstance = null;
    }

    // Sinkronkan filter bulan & tahun dari parameter URL jika ada (misal dari link penggajian)
    const urlParams = new URLSearchParams(window.location.search);
    const paramBulan = urlParams.get('bulan');
    const paramTahun = urlParams.get('tahun');
    const filterBulan = document.getElementById('filter-bulan');
    const filterTahun = document.getElementById('filter-tahun');
    if (paramBulan && filterBulan) {
        const parsedBulan = parseInt(paramBulan, 10);
        if (!Number.isNaN(parsedBulan) && parsedBulan >= 1 && parsedBulan <= 12) {
            filterBulan.value = String(parsedBulan);
        }
    }
    if (paramTahun && filterTahun) {
        const parsedTahun = parseInt(paramTahun, 10);
        if (!Number.isNaN(parsedTahun) && parsedTahun >= 2000 && parsedTahun <= 2100) {
            const optExists = Array.from(filterTahun.options).some(o => o.value === String(parsedTahun));
            if (!optExists) {
                const opt = document.createElement('option');
                opt.value = String(parsedTahun);
                opt.textContent = String(parsedTahun);
                filterTahun.appendChild(opt);
            }
            filterTahun.value = String(parsedTahun);
        }
    }

    loadAbsensi();
    loadKaryawanOptionsForAbsensi();
    loadGolonganOptions();
    loadDivisiOptionsForFilter();
    loadStatusOptions();

    const searchInput = document.getElementById('search-absensi');
    if (searchInput) searchInput.addEventListener('input', debounce(loadAbsensi, 500));

    if (filterBulan) {
        filterBulan.addEventListener('change', () => {
            activeDateFilter = null;
            loadAbsensi();
        });
    }

    if (filterTahun) {
        filterTahun.addEventListener('change', () => {
            activeDateFilter = null;
            loadAbsensi();
        });
    }

    const filterDivisi = document.getElementById('filter-divisi');
    if (filterDivisi) filterDivisi.addEventListener('change', loadAbsensi);

    const filterStatus = document.getElementById('filter-status-absensi');
    if (filterStatus) filterStatus.addEventListener('change', loadAbsensi);

    const saveBtn = document.getElementById('save-absensi-btn');
    if (saveBtn) saveBtn.addEventListener('click', saveAbsensi);

    const absensiForm = document.getElementById('absensi-form');
    if (absensiForm) {
        absensiForm.addEventListener('submit', (e) => {
            e.preventDefault();
            saveAbsensi();
        });
    }

    // Delegasi klik tombol lihat foto (aman dari karakter kutip / XSS)
    tbody.addEventListener('click', (e) => {
        const photoBtn = e.target.closest('.btn-view-photo');
        if (photoBtn) {
            const url = photoBtn.getAttribute('data-url');
            const title = photoBtn.getAttribute('data-title') || 'Foto Absensi';
            if (url) viewPhoto(url, title);
        }
    });

    // Event listener modal export custom
    const exportTypeSelect = document.getElementById('export-type');
    if (exportTypeSelect) {
        exportTypeSelect.addEventListener('change', syncExportModalFields);
    }
    document.querySelectorAll('input[name="export_period_mode"]').forEach(radio => {
        radio.addEventListener('change', syncExportModalFields);
    });

    // Tutup dropdown export saat klik di luar
    if (!window.__absensiDropdownOutsideBound) {
        window.__absensiDropdownOutsideBound = true;
        document.addEventListener('click', (e) => {
            const wrapper = document.getElementById('export-absensi-dropdown-wrapper');
            const menu = document.getElementById('export-absensi-menu');
            if (wrapper && menu && !wrapper.contains(e.target)) {
                menu.classList.add('hidden');
            }
        });
    }

    // Tutup modal absensi / export saat menekan Escape
    if (!window.__absensiEscapeBound) {
        window.__absensiEscapeBound = true;
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape') return;
            const absensiModal = document.getElementById('absensiModal');
            const exportModal = document.getElementById('exportAbsensiModal');
            if (absensiModal && !absensiModal.classList.contains('hidden')) {
                closeAbsensiModal();
            }
            if (exportModal && !exportModal.classList.contains('hidden')) {
                closeExportAbsensiModal();
            }
        });
    }
}

window.resetDateFilter = function() {
    activeDateFilter = null;
    loadAbsensi();
};

window.resetKaryawanFilter = function() {
    const url = new URL(window.location.href);
    url.searchParams.delete('karyawan_id');
    history.replaceState({}, '', url.toString());
    loadAbsensi();
};

function loadAbsensi() {
    const searchEl = document.getElementById('search-absensi');
    const search = searchEl ? searchEl.value.trim() : '';
    const filterBulan = document.getElementById('filter-bulan');
    const filterTahun = document.getElementById('filter-tahun');
    const filterDivisi = document.getElementById('filter-divisi');
    const filterStatus = document.getElementById('filter-status-absensi');
    const tbody = document.getElementById('absensi-table-body');
    if (!tbody) return;

    const divisiId = filterDivisi ? filterDivisi.value : '';
    const status = filterStatus ? filterStatus.value : '';

    let url = `${basePath}/api/hr/absensi?search=${encodeURIComponent(search)}`;

    const urlParams = new URLSearchParams(window.location.search);
    const paramKaryawanId = urlParams.get('karyawan_id');

    const infoParts = [];
    if (filterBulan && filterTahun && filterBulan.value && filterTahun.value) {
        url += `&bulan=${encodeURIComponent(filterBulan.value)}&tahun=${encodeURIComponent(filterTahun.value)}`;
    }
    if (activeDateFilter) {
        url += `&tanggal=${encodeURIComponent(activeDateFilter)}`;
        infoParts.push(`Tanggal: <strong>${escapeHtmlAbsensi(formatDate(activeDateFilter))}</strong> <button type="button" onclick="resetDateFilter()" class="text-xs text-red-500 underline ml-1 hover:text-red-700">Reset Tanggal</button>`);
    }

    if (divisiId) url += `&divisi_id=${encodeURIComponent(divisiId)}`;
    if (status) url += `&status=${encodeURIComponent(status)}`;
    if (paramKaryawanId) {
        url += `&karyawan_id=${encodeURIComponent(paramKaryawanId)}`;
        infoParts.push(`Filter Karyawan #${escapeHtmlAbsensi(paramKaryawanId)} <button type="button" onclick="resetKaryawanFilter()" class="text-xs text-red-500 underline ml-1 hover:text-red-700">Tampilkan Semua</button>`);
    }

    const infoEl = document.getElementById('absensi-info');
    if (infoEl) {
        infoEl.innerHTML = infoParts.length > 0 ? infoParts.join(' &nbsp;|&nbsp; ') : 'Menampilkan data terbaru';
    }

    fetch(url)
        .then(async response => {
            const data = await response.json().catch(() => ({
                success: false,
                message: `Respon server tidak valid (HTTP ${response.status})`
            }));
            if (!response.ok && !data.message) {
                throw new Error(`HTTP ${response.status}`);
            }
            return data;
        })
        .then(data => {
            if (data.success) {
                const summary = { hadir: 0, sakit: 0, izin: 0, alpa: 0 };
                const totalRecords = data.data ? data.data.length : 0;
                if (data.data && Array.isArray(data.data)) {
                    data.data.forEach(item => {
                        const s = (item.status || '').toLowerCase();
                        if (Object.prototype.hasOwnProperty.call(summary, s)) summary[s]++;
                    });
                }
                updateAbsensiSummary(summary, totalRecords, data.total_karyawan);
                renderAbsensiChart(data.chart_data);
                renderTopEmployees(data.top_employees);

                tbody.innerHTML = '';
                if (!data.data || data.data.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="7" class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">Tidak ada data absensi untuk filter ini.</td></tr>';
                    return;
                }

                absensiMap.clear();
                data.data.forEach(item => {
                    const itemId = Number(item.id);
                    absensiMap.set(itemId, item);

                    const safeNama = escapeHtmlAbsensi(item.nama_lengkap || '');
                    const safeNip = escapeHtmlAbsensi(item.nip || '');
                    const safeGolongan = escapeHtmlAbsensi(item.golongan || '-');
                    const safeKeterangan = escapeHtmlAbsensi(item.keterangan || '');
                    const safeJamMasuk = escapeHtmlAbsensi(item.jam_masuk || '--:--');
                    const safeJamKeluar = escapeHtmlAbsensi(item.jam_keluar || '--:--');
                    const safeBadgeClass = escapeHtmlAbsensi(item.badge_class || 'bg-gray-100 text-gray-800');
                    const safeTanggalFmt = escapeHtmlAbsensi(formatDate(item.tanggal));

                    const getInitials = (name) => name ? name.trim().split(/\s+/).map(n => n[0]).join('').substring(0, 2).toUpperCase() : '?';

                    const normStatus = (item.status || '').toLowerCase();
                    let statusIcon = '';
                    switch (normStatus) {
                        case 'hadir': statusIcon = '<i class="bi bi-check-circle-fill mr-1.5"></i>'; break;
                        case 'sakit': statusIcon = '<i class="bi bi-bandaid-fill mr-1.5"></i>'; break;
                        case 'izin': statusIcon = '<i class="bi bi-chat-left-text-fill mr-1.5"></i>'; break;
                        case 'alpa': statusIcon = '<i class="bi bi-x-circle-fill mr-1.5"></i>'; break;
                        default: statusIcon = '';
                    }

                    const statusLabel = item.status ? escapeHtmlAbsensi(item.status.charAt(0).toUpperCase() + item.status.slice(1)) : '-';
                    const statusBadge = `<span class="px-3 py-1 inline-flex items-center text-xs leading-5 font-medium rounded-full shadow-sm ${safeBadgeClass}">${statusIcon} ${statusLabel}</span>`;

                    let jenisBadge = '';
                    if (item.jenis_absensi === 'qrcode') {
                        jenisBadge = '<span class="ml-2 px-2 py-0.5 text-[10px] font-semibold rounded bg-purple-100 text-purple-800 dark:bg-purple-900/50 dark:text-purple-200 border border-purple-200 dark:border-purple-800"><i class="bi bi-qr-code"></i> QR</span>';
                    } else if (item.jenis_absensi === 'selfie') {
                        jenisBadge = '<span class="ml-2 px-2 py-0.5 text-[10px] font-semibold rounded bg-blue-100 text-blue-800 dark:bg-blue-900/50 dark:text-blue-200 border border-blue-200 dark:border-blue-800"><i class="bi bi-camera"></i> Selfie</span>';
                    }

                    let photoBtns = '';
                    if (item.foto_masuk) {
                        const cleanFotoMasuk = String(item.foto_masuk).replace(/^\/+/, '');
                        photoBtns += `<button type="button" data-url="${escapeHtmlAbsensi(basePath + '/' + cleanFotoMasuk)}" data-title="Foto Masuk - ${safeNama}" class="btn-view-photo p-1.5 rounded-md text-blue-600 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-blue-900/20 transition-colors" title="Lihat Foto Masuk"><i class="bi bi-image"></i></button>`;
                    }
                    if (item.foto_keluar) {
                        const cleanFotoKeluar = String(item.foto_keluar).replace(/^\/+/, '');
                        photoBtns += `<button type="button" data-url="${escapeHtmlAbsensi(basePath + '/' + cleanFotoKeluar)}" data-title="Foto Keluar - ${safeNama}" class="btn-view-photo p-1.5 rounded-md text-amber-600 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-900/20 transition-colors" title="Lihat Foto Keluar"><i class="bi bi-image-fill"></i></button>`;
                    }

                    const row = `
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-700/50 transition-colors duration-200 group">
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center">
                                    <div class="flex-shrink-0 h-9 w-9 rounded-lg bg-gray-100 dark:bg-gray-700 flex items-center justify-center text-gray-500 dark:text-gray-400 group-hover:bg-white dark:group-hover:bg-gray-600 transition-colors shadow-sm border border-gray-200 dark:border-gray-600">
                                        <i class="bi bi-calendar-event"></i>
                                    </div>
                                    <div class="ml-3">
                                        <div class="text-sm font-medium text-gray-900 dark:text-white">${safeTanggalFmt}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center">
                                    <div class="flex-shrink-0 h-9 w-9 rounded-full bg-primary/10 flex items-center justify-center text-primary border border-primary/20">
                                        <span class="text-xs font-bold">${escapeHtmlAbsensi(getInitials(item.nama_lengkap))}</span>
                                    </div>
                                    <div class="ml-3">
                                        <div class="text-sm font-medium text-gray-900 dark:text-white">${safeNama}</div>
                                        ${safeNip ? `<div class="text-xs text-gray-500 dark:text-gray-400">${safeNip}</div>` : ''}
                                    </div>
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">
                                <div class="flex items-center">
                                    <i class="bi bi-people mr-2 text-gray-400"></i>
                                    ${safeGolongan}
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-sm text-center">
                                <div class="flex flex-col space-y-1.5">
                                    <span class="inline-flex items-center justify-center px-2.5 py-0.5 rounded text-xs font-medium bg-green-50 text-green-700 dark:bg-green-900/30 dark:text-green-300 border border-green-100 dark:border-green-800">
                                        <i class="bi bi-box-arrow-in-right mr-1.5"></i> ${safeJamMasuk}
                                    </span>
                                    <span class="inline-flex items-center justify-center px-2.5 py-0.5 rounded text-xs font-medium bg-red-50 text-red-700 dark:bg-red-900/30 dark:text-red-300 border border-red-100 dark:border-red-800">
                                        <i class="bi bi-box-arrow-right mr-1.5"></i> ${safeJamKeluar}
                                    </span>
                                </div>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-center">
                                ${statusBadge}
                                ${jenisBadge}
                            </td>
                            <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400 max-w-xs truncate" title="${safeKeterangan}">
                                ${safeKeterangan || '-'}
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                <div class="flex justify-end space-x-2">
                                    ${photoBtns}
                                    <button type="button" onclick="editAbsensi(${itemId})" class="p-1.5 rounded-md text-indigo-600 hover:bg-indigo-50 dark:text-indigo-400 dark:hover:bg-indigo-900/20 transition-colors" title="Edit">
                                        <i class="bi bi-pencil-square text-lg"></i>
                                    </button>
                                    <button type="button" onclick="deleteAbsensi(${itemId})" class="p-1.5 rounded-md text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-900/20 transition-colors" title="Hapus">
                                        <i class="bi bi-trash text-lg"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    `;
                    tbody.insertAdjacentHTML('beforeend', row);
                });
            } else {
                tbody.innerHTML = `<tr><td colspan="7" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlAbsensi(data.message || 'Unknown error')}</td></tr>`;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = '<tr><td colspan="7" class="px-6 py-4 text-center text-red-500">Terjadi kesalahan saat memuat data.</td></tr>';
        });
}

function loadKaryawanOptionsForAbsensi() {
    fetch(`${basePath}/api/hr/karyawan`)
        .then(response => response.json())
        .then(data => {
            if (data.success && Array.isArray(data.data)) {
                allKaryawanAbsensi = data.data;
                const select = document.getElementById('karyawan_id');
                if (select) {
                    select.innerHTML = '<option value="">Pilih Karyawan</option>';
                    data.data
                        .filter(k => (k.status || '').toLowerCase() !== 'nonaktif')
                        .forEach(karyawan => {
                            const opt = document.createElement('option');
                            opt.value = karyawan.id;
                            opt.textContent = `${karyawan.nama_lengkap} (${karyawan.nip || '-'})`;
                            select.appendChild(opt);
                        });
                }
            }
        });
}

function loadGolonganOptions() {
    fetch(`${basePath}/api/hr/absensi?action=get_golongan`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const select = document.getElementById('golongan');
                if (select) {
                    select.innerHTML = '<option value="">Pilih Golongan</option>';
                    data.data.forEach(item => {
                        const opt = document.createElement('option');
                        opt.value = item.nama_golongan;
                        opt.textContent = item.nama_golongan;
                        select.appendChild(opt);
                    });
                }
            }
        });
}

function loadDivisiOptionsForFilter() {
    fetch(`${basePath}/api/hr/divisi`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const mainSelect = document.getElementById('filter-divisi');
                const exportSelect = document.getElementById('export-divisi');
                if (mainSelect) mainSelect.innerHTML = '<option value="">Semua Divisi</option>';
                if (exportSelect) exportSelect.innerHTML = '<option value="">Semua Divisi</option>';
                data.data.forEach(divisi => {
                    if (mainSelect) {
                        const opt = document.createElement('option');
                        opt.value = divisi.id;
                        opt.textContent = divisi.nama_divisi;
                        mainSelect.appendChild(opt);
                    }
                    if (exportSelect) {
                        const opt2 = document.createElement('option');
                        opt2.value = divisi.id;
                        opt2.textContent = divisi.nama_divisi;
                        exportSelect.appendChild(opt2);
                    }
                });
            }
        });
}

function loadStatusOptions() {
    fetch(`${basePath}/api/hr/absensi?action=get_status`)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const formSelect = document.getElementById('status');
                const filterSelect = document.getElementById('filter-status-absensi');
                const exportSelect = document.getElementById('export-status');

                if (formSelect) formSelect.innerHTML = '';
                if (filterSelect) filterSelect.innerHTML = '<option value="">Semua Status</option>';
                if (exportSelect) exportSelect.innerHTML = '<option value="">Semua Status</option>';

                data.data.forEach(item => {
                    const label = item.nama_status.charAt(0).toUpperCase() + item.nama_status.slice(1);
                    [formSelect, filterSelect, exportSelect].forEach(sel => {
                        if (sel) {
                            const opt = document.createElement('option');
                            opt.value = item.nama_status;
                            opt.textContent = label;
                            sel.appendChild(opt);
                        }
                    });
                });
            }
        });
}

function openAbsensiModal(reset = true) {
    if (reset) {
        document.getElementById('absensi-form').reset();
        document.getElementById('absensi-id').value = '';
        document.getElementById('absensi-action').value = 'save';
        document.getElementById('modal-title').innerText = 'Tambah Absensi';
        const now = new Date();
        const localDate = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
        document.getElementById('tanggal').value = localDate;
    }
    document.getElementById('absensiModal').classList.remove('hidden');
}

function closeAbsensiModal() {
    document.getElementById('absensiModal').classList.add('hidden');
}

function editAbsensi(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : absensiMap.get(Number(idOrItem));
    if (!item) return;
    openAbsensiModal(false);
    document.getElementById('absensi-id').value = item.id;
    document.getElementById('absensi-action').value = 'save';
    document.getElementById('modal-title').innerText = 'Edit Absensi';

    const karyawanSelect = document.getElementById('karyawan_id');
    if (karyawanSelect) {
        const exists = Array.from(karyawanSelect.options).some(o => String(o.value) === String(item.karyawan_id));
        if (!exists && item.karyawan_id) {
            const opt = document.createElement('option');
            opt.value = item.karyawan_id;
            opt.textContent = `${item.nama_lengkap || 'Karyawan'} (${item.nip || '-'})`;
            karyawanSelect.appendChild(opt);
        }
        karyawanSelect.value = item.karyawan_id;
    }

    document.getElementById('tanggal').value = item.tanggal || '';

    const golonganSelect = document.getElementById('golongan');
    if (golonganSelect) {
        const golVal = item.golongan || '';
        if (golVal && !Array.from(golonganSelect.options).some(o => o.value === golVal)) {
            const opt = document.createElement('option');
            opt.value = golVal;
            opt.textContent = golVal;
            golonganSelect.appendChild(opt);
        }
        golonganSelect.value = golVal;
    }

    document.getElementById('jam_masuk').value = item.jam_masuk || '';
    document.getElementById('jam_keluar').value = item.jam_keluar || '';

    const statusSelect = document.getElementById('status');
    if (statusSelect) {
        const stVal = (item.status || 'hadir').toLowerCase();
        if (stVal && !Array.from(statusSelect.options).some(o => o.value === stVal)) {
            const opt = document.createElement('option');
            opt.value = stVal;
            opt.textContent = stVal.charAt(0).toUpperCase() + stVal.slice(1);
            statusSelect.appendChild(opt);
        }
        statusSelect.value = stVal;
    }

    document.getElementById('keterangan').value = item.keterangan || '';
}

function saveAbsensi() {
    const form = document.getElementById('absensi-form');
    if (!form.reportValidity()) return;

    const saveBtn = document.getElementById('save-absensi-btn');
    const originalText = saveBtn ? saveBtn.textContent : 'Simpan';
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.textContent = 'Menyimpan...';
    }

    const formData = new FormData(form);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    fetch(`${basePath}/api/hr/absensi`, {
        method: 'POST',
        body: formData
    })
    .then(async response => {
        const data = await response.json().catch(() => ({
            success: false,
            message: `Respon server tidak valid (HTTP ${response.status})`
        }));
        return { ok: response.ok, data };
    })
    .then(({ ok, data }) => {
        if (ok && data.success) {
            closeAbsensiModal();
            loadAbsensi();
            showToast(data.message || 'Data absensi berhasil disimpan', 'success');
        } else {
            showToast(data.message || 'Gagal menyimpan data', 'error');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('Terjadi kesalahan jaringan saat menyimpan absensi.', 'error');
    })
    .finally(() => {
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.textContent = originalText;
        }
    });
}

function deleteAbsensi(id) {
    if (!confirm('Apakah Anda yakin ingin menghapus data absensi ini?')) return;

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    fetch(`${basePath}/api/hr/absensi`, {
        method: 'POST',
        body: formData
    })
    .then(async response => {
        const data = await response.json().catch(() => ({
            success: false,
            message: `Respon server tidak valid (HTTP ${response.status})`
        }));
        return { ok: response.ok, data };
    })
    .then(({ ok, data }) => {
        if (ok && data.success) {
            loadAbsensi();
            showToast(data.message || 'Data absensi berhasil dihapus', 'success');
        } else {
            showToast(data.message || 'Gagal menghapus data', 'error');
        }
    })
    .catch(error => {
        console.error('Error:', error);
        showToast('Terjadi kesalahan jaringan saat menghapus absensi.', 'error');
    });
}

// =========================================================================
// EXPORT EXCEL (.XLSX)
// =========================================================================
function setExportButtonLoading(loading) {
    isAbsensiExporting = loading;
    const toggleBtn = document.getElementById('btn-export-absensi-toggle');
    const labelEl = document.getElementById('btn-export-absensi-label');
    const modalBtn = document.getElementById('confirm-export-absensi-btn');

    if (toggleBtn) toggleBtn.disabled = loading;
    if (labelEl) labelEl.textContent = loading ? 'Menyiapkan Excel...' : 'Export Excel';
    if (modalBtn) {
        modalBtn.disabled = loading;
        modalBtn.innerHTML = loading
            ? '<span class="animate-spin inline-block w-4 h-4 border-2 border-white border-t-transparent rounded-full mr-2"></span> Menyiapkan...'
            : '<i class="bi bi-download mr-2"></i> Download Excel (.xlsx)';
    }
}

window.exportAbsensiExcel = async function(type = 'daily', customParams = null) {
    if (isAbsensiExporting) return;

    const params = new URLSearchParams();
    params.set('type', type);

    if (customParams) {
        Object.entries(customParams).forEach(([k, v]) => {
            if (v !== null && v !== undefined && String(v).trim() !== '') {
                params.set(k, String(v).trim());
            }
        });
    } else {
        const filterBulan = document.getElementById('filter-bulan')?.value || '';
        const filterTahun = document.getElementById('filter-tahun')?.value || '';
        const filterDivisi = document.getElementById('filter-divisi')?.value || '';
        const filterStatus = document.getElementById('filter-status-absensi')?.value || '';
        const search = document.getElementById('search-absensi')?.value.trim() || '';
        const urlParams = new URLSearchParams(window.location.search);
        const paramKaryawanId = urlParams.get('karyawan_id');

        if (filterBulan) params.set('bulan', filterBulan);
        if (filterTahun) params.set('tahun', filterTahun);
        if (filterDivisi) params.set('divisi_id', filterDivisi);
        if (search) params.set('search', search);
        if (paramKaryawanId) params.set('karyawan_id', paramKaryawanId);

        if (type === 'daily') {
            if (activeDateFilter) params.set('tanggal', activeDateFilter);
            if (filterStatus) params.set('status', filterStatus);
        }
    }

    setExportButtonLoading(true);
    try {
        const response = await fetch(`${basePath}/api/hr/absensi-export?${params.toString()}`, {
            method: 'GET',
            credentials: 'same-origin'
        });

        const contentType = response.headers.get('content-type') || '';
        if (!response.ok || contentType.includes('application/json')) {
            let errMsg = `Gagal mengekspor laporan (HTTP ${response.status}).`;
            try {
                const errJson = await response.json();
                if (errJson && errJson.message) errMsg = errJson.message;
            } catch (e) {}
            throw new Error(errMsg);
        }

        const blob = await response.blob();
        let filename = type === 'monthly'
            ? 'Laporan_Rekapitulasi_Absensi_Bulanan.xlsx'
            : 'Laporan_Log_Absensi_Harian.xlsx';

        const disposition = response.headers.get('content-disposition') || '';
        const match = disposition.match(/filename="?([^";\n]+)"?/i);
        if (match && match[1]) {
            filename = match[1].trim();
        }

        const blobUrl = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = blobUrl;
        link.download = filename;
        link.setAttribute('data-spa-ignore', 'true');
        document.body.appendChild(link);
        link.click();

        setTimeout(() => {
            document.body.removeChild(link);
            URL.revokeObjectURL(blobUrl);
        }, 200);

        showToast(`Berhasil mengunduh ${filename}`, 'success');
        if (customParams) closeExportAbsensiModal();
    } catch (error) {
        console.error('Export Excel Error:', error);
        showToast(error.message || 'Gagal mengunduh laporan Excel.', 'error');
    } finally {
        setExportButtonLoading(false);
    }
};

function syncExportModalFields() {
    const type = document.getElementById('export-type')?.value || 'daily';
    const modeRadio = document.querySelector('input[name="export_period_mode"]:checked');
    const mode = modeRadio ? modeRadio.value : 'range';

    const dailyModeWrapper = document.getElementById('export-daily-mode-wrapper');
    const rangeFields = document.getElementById('export-range-fields');
    const monthFields = document.getElementById('export-month-fields');
    const statusWrapper = document.getElementById('export-status-wrapper');

    if (type === 'monthly') {
        dailyModeWrapper?.classList.add('hidden');
        rangeFields?.classList.add('hidden');
        monthFields?.classList.remove('hidden');
        statusWrapper?.classList.add('hidden');
    } else {
        dailyModeWrapper?.classList.remove('hidden');
        statusWrapper?.classList.remove('hidden');
        if (mode === 'range') {
            rangeFields?.classList.remove('hidden');
            monthFields?.classList.add('hidden');
        } else {
            rangeFields?.classList.add('hidden');
            monthFields?.classList.remove('hidden');
        }
    }
}

window.openExportAbsensiModal = function() {
    const bulan = document.getElementById('filter-bulan')?.value || String(new Date().getMonth() + 1);
    const tahun = document.getElementById('filter-tahun')?.value || String(new Date().getFullYear());
    const divisi = document.getElementById('filter-divisi')?.value || '';
    const status = document.getElementById('filter-status-absensi')?.value || '';

    const exportBulan = document.getElementById('export-bulan');
    const exportTahun = document.getElementById('export-tahun');
    const exportDivisi = document.getElementById('export-divisi');
    const exportStatus = document.getElementById('export-status');
    const startInput = document.getElementById('export-tanggal-mulai');
    const endInput = document.getElementById('export-tanggal-selesai');

    if (exportBulan) exportBulan.value = bulan;
    if (exportTahun) exportTahun.value = tahun;
    if (exportDivisi) exportDivisi.value = divisi;
    if (exportStatus) exportStatus.value = status;

    if (startInput && endInput) {
        if (activeDateFilter) {
            startInput.value = activeDateFilter;
            endInput.value = activeDateFilter;
        } else {
            const mPad = String(bulan).padStart(2, '0');
            const lastDay = new Date(Number(tahun), Number(bulan), 0).getDate();
            startInput.value = `${tahun}-${mPad}-01`;
            endInput.value = `${tahun}-${mPad}-${String(lastDay).padStart(2, '0')}`;
        }
    }

    syncExportModalFields();
    document.getElementById('exportAbsensiModal')?.classList.remove('hidden');
};

window.closeExportAbsensiModal = function() {
    document.getElementById('exportAbsensiModal')?.classList.add('hidden');
};

window.submitCustomExportAbsensi = function() {
    const type = document.getElementById('export-type')?.value || 'daily';
    const mode = document.querySelector('input[name="export_period_mode"]:checked')?.value || 'range';
    const divisiId = document.getElementById('export-divisi')?.value || '';
    const status = document.getElementById('export-status')?.value || '';
    const search = document.getElementById('search-absensi')?.value.trim() || '';

    const params = {
        divisi_id: divisiId,
        search: search
    };

    if (type === 'monthly') {
        params.bulan = document.getElementById('export-bulan')?.value || '';
        params.tahun = document.getElementById('export-tahun')?.value || '';
    } else if (mode === 'range') {
        const start = document.getElementById('export-tanggal-mulai')?.value || '';
        const end = document.getElementById('export-tanggal-selesai')?.value || '';
        if (!start || !end) {
            showToast('Silakan pilih Dari Tanggal dan Sampai Tanggal.', 'error');
            return;
        }
        if (start > end) {
            showToast('Dari Tanggal tidak boleh lebih besar dari Sampai Tanggal.', 'error');
            return;
        }
        params.tanggal_mulai = start;
        params.tanggal_selesai = end;
        if (status) params.status = status;
    } else {
        params.bulan = document.getElementById('export-bulan')?.value || '';
        params.tahun = document.getElementById('export-tahun')?.value || '';
        if (status) params.status = status;
    }

    exportAbsensiExcel(type, params);
};

// Fungsi Global untuk Preview Foto
window.viewPhoto = function(url, title) {
    Swal.fire({
        title: title,
        imageUrl: url,
        imageAlt: 'Foto Absensi',
        imageHeight: 400,
        confirmButtonText: 'Tutup'
    });
};

function renderTopEmployees(data) {
    const container = document.getElementById('top-employees-list');
    if (!container) return;

    if (!data || data.length === 0) {
        container.innerHTML = '<div class="flex flex-col items-center justify-center h-40 text-gray-500"><i class="bi bi-people text-3xl mb-2 opacity-50"></i><p class="text-sm">Belum ada data kehadiran.</p></div>';
        return;
    }

    let html = '';
    data.forEach((emp, index) => {
        let rankClass = 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300';
        let rankIcon = `<span class="font-bold text-sm">#${index + 1}</span>`;

        if (index === 0) {
            rankClass = 'bg-yellow-100 text-yellow-600 dark:bg-yellow-900/30 dark:text-yellow-400';
            rankIcon = '<i class="bi bi-trophy-fill"></i>';
        } else if (index === 1) {
            rankClass = 'bg-gray-200 text-gray-600 dark:bg-gray-600 dark:text-gray-300';
            rankIcon = '<i class="bi bi-medal-fill"></i>';
        } else if (index === 2) {
            rankClass = 'bg-orange-100 text-orange-600 dark:bg-orange-900/30 dark:text-orange-400';
            rankIcon = '<i class="bi bi-award-fill"></i>';
        }

        const safeName = escapeHtmlAbsensi(emp.nama_lengkap);
        const avgMasuk = emp.avg_masuk ? escapeHtmlAbsensi(emp.avg_masuk.substring(0, 5)) : '-';
        const avgPulang = emp.avg_pulang ? escapeHtmlAbsensi(emp.avg_pulang.substring(0, 5)) : '-';

        html += `
            <div class="flex items-center justify-between p-3 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700/50 rounded-lg border border-gray-100 dark:border-gray-700 transition-colors shadow-sm">
                <div class="flex items-center gap-3 overflow-hidden">
                    <div class="flex-shrink-0 w-8 h-8 rounded-full flex items-center justify-center ${rankClass}">
                        ${rankIcon}
                    </div>
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white truncate" title="${safeName}">${safeName}</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Hadir: <span class="font-medium text-gray-700 dark:text-gray-300">${Number(emp.total_hadir) || 0} hari</span></p>
                    </div>
                </div>
                <div class="flex flex-col items-end gap-1 flex-shrink-0 pl-2">
                    <div class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium bg-green-50 text-green-700 dark:bg-green-900/20 dark:text-green-400 border border-green-100 dark:border-green-800" title="Rata-rata Jam Masuk">
                        <i class="bi bi-box-arrow-in-right mr-1"></i> ${avgMasuk}
                    </div>
                    <div class="inline-flex items-center px-2 py-0.5 rounded text-[10px] font-medium bg-red-50 text-red-700 dark:bg-red-900/20 dark:text-red-400 border border-red-100 dark:border-red-800" title="Rata-rata Jam Pulang">
                        <i class="bi bi-box-arrow-right mr-1"></i> ${avgPulang}
                    </div>
                </div>
            </div>
        `;
    });
    container.innerHTML = html;
}

function updateAbsensiSummary(summary, totalRecords, totalKaryawan) {
    let container = document.getElementById('absensi-summary');

    if (!container) {
        const tbody = document.getElementById('absensi-table-body');
        if (tbody) {
            const table = tbody.closest('table');
            if (table) {
                container = document.createElement('div');
                container.id = 'absensi-summary';
                container.className = 'mb-6';
                const target = table.parentElement.classList.contains('overflow-x-auto') ? table.parentElement : table;
                target.parentElement.insertBefore(container, target);
            }
        }
    }

    if (container) {
        const getPercent = (val) => totalRecords > 0 ? ((val / totalRecords) * 100).toFixed(1) : '0.0';

        container.innerHTML = `
            <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
                <div class="bg-white dark:bg-gray-800 p-4 rounded-lg shadow border border-gray-200 dark:border-gray-700 flex flex-col items-center justify-center">
                    <span class="text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Total Karyawan</span>
                    <span class="text-2xl font-bold text-gray-900 dark:text-white mt-1">${totalKaryawan ?? '-'}</span>
                    <span class="text-xs text-gray-400 mt-1">Aktif / Kontrak</span>
                </div>
                <div onclick="filterByStatus('hadir')" class="cursor-pointer hover:bg-green-50 dark:hover:bg-green-900/20 transition-colors bg-white dark:bg-gray-800 p-4 rounded-lg shadow border border-gray-200 dark:border-gray-700 flex flex-col items-center">
                    <span class="text-xs font-bold text-green-600 dark:text-green-400 uppercase tracking-wider">Hadir</span>
                    <span class="text-2xl font-bold text-gray-900 dark:text-white mt-1">${summary.hadir}</span>
                    <span class="text-xs font-medium text-green-600 dark:text-green-400 mt-1">${getPercent(summary.hadir)}%</span>
                </div>
                <div onclick="filterByStatus('sakit')" class="cursor-pointer hover:bg-blue-50 dark:hover:bg-blue-900/20 transition-colors bg-white dark:bg-gray-800 p-4 rounded-lg shadow border border-gray-200 dark:border-gray-700 flex flex-col items-center">
                    <span class="text-xs font-bold text-blue-600 dark:text-blue-400 uppercase tracking-wider">Sakit</span>
                    <span class="text-2xl font-bold text-gray-900 dark:text-white mt-1">${summary.sakit}</span>
                    <span class="text-xs font-medium text-blue-600 dark:text-blue-400 mt-1">${getPercent(summary.sakit)}%</span>
                </div>
                <div onclick="filterByStatus('izin')" class="cursor-pointer hover:bg-yellow-50 dark:hover:bg-yellow-900/20 transition-colors bg-white dark:bg-gray-800 p-4 rounded-lg shadow border border-gray-200 dark:border-gray-700 flex flex-col items-center">
                    <span class="text-xs font-bold text-yellow-600 dark:text-yellow-400 uppercase tracking-wider">Izin</span>
                    <span class="text-2xl font-bold text-gray-900 dark:text-white mt-1">${summary.izin}</span>
                    <span class="text-xs font-medium text-yellow-600 dark:text-yellow-400 mt-1">${getPercent(summary.izin)}%</span>
                </div>
                <div onclick="filterByStatus('alpa')" class="cursor-pointer hover:bg-red-50 dark:hover:bg-red-900/20 transition-colors bg-white dark:bg-gray-800 p-4 rounded-lg shadow border border-gray-200 dark:border-gray-700 flex flex-col items-center">
                    <span class="text-xs font-bold text-red-600 dark:text-red-400 uppercase tracking-wider">Alpa</span>
                    <span class="text-2xl font-bold text-gray-900 dark:text-white mt-1">${summary.alpa}</span>
                    <span class="text-xs font-medium text-red-600 dark:text-red-400 mt-1">${getPercent(summary.alpa)}%</span>
                </div>
            </div>
        `;
    }
}

window.filterByStatus = function(status) {
    const filterStatus = document.getElementById('filter-status-absensi');
    if (filterStatus) {
        filterStatus.value = status;
        activeDateFilter = null;
        loadAbsensi();
    }
};

function renderAbsensiChart(chartData) {
    const ctx = document.getElementById('absensi-chart');
    if (!ctx) return;

    const filterBulan = document.getElementById('filter-bulan').value;
    const filterTahun = document.getElementById('filter-tahun').value;
    const daysInMonth = new Date(filterTahun, filterBulan, 0).getDate();

    const labels = Array.from({length: daysInMonth}, (_, i) => i + 1);
    const dataHadir = new Array(daysInMonth).fill(0);
    const dataSakit = new Array(daysInMonth).fill(0);
    const dataIzin = new Array(daysInMonth).fill(0);
    const dataAlpa = new Array(daysInMonth).fill(0);

    if (chartData) {
        chartData.forEach(item => {
            const dayIndex = item.day - 1;
            if (dayIndex >= 0 && dayIndex < daysInMonth) {
                dataHadir[dayIndex] = parseInt(item.hadir, 10) || 0;
                dataSakit[dayIndex] = parseInt(item.sakit, 10) || 0;
                dataIzin[dayIndex] = parseInt(item.izin, 10) || 0;
                dataAlpa[dayIndex] = parseInt(item.alpa, 10) || 0;
            }
        });
    }

    if (absensiChartInstance) {
        absensiChartInstance.destroy();
    }

    absensiChartInstance = new Chart(ctx, {
        type: 'bar',
        data: {
            labels: labels,
            datasets: [
                { label: 'Hadir', data: dataHadir, backgroundColor: '#10B981', stack: 'Stack 0' },
                { label: 'Sakit', data: dataSakit, backgroundColor: '#3B82F6', stack: 'Stack 0' },
                { label: 'Izin', data: dataIzin, backgroundColor: '#F59E0B', stack: 'Stack 0' },
                { label: 'Alpa', data: dataAlpa, backgroundColor: '#EF4444', stack: 'Stack 0' }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: { legend: { position: 'bottom' }, tooltip: { mode: 'index', intersect: false } },
            scales: { x: { stacked: true, title: { display: true, text: 'Tanggal' } }, y: { stacked: true, beginAtZero: true, title: { display: true, text: 'Jumlah Karyawan' } } },
            onClick: (e, elements) => {
                if (elements.length > 0) {
                    const index = elements[0].index;
                    const datasetIndex = elements[0].datasetIndex;
                    const day = labels[index];
                    const month = document.getElementById('filter-bulan').value;
                    const year = document.getElementById('filter-tahun').value;

                    const dayStr = String(day).padStart(2, '0');
                    const monthStr = String(month).padStart(2, '0');

                    activeDateFilter = `${year}-${monthStr}-${dayStr}`;

                    const statuses = ['hadir', 'sakit', 'izin', 'alpa'];
                    const filterStatus = document.getElementById('filter-status-absensi');
                    if (filterStatus && statuses[datasetIndex]) filterStatus.value = statuses[datasetIndex];

                    loadAbsensi();
                }
            },
            onHover: (event, chartElement) => {
                event.native.target.style.cursor = chartElement[0] ? 'pointer' : 'default';
            }
        }
    });
}
