import { Head } from '@inertiajs/react';
import MarketLayout from '@/Layouts/MarketLayout';
import Icon from '@/Components/UI/Icon';
import VerifiedBadge from '@/Components/UI/VerifiedBadge';
import ProductGrid from '@/Components/Product/ProductGrid';
import { initials } from '@/Lib/format';

export default function Show({ seller, products }) {
    return (
        <MarketLayout>
            <Head title={`Penjual ${seller.name}`} />

            <div className="mx-auto w-full max-w-[1200px] px-margin-mobile py-8 md:px-margin md:py-12">
                <section className="rounded-2xl border border-outline-variant/40 bg-surface-container-lowest p-5 shadow-sm md:p-8">
                    <div className="flex flex-col gap-5 sm:flex-row sm:items-center">
                        {seller.avatar_url ? (
                            <img
                                src={seller.avatar_url}
                                alt={`Foto profil ${seller.name}`}
                                className="h-20 w-20 rounded-full object-cover"
                            />
                        ) : (
                            <div className="flex h-20 w-20 shrink-0 items-center justify-center rounded-full bg-primary-container font-headline-md text-headline-md font-bold text-white">
                                {initials(seller.name)}
                            </div>
                        )}
                        <div className="min-w-0 flex-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <h1 className="font-headline-lg text-headline-lg font-extrabold text-on-surface">
                                    {seller.name}
                                </h1>
                                {seller.ktm_verified && <VerifiedBadge />}
                            </div>
                            <p className="mt-1 flex items-center gap-1.5 text-body-md font-body-md text-on-surface-variant">
                                <Icon name="geo-alt-fill" className="text-primary-container" />
                                {seller.campus ?? 'Kampus belum dipilih'}
                            </p>
                            <p className="mt-1 text-body-sm font-body-sm text-outline">
                                Bergabung sejak {seller.member_since}
                            </p>
                        </div>
                        <div className="rounded-xl bg-surface-container-low px-5 py-4 sm:min-w-40 sm:text-center">
                            <p className="flex items-center gap-1.5 font-headline-md text-headline-md font-bold text-on-surface sm:justify-center">
                                <Icon name="star-fill" className="text-secondary" />
                                {seller.rating_average ?? '—'}
                            </p>
                            <p className="mt-1 text-body-sm font-body-sm text-on-surface-variant">
                                {seller.reviews_count} ulasan
                            </p>
                        </div>
                    </div>
                </section>

                <section className="mt-8">
                    <div className="mb-4 flex items-end justify-between gap-3">
                        <div>
                            <h2 className="font-headline-md text-headline-md font-bold text-on-surface">
                                Barang yang dijual
                            </h2>
                            <p className="mt-1 text-body-md font-body-md text-on-surface-variant">
                                {products.length} barang aktif
                            </p>
                        </div>
                    </div>

                    {products.length > 0 ? (
                        <ProductGrid products={products} showActions={false} />
                    ) : (
                        <div className="rounded-2xl border border-dashed border-outline-variant bg-surface-container-lowest px-4 py-14 text-center">
                            <Icon name="box-seam" className="text-[32px] text-outline" />
                            <p className="mt-2 font-headline-sm text-headline-sm font-semibold text-on-surface">
                                Belum ada barang aktif
                            </p>
                            <p className="text-body-md font-body-md text-on-surface-variant">
                                Barang yang sedang dijual penjual akan muncul di sini.
                            </p>
                        </div>
                    )}
                </section>
            </div>
        </MarketLayout>
    );
}
