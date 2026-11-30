const statusAbsensiMap = new Map();

function escapeHtmlStatusAbsensi(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseStatusAbsensiResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initStatusAbsensiPage() {
    if (document.getElementById('status-table-body')) {
        loadStatus();

        const saveBtn = document.getElementById('save-status-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveStatus);

        const form = document.getElementById('status-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveStatus();
            });
        }
    }
}

function loadStatus() {
    const tbody = document.getElementById('status-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/status-absensi`)
        .then(parseStatusAbsensiResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlStatusAbsensi(data.message)}</td></tr>`;
                return;
            }

            statusAbsensiMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Tidak ada data status absensi.</td></tr>';
                return;
            }

            data.data.forEach(item => {
                const id = Number(item.id);
                statusAbsensiMap.set(id, item);

                const statusAktifBadge = Number(item.is_active) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">Aktif</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">Non-Aktif</span>';

                const contohBadge = `<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full ${escapeHtmlStatusAbsensi(item.badge_class)}">${escapeHtmlStatusAbsensi(item.nama_status)}</span>`;

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlStatusAbsensi(item.nama_status)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${contohBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${statusAktifBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editStatus(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteStatus(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">${escapeHtmlStatusAbsensi(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openStatusModal(reset = true) {
    const form = document.getElementById('status-form');
    const modal = document.getElementById('statusModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('status-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Status Absensi';
    }
    modal.classList.remove('hidden');
}

function closeStatusModal() {
    const modal = document.getElementById('statusModal');
    if (modal) modal.classList.add('hidden');
}

function editStatus(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : statusAbsensiMap.get(Number(idOrItem));

    if (!item) {
        showToast('Data status absensi tidak ditemukan.', 'error');
        return;
    }

    openStatusModal(false);
    document.getElementById('status-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Status Absensi';
    document.getElementById('nama_status').value = item.nama_status ?? '';
    document.getElementById('badge_class').value = item.badge_class ?? '';
    document.getElementById('is_active').value = Number(item.is_active) === 0 ? '0' : '1';
}

function saveStatus() {
    const form = document.getElementById('status-form');
    if (!form) return;

    const namaStatus = document.getElementById('nama_status')?.value.trim() || '';
    const badgeClass = document.getElementById('badge_class')?.value.trim() || '';
    if (!namaStatus || !badgeClass) {
        showToast('Nama status dan kelas badge wajib diisi.', 'error');
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_status', namaStatus);
    formData.set('badge_class', badgeClass);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-status-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/status-absensi`, { method: 'POST', body: formData })
        .then(parseStatusAbsensiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeStatusModal();
            loadStatus();
            showToast(data.message || 'Data status berhasil disimpan', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menyimpan data', 'error');
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteStatus(id) {
    if (!confirm('Apakah Anda yakin ingin menghapus status ini?')) return;

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    fetch(`${basePath}/api/hr/status-absensi`, { method: 'POST', body: formData })
        .then(parseStatusAbsensiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
            loadStatus();
            showToast(data.message || 'Data status berhasil dihapus', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menghapus data', 'error');
        });
}
