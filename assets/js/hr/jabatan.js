const jabatanMap = new Map();

function escapeHtmlJabatan(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseJabatanResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initJabatanPage() {
    if (document.getElementById('jabatan-table-body')) {
        loadJabatan();

        const searchInput = document.getElementById('search-jabatan');
        if (searchInput) searchInput.addEventListener('input', debounce(loadJabatan, 500));

        const saveBtn = document.getElementById('save-jabatan-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveJabatan);

        const form = document.getElementById('jabatan-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveJabatan();
            });
        }
    }
}

function loadJabatan() {
    const search = document.getElementById('search-jabatan')?.value || '';
    const tbody = document.getElementById('jabatan-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/jabatan?search=${encodeURIComponent(search)}`)
        .then(parseJabatanResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="3" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlJabatan(data.message)}</td></tr>`;
                return;
            }

            jabatanMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="3" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Tidak ada data jabatan.</td></tr>';
                return;
            }

            const formatter = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 });

            data.data.forEach(item => {
                const id = Number(item.id);
                jabatanMap.set(id, item);
                const tunjangan = parseFloat(item.tunjangan) || 0;

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlJabatan(item.nama_jabatan)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right font-semibold text-gray-700 dark:text-gray-300">${formatter.format(tunjangan)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editJabatan(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteJabatan(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="3" class="px-6 py-4 text-center text-red-500">${escapeHtmlJabatan(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openJabatanModal(reset = true) {
    const form = document.getElementById('jabatan-form');
    const modal = document.getElementById('jabatanModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('jabatan-id').value = '';
        document.getElementById('jabatan-action').value = 'save';
        document.getElementById('modal-title').innerText = 'Tambah Jabatan';
    }
    modal.classList.remove('hidden');
}

function closeJabatanModal() {
    const modal = document.getElementById('jabatanModal');
    if (modal) modal.classList.add('hidden');
}

function editJabatan(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : jabatanMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire({ icon: 'error', title: 'Error', text: 'Data jabatan tidak ditemukan.', confirmButtonColor: '#EF4444' });
        return;
    }

    openJabatanModal(false);
    document.getElementById('jabatan-id').value = item.id ?? '';
    document.getElementById('jabatan-action').value = 'save';
    document.getElementById('modal-title').innerText = 'Edit Jabatan';
    document.getElementById('nama_jabatan').value = item.nama_jabatan ?? '';
    document.getElementById('tunjangan').value = parseFloat(item.tunjangan) || 0;
}

function saveJabatan() {
    const form = document.getElementById('jabatan-form');
    if (!form) return;

    const namaJabatan = document.getElementById('nama_jabatan')?.value.trim() || '';
    if (!namaJabatan) {
        Swal.fire({ icon: 'warning', title: 'Validasi Gagal', text: 'Nama jabatan wajib diisi.', confirmButtonColor: '#F59E0B' });
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_jabatan', namaJabatan);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-jabatan-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/jabatan`, { method: 'POST', body: formData })
        .then(parseJabatanResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeJabatanModal();
            loadJabatan();
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: data.message || 'Data jabatan berhasil disimpan',
                confirmButtonColor: '#10B981',
                timer: 2000,
                timerProgressBar: true
            });
        })
        .catch(error => {
            console.error('Error:', error);
            Swal.fire({ icon: 'error', title: 'Gagal', text: error.message, confirmButtonColor: '#EF4444' });
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteJabatan(id) {
    Swal.fire({
        title: 'Hapus Jabatan',
        text: 'Apakah Anda yakin ingin menghapus jabatan ini?',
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
        if (typeof addCsrfToken === 'function') addCsrfToken(formData);

        fetch(`${basePath}/api/hr/jabatan`, { method: 'POST', body: formData })
            .then(parseJabatanResponse)
            .then(data => {
                if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
                loadJabatan();
                Swal.fire({
                    icon: 'success',
                    title: 'Terhapus',
                    text: data.message || 'Data jabatan berhasil dihapus',
                    confirmButtonColor: '#10B981',
                    timer: 2000,
                    timerProgressBar: true
                });
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({ icon: 'error', title: 'Gagal', text: error.message, confirmButtonColor: '#EF4444' });
            });
    });
}
