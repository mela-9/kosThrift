import { Transition } from '@headlessui/react';
import { Link, useForm, usePage } from '@inertiajs/react';
import CampusSelect from '@/Components/UI/CampusSelect';
import FormField, { inputClass } from '@/Components/UI/FormField';

export default function UpdateProfileInformationForm({ campuses, mustVerifyEmail, status }) {
    const user = usePage().props.auth.user;
    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: user.name,
        email: user.email,
        campus_id: user.campus_id ?? '',
    });

    const submit = (event) => {
        event.preventDefault();
        patch(route('profile.update'), { preserveScroll: true });
    };

    return (
        <section>
            <header>
                <h2 className="font-headline-sm text-body-lg font-bold text-on-surface">Informasi Profil</h2>
                <p className="mt-1 text-body-md font-body-md text-on-surface-variant">
                    Perbarui nama, email, dan kampus yang terhubung dengan akunmu.
                </p>
            </header>

            <form onSubmit={submit} className="mt-6 space-y-5">
                <FormField label="Nama" htmlFor="name" error={errors.name} required>
                    <input
                        id="name"
                        value={data.name}
                        onChange={(event) => setData('name', event.target.value)}
                        autoComplete="name"
                        required
                        className={inputClass}
                    />
                </FormField>

                <FormField label="Email" htmlFor="email" error={errors.email} required>
                    <input
                        id="email"
                        type="email"
                        value={data.email}
                        onChange={(event) => setData('email', event.target.value)}
                        autoComplete="username"
                        required
                        className={inputClass}
                    />
                </FormField>

                <CampusSelect
                    campuses={campuses}
                    value={data.campus_id}
                    onChange={(value) => setData('campus_id', value)}
                    error={errors.campus_id}
                />

                {mustVerifyEmail && user.email_verified_at === null && (
                    <div className="rounded-xl bg-secondary-container/30 p-3 text-body-md font-body-md text-on-secondary-container">
                        Email-mu belum diverifikasi.{' '}
                        <Link
                            href={route('verification.send')}
                            method="post"
                            as="button"
                            className="font-bold underline"
                        >
                            Kirim ulang tautan verifikasi
                        </Link>
                        {status === 'verification-link-sent' && (
                            <p className="mt-1 font-semibold">Tautan verifikasi baru telah dikirim.</p>
                        )}
                    </div>
                )}

                <div className="flex items-center gap-4">
                    <button
                        type="submit"
                        disabled={processing}
                        className="inline-flex h-11 items-center rounded-xl bg-primary-container px-5 text-label-lg font-label-lg font-bold text-white transition-colors hover:bg-tertiary disabled:opacity-50"
                    >
                        {processing ? 'Menyimpan...' : 'Simpan perubahan'}
                    </button>
                    <Transition
                        show={recentlySuccessful}
                        enter="transition ease-in-out"
                        enterFrom="opacity-0"
                        leave="transition ease-in-out"
                        leaveTo="opacity-0"
                    >
                        <p className="text-body-sm font-body-sm font-semibold text-emerald-700">Tersimpan.</p>
                    </Transition>
                </div>
            </form>
        </section>
    );
}
