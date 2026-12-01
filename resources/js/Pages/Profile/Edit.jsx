import { Head } from '@inertiajs/react';
import MarketLayout from '@/Layouts/MarketLayout';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';

function ProfileCard({ children }) {
    return (
        <div className="rounded-2xl border border-outline-variant/40 bg-surface-container-lowest p-5 shadow-sm md:p-8">
            {children}
        </div>
    );
}

export default function Edit({ mustVerifyEmail, status, campuses }) {
    return (
        <MarketLayout>
            <Head title="Pengaturan Profil" />

            <div className="mx-auto w-full max-w-[900px] px-margin-mobile py-8 md:px-margin md:py-12">
                <header className="mb-6">
                    <p className="text-label-md font-label-md uppercase text-primary-container">Akun</p>
                    <h1 className="mt-1 font-headline-lg text-headline-lg font-extrabold text-on-surface">
                        Pengaturan Profil
                    </h1>
                    <p className="mt-2 text-body-md font-body-md text-on-surface-variant">
                        Kelola informasi, keamanan, dan akun KosThrift-mu.
                    </p>
                </header>

                <div className="space-y-5">
                    <ProfileCard>
                        <UpdateProfileInformationForm
                            campuses={campuses}
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                        />
                    </ProfileCard>
                    <ProfileCard>
                        <UpdatePasswordForm />
                    </ProfileCard>
                    <ProfileCard>
                        <DeleteUserForm />
                    </ProfileCard>
                </div>
            </div>
        </MarketLayout>
    );
}
