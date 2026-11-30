const komponenMap = new Map();

function escapeHtmlKomponen(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseKomponenResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initKomponenGajiPage() {
    if (document.getElementById('komponen-table-body')) {
        loadKomponen();

        const saveBtn = document.getElementById('save-komponen-btn');
        if (saveBtn) saveBtn.addEventListener('click', saveKomponen);

        const form = document.getElementById('komponen-form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                saveKomponen();
            });
        }
    }
}

function loadKomponen() {
    const tbody = document.getElementById('komponen-table-body');
    if (!tbody) return;

    fetch(`${basePath}/api/hr/komponen-gaji`)
        .then(parseKomponenResponse)
        .then(data => {
            if (!data.success) {
                tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">Gagal memuat data: ${escapeHtmlKomponen(data.message)}</td></tr>`;
                return;
            }

            komponenMap.clear();
            tbody.innerHTML = '';

            if (!Array.isArray(data.data) || data.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Belum ada komponen gaji yang dibuat.</td></tr>';
                return;
            }

            const formatter = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 });

            data.data.forEach(item => {
                const id = Number(item.id);
                komponenMap.set(id, item);

                const jenisBadge = item.jenis === 'pendapatan'
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">Pendapatan</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">Potongan</span>';

                const tipeBadge = item.tipe_hitung === 'harian'
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200">Harian</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">Bulanan</span>';

                const defaultBadge = Number(item.is_default) === 1
                    ? '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200">Ya</span>'
                    : '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300">Tidak</span>';

                const row = `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlKomponen(item.nama_komponen)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${jenisBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${tipeBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm text-gray-500 dark:text-gray-400">${formatter.format(Number(item.nilai_default) || 0)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${defaultBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="editKomponen(${id})" class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300 mr-3">Edit</button>
                            <button type="button" onclick="deleteKomponen(${id})" class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300">Hapus</button>
                        </td>
                    </tr>
                `;
                tbody.insertAdjacentHTML('beforeend', row);
            });
        })
        .catch(error => {
            console.error('Error:', error);
            tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">${escapeHtmlKomponen(error.message || 'Terjadi kesalahan saat memuat data.')}</td></tr>`;
        });
}

function openKomponenModal(reset = true) {
    const form = document.getElementById('komponen-form');
    const modal = document.getElementById('komponenModal');
    if (!form || !modal) return;

    if (reset) {
        form.reset();
        document.getElementById('komponen-id').value = '';
        document.getElementById('modal-title').innerText = 'Tambah Komponen Gaji';
    }
    modal.classList.remove('hidden');
}

function closeKomponenModal() {
    const modal = document.getElementById('komponenModal');
    if (modal) modal.classList.add('hidden');
}

function editKomponen(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : komponenMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire({ icon: 'error', title: 'Error', text: 'Data komponen tidak ditemukan.', confirmButtonColor: '#EF4444' });
        return;
    }

    openKomponenModal(false);
    document.getElementById('komponen-id').value = item.id ?? '';
    document.getElementById('modal-title').innerText = 'Edit Komponen Gaji';
    document.getElementById('nama_komponen').value = item.nama_komponen ?? '';
    document.getElementById('jenis').value = item.jenis ?? 'pendapatan';
    document.getElementById('tipe_hitung').value = item.tipe_hitung || 'bulanan';
    document.getElementById('nilai_default').value = parseFloat(item.nilai_default) || 0;
    document.getElementById('is_default').value = Number(item.is_default) === 1 ? '1' : '0';
}

function saveKomponen() {
    const form = document.getElementById('komponen-form');
    if (!form) return;

    const namaKomponen = document.getElementById('nama_komponen')?.value.trim() || '';
    if (!namaKomponen) {
        Swal.fire({ icon: 'warning', title: 'Validasi Gagal', text: 'Nama komponen wajib diisi.', confirmButtonColor: '#F59E0B' });
        return;
    }

    const formData = new FormData(form);
    formData.set('nama_komponen', namaKomponen);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const saveBtn = document.getElementById('save-komponen-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/komponen-gaji`, { method: 'POST', body: formData })
        .then(parseKomponenResponse)
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Gagal menyimpan data.');
            closeKomponenModal();
            loadKomponen();
            Swal.fire({
                icon: 'success',
                title: 'Berhasil',
                text: data.message || 'Data komponen berhasil disimpan',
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

function deleteKomponen(id) {
    Swal.fire({
        title: 'Hapus Komponen',
        text: 'Apakah Anda yakin ingin menghapus komponen ini?',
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

        fetch(`${basePath}/api/hr/komponen-gaji`, { method: 'POST', body: formData })
            .then(parseKomponenResponse)
            .then(data => {
                if (!data.success) throw new Error(data.message || 'Gagal menghapus data.');
                loadKomponen();
                Swal.fire({
                    icon: 'success',
                    title: 'Terhapus',
                    text: data.message || 'Data komponen berhasil dihapus',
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
