import { useForm } from '@inertiajs/react';
import FormField from '@/Components/UI/FormField';
import PasswordInput from '@/Components/UI/PasswordInput';

export default function UpdatePasswordForm() {
    const { data, setData, put, reset, errors, processing, recentlySuccessful } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const updatePassword = (event) => {
        event.preventDefault();
        put(route('password.update'), {
            preserveScroll: true,
            onSuccess: () => reset(),
        });
    };

    return (
        <section>
            <header>
                <h2 className="font-headline-sm text-body-lg font-bold text-on-surface">Ubah Password</h2>
                <p className="mt-1 text-body-md font-body-md text-on-surface-variant">
                    Gunakan password yang kuat untuk menjaga keamanan akunmu.
                </p>
            </header>

            <form onSubmit={updatePassword} className="mt-6 space-y-5">
                <FormField label="Password saat ini" htmlFor="current_password" error={errors.current_password} required>
                    <PasswordInput
                        id="current_password"
                        value={data.current_password}
                        onChange={(value) => setData('current_password', value)}
                        autoComplete="current-password"
                        invalid={Boolean(errors.current_password)}
                    />
                </FormField>
                <FormField label="Password baru" htmlFor="password" error={errors.password} required>
                    <PasswordInput
                        id="password"
                        value={data.password}
                        onChange={(value) => setData('password', value)}
                        autoComplete="new-password"
                        invalid={Boolean(errors.password)}
                    />
                </FormField>
                <FormField
                    label="Konfirmasi password baru"
                    htmlFor="password_confirmation"
                    error={errors.password_confirmation}
                    required
                >
                    <PasswordInput
                        id="password_confirmation"
                        value={data.password_confirmation}
                        onChange={(value) => setData('password_confirmation', value)}
                        autoComplete="new-password"
                        invalid={Boolean(errors.password_confirmation)}
                    />
                </FormField>
                <div className="flex items-center gap-4">
                    <button
                        type="submit"
                        disabled={processing}
                        className="inline-flex h-11 items-center rounded-xl bg-primary-container px-5 text-label-lg font-label-lg font-bold text-white hover:bg-tertiary disabled:opacity-50"
                    >
                        Simpan password
                    </button>
                    {recentlySuccessful && (
                        <p className="text-body-sm font-body-sm font-semibold text-emerald-700">Password diperbarui.</p>
                    )}
                </div>
            </form>
        </section>
    );
}
