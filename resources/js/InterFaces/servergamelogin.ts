export interface IServerGameLogin {
    id: number;
    name: string;
    ip: string;
    port: string;
    server_id: number | null;
    display_server_name?: string | null;
    created_at: string;
    updated_at: string;
}

