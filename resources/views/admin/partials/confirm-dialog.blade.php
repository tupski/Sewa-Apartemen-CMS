{{-- Dialog konfirmasi bersama untuk form/button ber-atribut data-confirm.
     Menggantikan confirm() bawaan browser: pesan dari atribut (termasuk nama
     item), tombol batal fokus duluan, Esc/batal tidak menjalankan apa pun. --}}
<div x-data="adminConfirmDialog()" x-init="init()" x-show="open" x-cloak
     class="fixed inset-0 z-[9999] flex items-center justify-center px-4"
     role="alertdialog" aria-modal="true" aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-message">
    <div class="absolute inset-0 bg-gray-900/50" @click="cancel()"></div>
    <div class="relative w-full max-w-md rounded-xl bg-white p-6 shadow-xl dark:bg-gray-800">
        <h2 id="admin-confirm-title" class="mb-2 text-lg font-semibold text-gray-900 dark:text-white" x-text="title"></h2>
        <p id="admin-confirm-message" class="mb-6 text-sm leading-relaxed text-gray-600 dark:text-gray-400" x-text="message"></p>
        <div class="flex items-center justify-end gap-3">
            <button type="button" x-ref="cancelBtn" @click="cancel()"
                    class="rounded-lg bg-gray-100 px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-200 focus:outline-none focus:ring-2 focus:ring-gray-400 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600">
                Batal
            </button>
            <button type="button" @click="proceed()"
                    :class="danger ? 'bg-red-600 hover:bg-red-700 focus:ring-red-500' : 'bg-blue-600 hover:bg-blue-700 focus:ring-blue-500'"
                    class="rounded-lg px-4 py-2 text-sm font-medium text-white transition focus:outline-none focus:ring-2 focus:ring-offset-2 dark:focus:ring-offset-gray-800"
                    x-text="confirmLabel"></button>
        </div>
    </div>
</div>

<script>
function adminConfirmDialog() {
    return {
        open: false,
        title: 'Konfirmasi',
        message: '',
        confirmLabel: 'Ya, lanjutkan',
        danger: true,
        _form: null,
        _trigger: null,
        init() {
            document.addEventListener('submit', (event) => {
                const form = event.target;
                if (form.matches('form[data-confirm]') && !form.dataset.confirmBypass) {
                    event.preventDefault();
                    this.ask(form.dataset.confirm, form, event.submitter || null);
                }
            }, true);
            document.addEventListener('click', (event) => {
                const button = event.target.closest('button[data-confirm], a[data-confirm]');
                if (!button) return;
                const form = button.closest('form');
                if (form && !form.dataset.confirmBypass) {
                    event.preventDefault();
                    this.ask(button.dataset.confirm, form, button);
                }
            }, true);
            document.addEventListener('keydown', (event) => {
                if (this.open && event.key === 'Escape') this.cancel();
            });
        },
        ask(message, form, trigger) {
            this.message = message;
            this.danger = /hapus|delete|cancel|batalkan/i.test(message);
            this.title = this.danger ? 'Konfirmasi tindakan' : 'Konfirmasi';
            this.confirmLabel = this.danger ? 'Ya, lanjutkan' : 'Ya';
            this._form = form;
            this._trigger = trigger;
            this.open = true;
            this.$nextTick(() => this.$refs.cancelBtn.focus());
        },
        cancel() {
            this.open = false;
            if (this._trigger) this._trigger.focus();
            this._form = null;
        },
        proceed() {
            const form = this._form;
            this.open = false;
            if (!form) return;
            form.dataset.confirmBypass = '1';
            form.requestSubmit();
            delete form.dataset.confirmBypass;
        },
    };
}
</script>
