const jenisCutiMap = new Map();

function escapeHtmlJenisCuti(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseJenisCutiResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initJenisCutiPage() {
    if (document.getElementById('jenis-cuti-table-body')) {
        loadJenisCuti();

        const saveBtn = document.getElementById('save-jenis-cuti-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveJenisCuti);

        const form = document.getElementById('jenis-cuti-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveJenisCuti();
            });
        }
    }
}

function loadJenisCuti() {
    const tbody = document.getElementById('jenis-cuti-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/jenis-cuti`)
        .then(parseJenisCutiResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlJenisCuti(data.message)}</td></tr>`;
                return;
            }

            jenisCutiMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Belum ada jenis cuti yang dibuat.</td></tr>';
                return;
            }

            data.data.forEach(item => {
                const id = Number(item.id);
                jenisCutiMap.set(id, item);

                const statusBadge = Number(item.is_active) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">Aktif</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">Non-Aktif</span>';

                const mengurangiBadge = Number(item.mengurangi_jatah_cuti) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">Ya</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300">Tidak</span>';

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlJenisCuti(item.nama_jenis)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${mengurangiBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${statusBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editJenisCuti(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteJenisCuti(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">${escapeHtmlJenisCuti(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openJenisCutiModal(reset = true) {
    const form = document.getElementById('jenis-cuti-form');
    const modal = document.getElementById('jenisCutiModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('jenis-cuti-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Jenis Cuti';
    }
    modal.classList.remove('hidden');
}

function closeJenisCutiModal() {
    const modal = document.getElementById('jenisCutiModal');
    if (modal) modal.classList.add('hidden');
}

function editJenisCuti(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : jenisCutiMap.get(Number(idOrItem));

    if (!item) {
        showToast('Data jenis cuti tidak ditemukan.', 'error');
        return;
    }

    openJenisCutiModal(false);
    document.getElementById('jenis-cuti-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Jenis Cuti';
    document.getElementById('nama_jenis').value = item.nama_jenis ?? '';
    document.getElementById('mengurangi_jatah_cuti').value = Number(item.mengurangi_jatah_cuti) === 0 ? '0' : '1';
    document.getElementById('is_active').value = Number(item.is_active) === 0 ? '0' : '1';
}

function saveJenisCuti() {
    const form = document.getElementById('jenis-cuti-form');
    if (!form) return;

    const namaJenis = document.getElementById('nama_jenis')?.value.trim() || '';
    if (!namaJenis) {
        showToast('Nama jenis cuti wajib diisi.', 'error');
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_jenis', namaJenis);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-jenis-cuti-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/jenis-cuti`, { method: 'POST', body: formData })
        .then(parseJenisCutiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeJenisCutiModal();
            loadJenisCuti();
            showToast(data.message || 'Data jenis cuti berhasil disimpan', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menyimpan data', 'error');
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteJenisCuti(id) {
    if (!confirm('Apakah Anda yakin ingin menghapus jenis cuti ini?')) return;

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    fetch(`${basePath}/api/hr/jenis-cuti`, { method: 'POST', body: formData })
        .then(parseJenisCutiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
            loadJenisCuti();
            showToast(data.message || 'Data jenis cuti berhasil dihapus', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menghapus data', 'error');
        });
}
