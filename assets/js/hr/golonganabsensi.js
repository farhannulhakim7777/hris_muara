const golonganAbsensiMap = new Map();

function escapeHtmlGolonganAbsensi(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseGolonganAbsensiResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initGolonganAbsensiPage() {
    if (document.getElementById('golongan-table-body')) {
        loadGolongan();

        const searchInput = document.getElementById('search-golongan');
        if (searchInput) searchInput.addEventListener('input', debounce(loadGolongan, 500));

        const saveBtn = document.getElementById('save-golongan-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveGolongan);

        const form = document.getElementById('golongan-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveGolongan();
            });
        }
    }
}

function loadGolongan() {
    const search = document.getElementById('search-golongan')?.value || '';
    const tbody = document.getElementById('golongan-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/golongan-absensi?search=${encodeURIComponent(search)}`)
        .then(parseGolonganAbsensiResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="3" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlGolonganAbsensi(data.message)}</td></tr>`;
                return;
            }

            golonganAbsensiMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Tidak ada data golongan absensi.</td></tr>';
                return;
            }

            data.data.forEach(item => {
                const id = Number(item.id);
                golonganAbsensiMap.set(id, item);

                const statusBadge = Number(item.is_active) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">Aktif</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">Non-Aktif</span>';

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlGolonganAbsensi(item.nama_golongan)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${statusBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editGolongan(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteGolongan(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="3" class="px-6 py-4 text-center text-red-500">${escapeHtmlGolonganAbsensi(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openGolonganModal(reset = true) {
    const form = document.getElementById('golongan-form');
    const modal = document.getElementById('golonganModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('golongan-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Golongan';
    }
    modal.classList.remove('hidden');
}

function closeGolonganModal() {
    const modal = document.getElementById('golonganModal');
    if (modal) modal.classList.add('hidden');
}

function editGolongan(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : golonganAbsensiMap.get(Number(idOrItem));

    if (!item) {
        showToast('Data golongan absensi tidak ditemukan.', 'error');
        return;
    }

    openGolonganModal(false);
    document.getElementById('golongan-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Golongan';
    document.getElementById('nama_golongan').value = item.nama_golongan ?? '';
    document.getElementById('is_active').value = Number(item.is_active) === 0 ? '0' : '1';
}

function saveGolongan() {
    const form = document.getElementById('golongan-form');
    if (!form) return;

    const namaGolongan = document.getElementById('nama_golongan')?.value.trim() || '';
    if (!namaGolongan) {
        showToast('Nama golongan wajib diisi.', 'error');
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_golongan', namaGolongan);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-golongan-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/golongan-absensi`, { method: 'POST', body: formData })
        .then(parseGolonganAbsensiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeGolonganModal();
            loadGolongan();
            showToast(data.message || 'Data golongan berhasil disimpan', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menyimpan data', 'error');
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteGolongan(id) {
    if (!confirm('Apakah Anda yakin ingin menghapus golongan ini?')) return;

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    fetch(`${basePath}/api/hr/golongan-absensi`, { method: 'POST', body: formData })
        .then(parseGolonganAbsensiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
            loadGolongan();
            showToast(data.message || 'Data golongan berhasil dihapus', 'success');
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal menghapus data', 'error');
        });
}
