// InterFaces/category.ts
import { IGameType } from "./gametype";

export interface ICategory {
    id: number;
    game_type_id: number;
    name: string;
    slug?: string;
    image_url?: string;
    template: string;
    is_public?: boolean;
    status: 'active' | 'inactive' | 'maintenance';
    sort_order: number;
    auto_capture_type?: 'mid' | 'newborn' | 'items' | 'event_items' | null;
    auto_server_game_id?: number | null;
    auto_server_id?: number | null;
    auto_server_index?: number | null;
    games_count?: number;
    created_at: string;
    updated_at: string;

    // Relations
    game_type?: IGameType;
}

export interface ICategoryFormData {
    game_type_id: number | null;
    name: string;
    slug?: string;
    image?: string;
    template: string;
    is_public: boolean;
    status: 'active' | 'inactive' | 'maintenance';
    sort_order: number;
    auto_capture_type?: 'mid' | 'newborn' | 'items' | 'event_items' | null;
    auto_server_game_id?: number | null;
    auto_server_id?: number | null;
    auto_server_index?: number | null;
}

export interface ICategoryFilters {
    search?: string;
    status?: 'active' | 'inactive' | 'maintenance';
    is_public?: boolean;
    game_type_id?: number;
}
