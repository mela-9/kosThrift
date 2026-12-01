import { useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import Modal from '@/Components/Modal';
import FormField, { inputClass } from '@/Components/UI/FormField';

export default function DeleteUserForm() {
    const [confirmingUserDeletion, setConfirmingUserDeletion] = useState(false);
    const passwordInput = useRef(null);
    const { data, setData, delete: destroy, processing, reset, errors, clearErrors } = useForm({
        password: '',
    });

    const closeModal = () => {
        setConfirmingUserDeletion(false);
        clearErrors();
        reset();
    };

    const deleteUser = (event) => {
        event.preventDefault();
        destroy(route('profile.destroy'), {
            preserveScroll: true,
            onSuccess: closeModal,
            onError: () => passwordInput.current?.focus(),
            onFinish: () => reset(),
        });
    };

    return (
        <section>
            <header>
                <h2 className="font-headline-sm text-body-lg font-bold text-on-surface">Hapus Akun</h2>
                <p className="mt-1 text-body-md font-body-md text-on-surface-variant">
                    Penghapusan akun bersifat permanen. Masukkan password untuk mengonfirmasi tindakan ini.
                </p>
            </header>

            <button
                type="button"
                onClick={() => setConfirmingUserDeletion(true)}
                className="mt-5 inline-flex h-10 items-center rounded-xl border border-error/40 px-4 text-label-lg font-label-lg font-bold text-error hover:bg-error/5"
            >
                Hapus akun
            </button>

            <Modal show={confirmingUserDeletion} onClose={closeModal} maxWidth="md">
                <form onSubmit={deleteUser} className="space-y-5 bg-surface-container-lowest p-6">
                    <div>
                        <h2 className="font-headline-sm text-body-lg font-bold text-on-surface">
                            Yakin ingin menghapus akun?
                        </h2>
                        <p className="mt-1 text-body-md font-body-md text-on-surface-variant">
                            Tindakan ini tidak dapat dibatalkan.
                        </p>
                    </div>
                    <FormField label="Password" htmlFor="delete_password" error={errors.password} required>
                        <input
                            id="delete_password"
                            ref={passwordInput}
                            type="password"
                            value={data.password}
                            onChange={(event) => setData('password', event.target.value)}
                            autoComplete="current-password"
                            className={inputClass}
                        />
                    </FormField>
                    <div className="flex justify-end gap-2">
                        <button
                            type="button"
                            onClick={closeModal}
                            disabled={processing}
                            className="h-10 rounded-xl border border-outline-variant/60 px-4 text-label-lg font-label-lg font-bold text-on-surface-variant hover:bg-surface-container-low"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={processing}
                            className="h-10 rounded-xl bg-error px-4 text-label-lg font-label-lg font-bold text-white hover:bg-error/90 disabled:opacity-50"
                        >
                            Hapus akun
                        </button>
                    </div>
                </form>
            </Modal>
        </section>
    );
}
