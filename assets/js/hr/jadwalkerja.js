const jadwalMap = new Map();

function escapeHtmlJadwal(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function appendCsrfToken(formData) {
    if (typeof addCsrfToken === 'function') {
        addCsrfToken(formData);
    }
    if (!formData.has('csrf_token') || !formData.get('csrf_token')) {
        const token = (typeof getCsrfToken === 'function' ? getCsrfToken() : '')
            || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
            || '';
        if (token) formData.set('csrf_token', token);
    }
}

async function parseJsonResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initJadwalKerjaPage() {
    if (document.getElementById('jadwal-table-body')) {
        loadJadwal();

        const saveBtn = document.getElementById('save-jadwal-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveJadwal);

        const form = document.getElementById('jadwal-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveJadwal();
            });
        }
    }
}

function loadJadwal() {
    const tbody = document.getElementById('jadwal-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/jadwal-kerja`)
        .then(parseJsonResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="5" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlJadwal(data.message)}</td></tr>`;
                return;
            }

            jadwalMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Belum ada jadwal kerja yang dibuat.</td></tr>';
                return;
            }

            data.data.forEach(item => {
                const id = Number(item.id);
                jadwalMap.set(id, item);

                const statusBadge = Number(item.is_active) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">Aktif</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">Non-Aktif</span>';

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlJadwal(item.nama_jadwal)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center text-sm text-gray-500 dark:text-gray-400">${escapeHtmlJadwal(item.jam_masuk)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center text-sm text-gray-500 dark:text-gray-400">${escapeHtmlJadwal(item.jam_pulang)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${statusBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editJadwal(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteJadwal(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="5" class="px-6 py-4 text-center text-red-500">${escapeHtmlJadwal(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openJadwalModal(reset = true) {
    const form = document.getElementById('jadwal-form');
    const modal = document.getElementById('jadwalModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('jadwal-id').value = '';
        document.getElementById('is_active').value = '1';
        document.getElementById('modal-title').innerText = 'Tambah Jadwal Kerja';
    }
    modal.classList.remove('hidden');
}

function closeJadwalModal() {
    const modal = document.getElementById('jadwalModal');
    if (modal) modal.classList.add('hidden');
}

function editJadwal(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : jadwalMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: 'Data jadwal kerja tidak ditemukan. Silakan muat ulang halaman.',
            confirmButtonColor: '#EF4444'
        });
        return;
    }

    openJadwalModal(false);
    document.getElementById('jadwal-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Jadwal Kerja';
    document.getElementById('nama_jadwal').value = item.nama_jadwal ?? '';
    document.getElementById('jam_masuk').value = String(item.jam_masuk ?? '').slice(0, 5);
    document.getElementById('jam_pulang').value = String(item.jam_pulang ?? '').slice(0, 5);
    document.getElementById('is_active').value = Number(item.is_active) === 0 ? '0' : '1';
}

function saveJadwal() {
    const form = document.getElementById('jadwal-form');
    if (!form) return;

    const currentId = Number(document.getElementById('jadwal-id')?.value || 0);
    const namaJadwal = document.getElementById('nama_jadwal')?.value.trim() || '';
    const jamMasuk = document.getElementById('jam_masuk')?.value.trim() || '';
    const jamPulang = document.getElementById('jam_pulang')?.value.trim() || '';

    if (!namaJadwal) {
        Swal.fire({
            icon: 'warning',
            title: 'Data Belum Lengkap',
            text: 'Nama jadwal kerja wajib diisi.',
            confirmButtonText: 'Mengerti',
            confirmButtonColor: '#F59E0B'
        });
        return;
    }

    if (!jamMasuk || !jamPulang) {
        Swal.fire({
            icon: 'warning',
            title: 'Data Belum Lengkap',
            text: 'Jam masuk dan jam pulang wajib diisi.',
            confirmButtonText: 'Mengerti',
            confirmButtonColor: '#F59E0B'
        });
        return;
    }

    // Cek duplikasi nama jadwal di client-side sebelum mengirim ke server
    const normalizedName = namaJadwal.toLowerCase();
    for (const [id, existing] of jadwalMap.entries()) {
        if (id !== currentId && String(existing.nama_jadwal || '').trim().toLowerCase() === normalizedName) {
            Swal.fire({
                icon: 'warning',
                title: 'Jadwal Sudah Ada',
                html: `Nama jadwal <strong>${escapeHtmlJadwal(namaJadwal)}</strong> sudah terdaftar.<br><span class="text-sm text-gray-500">Silakan gunakan nama jadwal yang lain.</span>`,
                confirmButtonText: 'Mengerti',
                confirmButtonColor: '#F59E0B'
            });
            return;
        }
    }

    const formData = new FormData(form);
    formData.set('nama_jadwal', namaJadwal);
    appendCsrfToken(formData);

    const saveBtn = document.getElementById('save-jadwal-btn');
    if (saveBtn) saveBtn.disabled = true;

    Swal.fire({
        title: 'Menyimpan...',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    fetch(`${basePath}/api/hr/jadwal-kerja`, { method: 'POST', body: formData })
        .then(parseJsonResponse)
        .then(data => {
            if (!data.success) {
                throw new Error(data.message || 'Gagal menyimpan data jadwal.');
            }
            closeJadwalModal();
            loadJadwal();
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: data.message || 'Data jadwal berhasil disimpan.',
                confirmButtonColor: '#10B981',
                timer: 2000,
                timerProgressBar: true
            });
        })
        .catch(error => {
            console.error('Error:', error);
            const msg = error.message || 'Terjadi kesalahan saat menyimpan data.';
            const isDuplicate = /sudah digunakan|sudah ada/i.test(msg);
            Swal.fire({
                icon: isDuplicate ? 'warning' : 'error',
                title: isDuplicate ? 'Jadwal Sudah Ada' : 'Tidak Dapat Menyimpan',
                text: msg,
                confirmButtonText: 'Mengerti',
                confirmButtonColor: isDuplicate ? '#F59E0B' : '#EF4444'
            });
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteJadwal(id) {
    Swal.fire({
        title: 'Hapus Jadwal Kerja',
        text: 'Apakah Anda yakin ingin menghapus jadwal ini?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#EF4444',
        cancelButtonColor: '#6B7280',
        confirmButtonText: 'Ya, Hapus',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (!result.isConfirmed) return;

        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        appendCsrfToken(formData);

        Swal.fire({
            title: 'Menghapus...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        fetch(`${basePath}/api/hr/jadwal-kerja`, { method: 'POST', body: formData })
            .then(parseJsonResponse)
            .then(data => {
                if (!data.success) {
                    throw new Error(data.message || 'Gagal menghapus data jadwal.');
                }
                loadJadwal();
                Swal.fire({
                    icon: 'success',
                    title: 'Terhapus',
                    text: data.message || 'Data jadwal berhasil dihapus.',
                    confirmButtonColor: '#10B981',
                    timer: 2000,
                    timerProgressBar: true
                });
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Gagal',
                    text: error.message || 'Terjadi kesalahan saat menghapus data.',
                    confirmButtonColor: '#EF4444'
                });
            });
    });
}
