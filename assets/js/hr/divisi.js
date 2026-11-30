const divisiMap = new Map();

function escapeHtmlDivisi(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseDivisiResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initDivisiPage() {
    if (document.getElementById('divisi-table-body')) {
        loadDivisi();

        const searchInput = document.getElementById('search-divisi');
        if (searchInput) searchInput.addEventListener('input', debounce(loadDivisi, 500));

        const saveBtn = document.getElementById('save-divisi-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveDivisi);

        const form = document.getElementById('divisi-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveDivisi();
            });
        }
    }
}

function loadDivisi() {
    const search = document.getElementById('search-divisi')?.value || '';
    const tbody = document.getElementById('divisi-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/divisi?search=${encodeURIComponent(search)}`)
        .then(parseDivisiResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="2" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlDivisi(data.message)}</td></tr>`;
                return;
            }

            divisiMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="2" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Tidak ada data divisi.</td></tr>';
                return;
            }

            data.data.forEach(item => {
                const id = Number(item.id);
                divisiMap.set(id, item);

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlDivisi(item.nama_divisi)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editDivisi(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteDivisi(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="2" class="px-6 py-4 text-center text-red-500">${escapeHtmlDivisi(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openDivisiModal(reset = true) {
    const form = document.getElementById('divisi-form');
    const modal = document.getElementById('divisiModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('divisi-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Divisi';
    }
    modal.classList.remove('hidden');
}

function closeDivisiModal() {
    const modal = document.getElementById('divisiModal');
    if (modal) modal.classList.add('hidden');
}

function editDivisi(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : divisiMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire({ icon: 'error', title: 'Error', text: 'Data divisi tidak ditemukan.', confirmButtonColor: '#EF4444' });
        return;
    }

    openDivisiModal(false);
    document.getElementById('divisi-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Divisi';
    document.getElementById('nama_divisi').value = item.nama_divisi ?? '';
}

function saveDivisi() {
    const form = document.getElementById('divisi-form');
    if (!form) return;

    const namaDivisi = document.getElementById('nama_divisi')?.value.trim() || '';
    if (!namaDivisi) {
        Swal.fire({ icon: 'warning', title: 'Validasi Gagal', text: 'Nama divisi wajib diisi.', confirmButtonColor: '#F59E0B' });
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_divisi', namaDivisi);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-divisi-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/divisi`, { method: 'POST', body: formData })
        .then(parseDivisiResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeDivisiModal();
            loadDivisi();
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: data.message || 'Data divisi berhasil disimpan',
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

function deleteDivisi(id) {
    Swal.fire({
        title: 'Hapus Divisi',
        text: 'Apakah Anda yakin ingin menghapus divisi ini?',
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

        fetch(`${basePath}/api/hr/divisi`, { method: 'POST', body: formData })
            .then(parseDivisiResponse)
            .then(data => {
                if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
                loadDivisi();
                Swal.fire({
                    icon: 'success',
                    title: 'Terhapus',
                    text: data.message || 'Data divisi berhasil dihapus',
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
