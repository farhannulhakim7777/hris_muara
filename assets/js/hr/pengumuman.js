const pengumumanMap = new Map();

function escapeHtmlPengumuman(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parsePengumumanResponse(response) {
    const result = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(result.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return result;
}

async function initPengumumanPage() {
    loadPengumuman();

    const form = document.getElementById('pengumuman-form');
    if (form) {
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const formData = new FormData(e.target);
            if (typeof addCsrfToken === 'function') addCsrfToken(formData);
            try {
                const response = await fetch(`${basePath}/api/hr/pengumuman`, {
                    method: 'POST',
                    body: formData
                });
                const result = await parsePengumumanResponse(response);
                if (result.success) {
                    Swal.fire('Berhasil', result.message, 'success');
                    closeModal('pengumumanModal');
                    loadPengumuman();
                } else {
                    Swal.fire('Error', result.message || 'Gagal menyimpan pengumuman.', 'error');
                }
            } catch (error) {
                console.error(error);
                Swal.fire('Error', error.message || 'Terjadi kesalahan saat menyimpan.', 'error');
            }
        });
    }
}

async function loadPengumuman() {
    const tbody = document.getElementById('pengumuman-table-body');
    if (!tbody) return;

    try {
        const response = await fetch(`${basePath}/api/hr/pengumuman?action=list`);
        const result = await parsePengumumanResponse(response);

        pengumumanMap.clear();

        if (result.success && Array.isArray(result.data) && result.data.length > 0) {
            tbody.innerHTML = result.data.map(item => {
                const id = Number(item.id);
                pengumumanMap.set(id, item);

                const isPublished = Number(item.is_published) === 1;
                const statusBadge = isPublished
                    ? `<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-green-100 text-green-800">Published</span>`
                    : `<span class="px-2 inline-flex text-xs leading-5 font-semibold rounded-full bg-gray-100 text-gray-800">Draft</span>`;

                return `
                <tr>
                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900 dark:text-white">${escapeHtmlPengumuman(item.judul)}</td>
                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${escapeHtmlPengumuman(item.created_by_name)}</td>
                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 dark:text-gray-400">${escapeHtmlPengumuman(formatDate(item.created_at))}</td>
                    <td class="px-6 py-4 whitespace-nowrap text-center">${statusBadge}</td>
                    <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                        <button type="button" onclick="togglePublish(${id}, ${isPublished ? 0 : 1})" class="text-blue-600 hover:text-blue-900 mr-2" title="${isPublished ? 'Unpublish' : 'Publish'}"><i class="bi bi-send-fill"></i></button>
                        <button type="button" onclick="editPengumuman(${id})" class="text-indigo-600 hover:text-indigo-900 mr-2" title="Edit"><i class="bi bi-pencil-fill"></i></button>
                        <button type="button" onclick="deletePengumuman(${id})" class="text-red-600 hover:text-red-900" title="Hapus"><i class="bi bi-trash-fill"></i></button>
                    </td>
                </tr>
            `;
            }).join('');
        } else {
            tbody.innerHTML = '<tr><td colspan="5" class="text-center py-4 text-gray-500">Belum ada pengumuman.</td></tr>';
        }
    } catch (error) {
        console.error(error);
        tbody.innerHTML = `<tr><td colspan="5" class="text-center py-4 text-red-500">${escapeHtmlPengumuman(error.message || 'Gagal memuat pengumuman.')}</td></tr>`;
    }
}

function openPengumumanModal() {
    document.getElementById('pengumuman-form').reset();
    document.getElementById('pengumuman_id').value = '';
    document.getElementById('modal-title').textContent = 'Buat Pengumuman Baru';
    document.getElementById('current-attachment').innerHTML = '';
    openModal('pengumumanModal');
}

function editPengumuman(idOrItem) {
    const item = typeof idOrItem === 'object' && idOrItem !== null
        ? idOrItem
        : pengumumanMap.get(Number(idOrItem));

    if (!item) {
        Swal.fire('Error', 'Data pengumuman tidak ditemukan.', 'error');
        return;
    }

    document.getElementById('pengumuman_id').value = item.id ?? '';
    document.getElementById('judul').value = item.judul ?? '';
    document.getElementById('isi').value = item.isi ?? '';
    document.getElementById('is_published').checked = Number(item.is_published) === 1;

    const attachmentInfo = document.getElementById('current-attachment');
    if (item.lampiran_file) {
        const safePath = encodeURI(String(item.lampiran_file));
        const fileName = escapeHtmlPengumuman(String(item.lampiran_file).split('/').pop());
        attachmentInfo.innerHTML = `Lampiran saat ini: <a href="${basePath}/${safePath}" target="_blank" class="text-blue-500 hover:underline">${fileName}</a>. Kosongkan jika tidak ingin mengubah.`;
    } else {
        attachmentInfo.innerHTML = '';
    }

    document.getElementById('modal-title').textContent = 'Edit Pengumuman';
    openModal('pengumumanModal');
}

async function deletePengumuman(id) {
    if (!confirm('Hapus pengumuman ini?')) return;
    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('id', id);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    try {
        const response = await fetch(`${basePath}/api/hr/pengumuman`, { method: 'POST', body: formData });
        const result = await parsePengumumanResponse(response);
        if (result.success) {
            showToast(result.message || 'Pengumuman berhasil dihapus.', 'success');
            loadPengumuman();
        } else {
            showToast(result.message || 'Gagal menghapus pengumuman.', 'error');
        }
    } catch (error) {
        console.error(error);
        showToast(error.message || 'Gagal menghapus pengumuman.', 'error');
    }
}

async function togglePublish(id, status) {
    const actionText = status === 1 ? 'mempublikasikan' : 'menyimpan sebagai draft';
    if (!confirm(`Anda yakin ingin ${actionText} pengumuman ini?`)) return;

    const formData = new FormData();
    formData.append('action', 'toggle_publish');
    formData.append('id', id);
    formData.append('status', status);
    if (typeof addCsrfToken === 'function') addCsrfToken(formData);

    try {
        const response = await fetch(`${basePath}/api/hr/pengumuman`, { method: 'POST', body: formData });
        const result = await parsePengumumanResponse(response);
        if (result.success) {
            showToast(result.message, 'success');
            loadPengumuman();
        } else {
            showToast(result.message || 'Gagal mengubah status.', 'error');
        }
    } catch (error) {
        console.error(error);
        showToast(error.message || 'Gagal mengubah status.', 'error');
    }
}
