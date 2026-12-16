// @/Types/nickOrder.ts
export interface INick {
    id: number;
    account_name: string;
    account_password?: string | null; // Optional vì có thể không trả về trong listing
    price: number;
    image?: string;
    listing_type?: string;
    category?: {
        id: number;
        name: string;
    };
    attribute_cache_json?: string;
}

export interface IUser {
    id: number;
    name: string;
    email?: string;
}

export interface INickOrder {
    id: number;
    nick_id: number;
    buyer_id: number;
    seller_id: number;
    price: number;
    commission?: number;
    status: 'pending' | 'completed' | 'refunded';
    check_status: 'captured' | 'unchecked';
    handover_status: 'ready' | 'preparing' | 'waiting_admin';
    handover_reason: string | null;
    inventory_review: 'clear' | 'flagged' | 'unknown' | 'failed' | 'still_flagged' | null;
    recheck_at: string | null;
    can_manage_handover: boolean;
    auto_handover_phase?: 'inspect' | 'ready_change' | 'verify_change' | 'ready' | 'admin' | null;
    created_at: string;
    updated_at: string;

    // Relations
    nick?: INick;
    buyer?: IUser;
    seller?: IUser;
}