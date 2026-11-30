function escapeHtmlCoa(value) {
    if (value === null || value === undefined) return '';
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

async function parseCoaJsonResponse(response) {
    const result = await response.json().catch(() => ({
        status: 'error',
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(result.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return result;
}

function initCoaPage() {
    const treeContainer = document.getElementById('coa-tree-container');
    const modalEl = document.getElementById('coaModal');
    const form = document.getElementById('coa-form');
    const saveBtn = document.getElementById('save-coa-btn');
    const addBtn = document.getElementById('add-coa-btn');

    if (!treeContainer || !modalEl || !form || !saveBtn || !addBtn) return;

    let flatAccounts = [];

    function buildTree(list, parentId = null) {
        const children = list.filter(item => item.parent_id == parentId);
        if (children.length === 0) return null;

        return children.map(child => ({
            ...child,
            children: buildTree(list, child.id)
        }));
    }

    function renderTree(nodes, container, level = 0) {
        const ul = document.createElement('ul');
        ul.className = `list-none ${level > 0 ? 'ml-6 mt-2 border-l border-gray-200 dark:border-gray-700 pl-4' : 'space-y-2'}`;

        nodes.forEach(node => {
            const li = document.createElement('li');
            li.className = 'mb-1';
            const id = Number(node.id);
            li.innerHTML = `
                <div class="flex justify-between items-center p-3 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-lg shadow-sm hover:shadow-md transition-shadow">
                    <div>
                        <span class="font-semibold text-gray-900 dark:text-white">${escapeHtmlCoa(node.kode_akun)}</span> - <span class="text-gray-800 dark:text-gray-200">${escapeHtmlCoa(node.nama_akun)}</span>
                        <small class="text-gray-500 dark:text-gray-400 ml-1">(${escapeHtmlCoa(node.tipe_akun)})</small>
                        ${Number(node.is_kas) === 1 ? '<span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-800 ml-2">Akun Kas</span>' : ''}
                    </div>
                    <div class="flex gap-2">
                        <button type="button" class="text-blue-600 hover:text-blue-900 edit-btn" data-id="${id}" title="Edit"><i class="bi bi-pencil-fill"></i></button>
                        <button type="button" class="text-red-600 hover:text-red-900 delete-btn" data-id="${id}" data-nama="${escapeHtmlCoa(node.nama_akun)}" title="Hapus"><i class="bi bi-trash-fill"></i></button>
                    </div>
                </div>
            `;
            ul.appendChild(li);

            if (node.children) {
                renderTree(node.children, li, level + 1);
            }
        });
        container.appendChild(ul);
    }

    function populateParentDropdown(selectedId = null, excludeId = null) {
        const parentSelect = document.getElementById('parent_id');
        if (!parentSelect) return;
        parentSelect.innerHTML = '<option value="">-- Akun Induk (Root) --</option>';
        flatAccounts.forEach(acc => {
            if (excludeId !== null && Number(acc.id) === Number(excludeId)) return;
            const option = new Option(`${acc.kode_akun} - ${acc.nama_akun}`, acc.id);
            if (acc.id == selectedId) option.selected = true;
            parentSelect.add(option);
        });
    }

    async function loadCoaData() {
        treeContainer.innerHTML = '<div class="text-center p-5"><div class="animate-spin rounded-full h-8 w-8 border-b-2 border-primary mx-auto"></div></div>';
        try {
            const response = await fetch(`${basePath}/api/coa`);
            const result = await parseCoaJsonResponse(response);
            if (result.status !== 'success') throw new Error(result.message);

            flatAccounts = Array.isArray(result.data) ? result.data : [];
            const tree = buildTree(flatAccounts);
            treeContainer.innerHTML = '';
            if (tree) {
                renderTree(tree, treeContainer);
            } else {
                treeContainer.innerHTML = '<div class="bg-blue-50 dark:bg-blue-900/30 text-blue-700 dark:text-blue-200 p-4 rounded-md text-center">Bagan Akun masih kosong.</div>';
            }
            populateParentDropdown();
        } catch (error) {
            treeContainer.innerHTML = `<div class="bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-200 p-4 rounded-md text-center">Gagal memuat data: ${escapeHtmlCoa(error.message)}</div>`;
        }
    }

    async function handleSaveCoa() {
        const kodeAkun = document.getElementById('kode_akun')?.value.trim() || '';
        const namaAkun = document.getElementById('nama_akun')?.value.trim() || '';
        const tipeAkun = document.getElementById('tipe_akun')?.value || '';

        if (!kodeAkun || !namaAkun || !tipeAkun) {
            showToast('Kode, Nama, dan Tipe Akun wajib diisi.', 'error');
            return;
        }

        const formData = new FormData(form);
        formData.set('kode_akun', kodeAkun);
        formData.set('nama_akun', namaAkun);
        if (typeof addCsrfToken === 'function') addCsrfToken(formData);

        const originalBtnHtml = saveBtn.innerHTML;
        saveBtn.disabled = true;
        saveBtn.innerHTML = `<svg class="animate-spin -ml-1 mr-3 h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg> Menyimpan...`;

        try {
            const response = await fetch(`${basePath}/api/coa`, { method: 'POST', body: formData });
            const result = await parseCoaJsonResponse(response);
            showToast(result.message, result.status === 'success' ? 'success' : 'error');
            if (result.status === 'success') {
                closeModal('coaModal');
                loadCoaData();
            }
        } catch (error) {
            showToast(error.message || 'Terjadi kesalahan jaringan.', 'error');
        } finally {
            saveBtn.disabled = false;
            saveBtn.innerHTML = originalBtnHtml;
        }
    }

    saveBtn.addEventListener('click', handleSaveCoa);
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        handleSaveCoa();
    });

    treeContainer.addEventListener('click', async (e) => {
        const editBtn = e.target.closest('.edit-btn');
        if (editBtn) {
            const id = editBtn.dataset.id;
            const formData = new FormData();
            formData.append('action', 'get_single');
            formData.append('id', id);
            if (typeof addCsrfToken === 'function') addCsrfToken(formData);

            try {
                const response = await fetch(`${basePath}/api/coa`, { method: 'POST', body: formData });
                const result = await parseCoaJsonResponse(response);
                if (result.status === 'success' && result.data) {
                    document.getElementById('coaModalLabel').textContent = 'Edit Akun';
                    form.reset();
                    const acc = result.data;
                    document.getElementById('coa-id').value = acc.id;
                    document.getElementById('coa-action').value = 'update';
                    populateParentDropdown(acc.parent_id, acc.id);
                    document.getElementById('kode_akun').value = acc.kode_akun;
                    document.getElementById('nama_akun').value = acc.nama_akun;
                    document.getElementById('tipe_akun').value = acc.tipe_akun;
                    document.getElementById('is_kas').checked = (Number(acc.is_kas) === 1);
                    openModal('coaModal');
                } else {
                    showToast(result.message || 'Gagal mengambil data akun.', 'error');
                }
            } catch (error) {
                showToast(error.message || 'Gagal mengambil data akun.', 'error');
            }
        }

        const deleteBtn = e.target.closest('.delete-btn');
        if (deleteBtn) {
            const { id, nama } = deleteBtn.dataset;
            if (confirm(`Yakin ingin menghapus akun "${nama}"?`)) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', id);
                if (typeof addCsrfToken === 'function') addCsrfToken(formData);

                try {
                    const response = await fetch(`${basePath}/api/coa`, { method: 'POST', body: formData });
                    const result = await parseCoaJsonResponse(response);
                    showToast(result.message, result.status === 'success' ? 'success' : 'error');
                    if (result.status === 'success') loadCoaData();
                } catch (error) {
                    showToast(error.message || 'Gagal menghapus akun.', 'error');
                }
            }
        }
    });

    addBtn.addEventListener('click', () => {
        document.getElementById('coaModalLabel').textContent = 'Tambah Akun Baru';
        form.reset();
        document.getElementById('coa-id').value = '';
        document.getElementById('coa-action').value = 'add';
        populateParentDropdown();
        openModal('coaModal');
    });

    loadCoaData();
}
