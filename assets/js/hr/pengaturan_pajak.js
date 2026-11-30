async function parsePajakJsonResponse(response) {
    const data = await response.json().catch(() => ({
        success: false,
        message: 'Respon server tidak valid.'
    }));
    if (!response.ok) {
        throw new Error(data.message || `Terjadi kesalahan (HTTP ${response.status}).`);
    }
    return data;
}

function appendPajakCsrf(formData) {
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

function initPengaturanPajakPage() {
    const form = document.getElementById('pajak-settings-form');
    if (!form) return;

    loadPajakSettings();

    const saveBtn = document.getElementById('save-pajak-btn');
    if (saveBtn) saveBtn.addEventListener('click', savePajakSettings);

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        savePajakSettings();
    });
}

function loadPajakSettings() {
    fetch(`${basePath}/api/hr/pengaturan-pajak`)
        .then(parsePajakJsonResponse)
        .then(res => {
            if (res.success && res.data) {
                const data = res.data;
                for (const key in data) {
                    const input = document.getElementById(key);
                    if (input) {
                        input.value = data[key];
                    }
                }
            } else {
                showToast(res.message || 'Gagal memuat pengaturan.', 'error');
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Gagal memuat pengaturan pajak.', 'error');
        });
}

function savePajakSettings() {
    const form = document.getElementById('pajak-settings-form');
    if (!form) return;

    const inputs = form.querySelectorAll('input[type="number"]');
    for (const input of inputs) {
        const val = input.value.trim();
        if (val === '' || isNaN(Number(val)) || Number(val) < 0) {
            showToast('Semua nilai PTKP dan tarif BPJS harus berupa angka minimal 0.', 'error');
            input.focus();
            return;
        }
    }

    const formData = new FormData(form);
    appendPajakCsrf(formData);

    const saveBtn = document.getElementById('save-pajak-btn');
    if (saveBtn) saveBtn.disabled = true;

    fetch(`${basePath}/api/hr/pengaturan-pajak`, { method: 'POST', body: formData })
        .then(parsePajakJsonResponse)
        .then(data => {
            if (data.success) {
                showToast(data.message || 'Pengaturan berhasil disimpan.', 'success');
            } else {
                showToast(data.message || 'Gagal menyimpan pengaturan.', 'error');
            }
        })
        .catch(error => {
            console.error('Error:', error);
            showToast(error.message || 'Terjadi kesalahan saat menyimpan pengaturan.', 'error');
        })
        .finally(() => {
            if (saveBtn) saveBtn.disabled = false;
        });
}
