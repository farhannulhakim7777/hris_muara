const requestSuratMap = new Map();

function escapeHtmlRequestSurat(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseRequestSuratResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function initRequestSuratPage() {
    loadRequestSurat();

    const filterStatus = document.getElementById('filter-status-surat');
    if (filterStatus) {
        filterStatus.addEventListener('change', loadRequestSurat);
    }

    const form = document.getElementById('process-request-form');
    if (form) {
        form.addEventListener('submit', submitProcessRequest);
    }
}

function loadRequestSurat() {
    const tbody = document.getElementById('request-surat-table-body');
    const status = document.getElementById('filter-status-surat')?.value || '';

    if (!tbody) return;

    fetch(`${basePath}/api/hr/request-surat?status=${encodeURIComponent(status)}`)
        .then(parseRequestSuratResponse)
        .then(res => {
            if (!res.success) {
                tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">${escapeHtmlRequestSurat(res.message || 'Gagal memuat data.')}</td></tr>`;
                return;
            }

            requestSuratMap.clear();

            if (!Array.isArray(res.data) || res.data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="px-6 py-4 text-center text-gray-500 dark:text-gray-400">Belum ada request surat.</td></tr>';
                return;
            }

            tbody.innerHTML = res.data.map(req => {
                const id = Number(req.id);
                requestSuratMap.set(id, req);

                let statusBadge = '';
                switch (req.status) {
                    case 'pending': statusBadge = '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-yellow-100 text-yellow-800">Pending</span>'; break;
                    case 'processed': statusBadge = '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-blue-100 text-blue-800">Diproses</span>'; break;
                    case 'completed': statusBadge = '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800">Selesai</span>'; break;
                    case 'rejected': statusBadge = '<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-red-100 text-red-800">Ditolak</span>'; break;
                }

                const jenisLabel = String(req.jenis_surat || '').replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
                const safeFilePath = req.file_path ? encodeURI(String(req.file_path)) : '';

                return `
                    <tr>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${new Date(req.created_at).toLocaleDateString('id-ID')}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">
                            ${escapeHtmlRequestSurat(req.nama_lengkap)}<br>
                            <span class="text-xs text-gray-500 font-normal">${escapeHtmlRequestSurat(req.nip)}</span>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${escapeHtmlRequestSurat(jenisLabel)}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400 truncate max-w-xs" title="${escapeHtmlRequestSurat(req.keterangan)}">${escapeHtmlRequestSurat(req.keterangan)}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-center">${statusBadge}</td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            <button type="button" onclick="openProcessModal(${id})" class="text-blue-600 hover:text-blue-900 dark:text-blue-400 dark:hover:text-blue-300">
                                <i class="bi bi-pencil-square"></i> Proses
                            </button>
                            ${safeFilePath ? `<a href="${basePath}/${safeFilePath}" target="_blank" class="ml-2 text-green-600 hover:text-green-900 dark:text-green-400" title="Lihat Surat"><i class="bi bi-file-earmark-pdf"></i></a>` : ''}
                        </td>
                    </tr>
                `;
            }).join('');
        })
        .catch(err => {
            console.error(err);
            tbody.innerHTML = `<tr><td colspan="6" class="px-6 py-4 text-center text-red-500">${escapeHtmlRequestSurat(err.message || 'Terjadi kesalahan sistem.')}</td></tr>`;
        });
}

function openProcessModal(idOrData) {
    const data = typeof idOrData === 'object' && idOrData !== null
        ? idOrData
        : requestSuratMap.get(Number(idOrData));

    if (!data) {
        showToast('Data request surat tidak ditemukan.', 'error');
        return;
    }

    document.getElementById('process_request_id').value = data.id ?? '';
    document.getElementById('detail_karyawan').textContent = data.nama_lengkap ?? '';
    document.getElementById('detail_jenis').textContent = String(data.jenis_surat || '').replace(/_/g, ' ').toUpperCase();
    document.getElementById('detail_keterangan').textContent = data.keterangan ?? '';

    document.getElementById('process_status').value = data.status === 'pending' ? 'processed' : data.status;
    document.getElementById('process_note').value = data.admin_note || '';

    toggleUploadField();
    openModal('processRequestModal');
}

function toggleUploadField() {
    const status = document.getElementById('process_status').value;
    const uploadContainer = document.getElementById('upload-surat-container');
    if (status === 'completed') {
        uploadContainer.classList.remove('hidden');
    } else {
        uploadContainer.classList.add('hidden');
    }
}

function submitProcessRequest(e) {
    e.preventDefault();
    const form = e.target;
    const formData = new FormData(form);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    const btn = form.querySelector('button[type="submit"]');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = 'Menyimpan...';

    fetch(`${basePath}/api/hr/request-surat`, {
        method: 'POST',
        body: formData
    })
        .then(parseRequestSuratResponse)
        .then(data => {
            if (data.success) {
                showToast(data.message, 'success');
                closeModal('processRequestModal');
                loadRequestSurat();
            } else {
                showToast(data.message || 'Gagal memproses request', 'error');
            }
        })
        .catch(error => {
            console.error(error);
            showToast(error.message || 'Terjadi kesalahan sistem', 'error');
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = originalText;
        });
}
