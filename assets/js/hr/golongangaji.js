const golonganGajiMap = new Map();

function escapeHtmlGolonganGaji(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function appendGolonganGajiCsrf(formData) {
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

async function parseGolonganGajiResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initGolonganGajiPage() {
    if (document.getElementById('golongan-gaji-table-body')) {
        loadGolonganGaji();

        const saveBtn = document.getElementById('save-golongan-gaji-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveGolonganGaji);

        const form = document.getElementById('golongan-gaji-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveGolonganGaji();
            });
        }
    }
}

function loadGolonganGaji() {
    const tbody = document.getElementById('golongan-gaji-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/golongan-gaji`)
        .then(parseGolonganGajiResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlGolonganGaji(data.message)}</td></tr>`;
                return;
            }

            golonganGajiMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Belum ada golongan gaji yang dibuat.</td></tr>';
                return;
            }

            const formatter = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 });

            data.data.forEach(item => {
                const id = Number(item.id);
                golonganGajiMap.set(id, item);

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlGolonganGaji(item.nama_golongan)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-right text-gray-500 dark:text-gray-400">${formatter.format(Number(item.gaji_pokok) || 0)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${escapeHtmlGolonganGaji(item.keterangan) || '-'}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editGolonganGaji(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteGolonganGaji(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="4" class="px-6 py-4 text-center text-red-500">${escapeHtmlGolonganGaji(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openGolonganGajiModal(reset = true) {
    const form = document.getElementById('golongan-gaji-form');
    const modal = document.getElementById('golonganGajiModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('golongan-gaji-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Golongan Gaji';
    }
    modal.classList.remove('hidden');
}

function closeGolonganGajiModal() {
    const modal = document.getElementById('golonganGajiModal');
    if (modal) modal.classList.add('hidden');
}

function editGolonganGaji(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : golonganGajiMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: 'Data golongan gaji tidak ditemukan. Silakan muat ulang halaman.',
            confirmButtonColor: '#EF4444'
        });
        return;
    }

    openGolonganGajiModal(false);
    document.getElementById('golongan-gaji-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Golongan Gaji';
    document.getElementById('nama_golongan').value = item.nama_golongan ?? '';
    document.getElementById('gaji_pokok').value = Number(item.gaji_pokok) || 0;
    document.getElementById('keterangan').value = item.keterangan ?? '';
}

function saveGolonganGaji() {
    const form = document.getElementById('golongan-gaji-form');
    if (!form) return;

    const namaGolongan = document.getElementById('nama_golongan')?.value.trim() || '';
    const gajiPokokRaw = document.getElementById('gaji_pokok')?.value ?? '';
    const gajiPokok = parseFloat(gajiPokokRaw);

    if (!namaGolongan) {
        Swal.fire({
            icon: 'warning',
            title: 'Validasi Gagal',
            text: 'Nama Golongan wajib diisi.',
            confirmButtonColor: '#F59E0B'
        });
        return;
    }

    if (gajiPokokRaw === '' || isNaN(gajiPokok) || gajiPokok < 0) {
        Swal.fire({
            icon: 'warning',
            title: 'Validasi Gagal',
            text: 'Gaji pokok harus berupa angka valid minimal 0.',
            confirmButtonColor: '#F59E0B'
        });
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_golongan', namaGolongan);
    appendGolonganGajiCsrf(formData);

    const saveBtn = document.getElementById('save-golongan-gaji-btn');
    if (saveBtn) saveBtn.disabled = true;

    Swal.fire({
        title: 'Menyimpan...',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    fetch(`${basePath}/api/hr/golongan-gaji`, { method: 'POST', body: formData })
        .then(parseGolonganGajiResponse)
        .then(data => {
            if (!data.success) {
                throw new Error(data.message || 'Gagal menyimpan data golongan gaji.');
            }
            closeGolonganGajiModal();
            loadGolonganGaji();
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: data.message || 'Data golongan gaji berhasil disimpan.',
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
                text: error.message || 'Terjadi kesalahan saat menyimpan data.',
                confirmButtonColor: '#EF4444'
            });
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}

function deleteGolonganGaji(id) {
    Swal.fire({
        title: 'Hapus Golongan Gaji',
        text: 'Apakah Anda yakin ingin menghapus golongan gaji ini?',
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
        appendGolonganGajiCsrf(formData);

        Swal.fire({
            title: 'Menghapus...',
            allowOutsideClick: false,
            didOpen: () => Swal.showLoading()
        });

        fetch(`${basePath}/api/hr/golongan-gaji`, { method: 'POST', body: formData })
            .then(parseGolonganGajiResponse)
            .then(data => {
                if (!data.success) {
                    throw new Error(data.message || 'Gagal menghapus data golongan gaji.');
                }
                loadGolonganGaji();
                Swal.fire({
                    icon: 'success',
                    title: 'Terhapus',
                    text: data.message || 'Data golongan gaji berhasil dihapus.',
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
