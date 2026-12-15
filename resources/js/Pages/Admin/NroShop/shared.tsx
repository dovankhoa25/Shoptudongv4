import { Tag } from 'antd';
import { NroIcon, type NroItem } from '@/Components/Nro/NroSnapshot';
import type { Account, Listing } from './types';

export const base = '/admin/nro-shop';

/** One label per state. Two phrasings for the same state is what made the old page confusing. */
export const statusName: Record<string, string> = {
    awaiting_receipt: 'Chưa nhận đồ',
    expired: 'Hết phiên chờ',
    cancelled: 'Đã hủy',
    queued: 'Chờ tool',
    processing: 'Đang xử lý',
    completed: 'Hoàn tất',
    review: 'Chờ đối soát',
    failed: 'Thất bại',
    refunded: 'Đã hoàn tiền',
    active: 'Đang bán',
    paused: 'Tạm dừng',
    draft: 'Nháp',
    sold: 'Đã bán hết',
    archived: 'Đã thu hồi',
};

export const publishStatusName: Record<string, string> = {
    waiting_snapshot: 'Chờ lấy dữ liệu → tự đăng',
    needs_attention: 'Thiếu dữ liệu, chờ bổ sung',
    scan_failed: 'Lấy dữ liệu thất bại',
    publish_failed: 'Đăng tin thất bại',
    published: 'Đã đăng bán',
    login_blocked: 'Bị chặn đăng nhập',
};

export const money = (price: string | number) => `${Number(price).toLocaleString('vi-VN')}đ`;

export const dateTime = (value?: string | null) => (value ? new Date(value).toLocaleString('vi-VN') : '—');

export const isSold = (a: Account) => a.status === 'sold';

/** Accent-insensitive search, so "sao" matches "sáo" and "do" matches "đồ". */
export const searchText = (s: string) =>
    s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');

export function ItemStrip({ items }: { items: { item: NroItem; quantity: number }[] }) {
    if (!items.length) return null;

    return (
        <div className="mt-1 flex flex-wrap gap-1">
            {items.map((i, n) => (
                <span key={n} title={`${i.item.name} × ${i.quantity}`}>
                    <NroIcon item={i.item} size={30} />
                    <span className="block text-center text-xs">×{i.quantity.toLocaleString('vi-VN')}</span>
                </span>
            ))}
        </div>
    );
}

export function ListingAvailability({ listing }: { listing: Listing }) {
    if (listing.status === 'sold') {
        return (
            <span className="text-xs text-slate-500 dark:text-slate-400">
                {listing.lastOrderStatus === 'refunded'
                    ? 'Đơn đã hoàn tiền · Không còn gói nguyên vẹn để bán'
                    : 'Đã ẩn khỏi shop · Theo dõi tại Đơn giao đồ'}
            </span>
        );
    }

    return (
        <div className="min-w-40 text-xs">
            <strong className="text-sm">{listing.available.toLocaleString('vi-VN')} gói có thể mua</strong>
            <div>{listing.stockMode === 'auto' ? 'Tự động theo tồn kho' : `Cố định · còn ${listing.packagesRemaining ?? 1} gói`}</div>
            {listing.policyBlocked && <Tag color="red">Bị chặn quyền bán</Tag>}
            <div className="mt-1 text-slate-500 dark:text-slate-400">
                Tồn chưa giữ cho đơn: {listing.stockAvailable ?? listing.available} gói
            </div>
            {listing.unavailableReasons?.map(reason => (
                <div key={reason} className="mt-1 text-amber-600 dark:text-amber-400">
                    {reason}
                </div>
            ))}
        </div>
    );
}
