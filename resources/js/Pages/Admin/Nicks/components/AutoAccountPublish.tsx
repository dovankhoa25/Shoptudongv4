import { useCallback, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { CircleCheck, Clock3, Layers3, LoaderCircle, LockKeyhole, RefreshCw, Search, UserRound } from 'lucide-react';
import { Alert, Button, Card, Checkbox, Empty, Form, Grid, Input, InputNumber, Modal, Pagination, Popconfirm, Segmented, Select, Space, Table, Tag, message, theme } from 'antd';
import { router } from '@inertiajs/react';
import BulkAutoAccountPublish from './BulkAutoAccountPublish';
import AutoImageRefreshModal from './AutoImageRefreshModal';

export const accountAutoBase = '/admin/games/accounts/auto';
export const captureLabels: Record<string, string> = {
    mid: 'Acc tầm trung', newborn: 'Acc sơ sinh', items: 'Bán đồ', event_items: 'Acc vật phẩm sự kiện',
};
export interface AutoCategory {
    id: number; name: string; capture_type: string;
}
export interface AutoConfig {
    can_bulk_create?: boolean;
    can_use_password_codes?: boolean;
    password_codes?: string[];
    password_codes_ready?: string[];
    categories: AutoCategory[];
    loginServers: { id: number; name: string; ip: string; port: number | string; server_id: number | null; display_server_name: string | null; available: boolean }[];
    servers: { id: number; name: string; name_view?: string }[];
}
interface AutoJob {
    id: number; account_name: string; category_id: number; categoryName?: string;
    user_id?: number; created_by?: { id: number; username: string | null } | null;
    price: number; description?: string | null; future_chest: boolean; status: string;
    error_code?: string | null; error_message?: string | null; progress_message?: string | null; message?: string | null;
    nick_id?: number | null; image_refresh_nick_id?: number | null; created_at?: string; updated_at?: string;
    server_game_id?: number | null; server_id?: number | null; server_index?: number | null;
}
interface AutoPage { data: AutoJob[]; current_page: number; total: number; per_page: number; last_page: number; }
interface Draft {
    account_name: string; account_password?: string; capture_password?: string; price: number; description?: string;
    category_id: number; server_game_id: number; future_chest?: boolean;
}
const emptyPage: AutoPage = { data: [], current_page: 1, total: 0, per_page: 20, last_page: 1 };
const editableStates = ['waiting_retry', 'rejected', 'failed'];
const statuses: Record<string, { label: string; color: string }> = {
    queued: { label: 'Chờ web_auto', color: 'default' },
    processing: { label: 'Đang xử lý', color: 'processing' },
    capturing: { label: 'Đang chụp ảnh', color: 'processing' },
    uploading: { label: 'Đang tải ảnh', color: 'processing' },
    waiting_retry: { label: 'Chờ đăng lại', color: 'warning' },
    rejected: { label: 'Cần sửa thông tin', color: 'error' },
    failed: { label: 'Đăng chưa hoàn tất', color: 'error' },
    published: { label: 'Đã đăng bán', color: 'success' },
    cancelled: { label: 'Đã hủy', color: 'default' },
};
const failures: Record<string, string> = {
    invalid_credentials: 'Sai tài khoản hoặc mật khẩu.',
    no_character: 'Tài khoản chưa có nhân vật trên server này.',
    network_exhausted: 'Đã thử hết proxy và IP máy nhưng chưa kết nối được.',
};

type StatusFilter = 'all' | 'unpublished' | 'active' | 'credentials' | 'no_character' | 'retry' | 'published' | 'cancelled';
type JobCounts = Record<StatusFilter, number>;
interface JobFilters {
    filter: StatusFilter;
    q: string;
    server_game_id?: number;
    category_id?: number;
}
const initialFilters: JobFilters = { filter: 'all', q: '' };
const counters = [
    { key: 'all', label: 'Tất cả', icon: Layers3, color: 'text-slate-600 dark:text-slate-300' },
    { key: 'unpublished', label: 'Chưa đăng xong', icon: Clock3, color: 'text-amber-700 dark:text-amber-400' },
    { key: 'active', label: 'Chờ / đang xử lý', icon: LoaderCircle, color: 'text-blue-600 dark:text-blue-400' },
    { key: 'published', label: 'Đã đăng bán', icon: CircleCheck, color: 'text-emerald-700 dark:text-emerald-400' },
] as const;
const detailFilters = [
    { key: 'credentials', label: 'Sai tài khoản hoặc mật khẩu', color: 'text-red-700 dark:text-red-400' },
    { key: 'no_character', label: 'Chưa có nhân vật', color: 'text-orange-700 dark:text-orange-400' },
    { key: 'retry', label: 'Cần đăng lại', color: 'text-amber-700 dark:text-amber-400' },
    { key: 'cancelled', label: 'Đã hủy', color: 'text-slate-600 dark:text-slate-300' },
] as const;
const filterStyle = (selected: boolean) => selected
    ? 'border-blue-500 bg-blue-50 text-blue-800 dark:border-blue-400 dark:bg-blue-500/15 dark:text-blue-200'
    : 'border-slate-200 hover:border-blue-400 dark:border-white/15 dark:hover:border-blue-400';
function JobDashboard({ counts, filter, onSelect }: { counts: JobCounts | null; filter: StatusFilter; onSelect: (key: StatusFilter) => void }) {
    const count = (key: StatusFilter) => counts?.[key].toLocaleString('vi-VN') ?? '—';
    return <div role="group" aria-label="Lọc theo trạng thái" className="mb-3 space-y-2">
        <div className="grid grid-cols-2 gap-2 lg:grid-cols-4">
            {counters.map(({ key, label, color, icon: Icon }) => (
                <button type="button" key={key} aria-pressed={filter === key} onClick={() => onSelect(key)}
                    className={`rounded-lg border px-3 py-2 text-left transition-colors ${filterStyle(filter === key)}`}>
                    <span className="flex items-center justify-between gap-1 text-xs font-medium">
                        {label}<Icon size={15} aria-hidden className={`hidden sm:block ${color}`} />
                    </span>
                    <span className={`mt-1 block text-xl font-semibold leading-tight tabular-nums ${color}`}>{count(key)}</span>
                </button>
            ))}
        </div>
        <div className="flex flex-wrap gap-2">
            {detailFilters.map(({ key, label, color }) => (
                <button type="button" key={key} aria-pressed={filter === key} onClick={() => onSelect(key)}
                    className={`inline-flex items-center gap-2 rounded-md border px-2.5 py-1.5 text-xs transition-colors ${filterStyle(filter === key)}`}>
                    {label}<strong className={`tabular-nums ${color}`}>{count(key)}</strong>
                </button>
            ))}
        </div>
    </div>;
}

function errorText(error: unknown, fallback: string): string {
    if (!axios.isAxiosError(error)) return fallback;
    const details = error.response?.data?.errors;
    return details ? Object.values(details).flat().join(' ') : error.response?.data?.message || fallback;
}

const passwordCodes = ['null', 'null1', 'null2', 'null3', 'null4', 'null5'];

function PasswordCodeSettings({ configured, ready, disabled, onSaved }: {
    configured: string[]; ready: string[]; disabled: boolean; onSaved: (codes: string[], ready: string[]) => void;
}) {
    const { token } = theme.useToken();
    const [open, setOpen] = useState(false);
    const [saving, setSaving] = useState(false);
    const [form] = Form.useForm<{ code: string; account_password: string }>();
    const code = Form.useWatch('code', form);
    const close = () => { form.resetFields(); setOpen(false); };
    const save = async (values: { code: string; account_password: string }) => {
        if (saving) return;
        setSaving(true);
        try {
            const { data } = await axios.put(`${accountAutoBase}/password-codes`, values);
            if (!data.success || !Array.isArray(data.password_codes)) throw new Error('Unexpected response');
            onSaved(data.password_codes, Array.isArray(data.password_codes_ready) ? data.password_codes_ready : []);
            message.success(`Đã lưu mã ${values.code}.`);
            close();
        } catch (error) {
            message.error(errorText(error, 'Chưa lưu được mã mật khẩu.'));
        } finally { setSaving(false); }
    };
    return <>
        <Button icon={<LockKeyhole size={14} />} size="small" disabled={disabled} onClick={() => setOpen(true)}>
            Mã mật khẩu
        </Button>
        <Modal open={open} title="Mã mật khẩu của tôi" onCancel={close} onOk={() => form.submit()}
            okText="Lưu mã" cancelText="Hủy" confirmLoading={saving} closable={!saving} keyboard={!saving}
            maskClosable={!saving} cancelButtonProps={{ disabled: saving }} destroyOnHidden width={440}>
            <p className="mb-4 text-sm text-slate-600 dark:text-slate-300">
                Mỗi mã chỉ dùng cho acc tầm trung (#1) do bạn đăng tự động. Mật khẩu được lưu mã hóa để chụp acc và đổi mật khẩu khi khách đã thanh toán.
            </p>
            <Form name="autoPasswordCode" form={form} layout="vertical" onFinish={save} disabled={saving}
                initialValues={{ code: 'null' }} className="auto-publish-fields"
                style={{ '--credential-bg': token.colorBgContainer, '--credential-fg': token.colorText } as React.CSSProperties}>
                <Form.Item name="code" label="Mã mật khẩu">
                    <Select onChange={() => form.resetFields(['account_password'])}
                        options={passwordCodes.map(value => ({ value, label: value + (ready.includes(value) ? ' · Sẵn sàng' : configured.includes(value) ? ' · Cần lưu lại' : ' · Chưa đặt') }))} />
                </Form.Item>
                <Form.Item name="account_password" label={configured.includes(code) ? 'Mật khẩu thay thế' : 'Mật khẩu game'}
                    rules={[{ required: true, whitespace: true, message: 'Nhập mật khẩu cho mã này.' }]}>
                    <Input.Password autoComplete="new-password" maxLength={64} placeholder="Nhập mật khẩu game" />
                </Form.Item>
                {configured.includes(code) && <Alert type="warning" showIcon message={`Lưu sẽ thay thế mật khẩu của mã ${code}.`} />}
            </Form>
        </Modal>
    </>;
}

function CaptureFields({ config, editing = false, disabled = false }: { config: AutoConfig; editing?: boolean; disabled?: boolean }) {
    const { token } = theme.useToken();
    const form = Form.useFormInstance();
    const categoryId = Form.useWatch('category_id', form);
    const category = config.categories.find(item => item.id === categoryId);
    const loginId = Form.useWatch('server_game_id', form);
    const loginServer = config.loginServers.find(item => item.id === loginId);
    const profile = category?.capture_type;
    const codes = config.password_codes ?? [];
    const canUseCodes = config.can_use_password_codes && categoryId === 1;
    const password = Form.useWatch('account_password', form);
    const useCode = canUseCodes && passwordCodes.includes(password) && codes.includes(password);
    const readyCodes = config.password_codes_ready ?? [];
    useEffect(() => { if (category && profile !== 'mid') form.setFieldValue('future_chest', false); }, [category, profile, form]);
    return <>
        <div className="auto-publish-fields grid grid-cols-1 gap-x-4 md:grid-cols-2"
            style={{ '--credential-bg': token.colorBgContainer, '--credential-fg': token.colorText } as React.CSSProperties}>
            <Form.Item name="account_name" label="Tài khoản game" rules={[{ required: true, whitespace: true, message: 'Nhập tài khoản game.' }]}>
                <Input prefix={<UserRound aria-hidden size={15} className="text-slate-400" />}
                    placeholder="Nhập tài khoản game" autoComplete="off" maxLength={191} disabled={disabled} />
            </Form.Item>
            <Form.Item name="account_password" label={editing ? 'Mật khẩu mới (để trống nếu giữ nguyên)' : 'Mật khẩu game'}
                dependencies={['category_id']} validateTrigger="onBlur"
                extra={canUseCodes && <span className="text-xs">{codes.length
                    ? `Mã đã lưu cho acc chờ bàn giao · ${codes.join(', ')}`
                    : 'Bạn có thể đặt mã riêng tại mục Mã mật khẩu.'}</span>}
                rules={[
                    { required: !editing, message: 'Nhập mật khẩu game.' },
                    { validator: async (_, value) => {
                        if (!passwordCodes.includes(value)) return;
                        if (!config.can_use_password_codes) throw new Error('Bạn chưa có quyền sử dụng mã mật khẩu.');
                        if (form.getFieldValue('category_id') !== 1) throw new Error('Mã mật khẩu chỉ dùng cho danh mục #1.');
                        if (!readyCodes.includes(value)) throw new Error('Hãy lưu lại mật khẩu của mã này trong mục Mã mật khẩu trước khi dùng.');
                    } },
                ]}>
                <Input.Password prefix={<LockKeyhole aria-hidden size={15} className="text-slate-400" />}
                    placeholder={editing ? 'Để trống nếu giữ mật khẩu cũ' : 'Nhập mật khẩu game'}
                    autoComplete="new-password" maxLength={64} disabled={disabled} />
            </Form.Item>
            {useCode && <div className="mb-4 text-xs md:col-span-2">
                {readyCodes.includes(password)
                    ? 'Sử dụng mật khẩu đã lưu của bạn. Sau thanh toán, tool kiểm tra đồ và đổi mật khẩu trước khi giao khách.'
                    : 'Mã này được lưu bằng phiên bản cũ. Lưu lại mật khẩu trong mục Mã mật khẩu để dùng tự động.'}
            </div>}
            <Form.Item name="category_id" label="Danh mục" rules={[{ required: true, message: 'Chọn danh mục đăng acc.' }]}>
                <Select showSearch optionFilterProp="label" disabled={disabled} placeholder="Chọn danh mục"
                    notFoundContent="Không có danh mục được phép đăng tự động"
                    options={config.categories.map(item => ({ value: item.id, label: '#' + item.id + ' · ' + item.name }))} />
            </Form.Item>
            <Form.Item name="server_game_id" label="Server đăng nhập game" rules={[{ required: true, message: 'Chọn server đăng nhập của acc.' }]}>
                <Select showSearch optionFilterProp="label" disabled={disabled} placeholder="Chọn server acc đang chơi"
                    options={config.loginServers.map(item => ({ value: item.id, disabled: !item.available,
                        label: item.name + ' → ' + (item.display_server_name || 'Chưa liên kết server hiển thị') + (item.available ? '' : ' · Chưa sẵn sàng') }))} />
            </Form.Item>
            <Form.Item name="price" label="Giá bán" rules={[{ required: true, type: 'number', min: 1, message: 'Nhập giá bán từ 1đ.' }]}>
                <InputNumber<number> className="w-full" min={1} max={9999999999} precision={0} addonAfter="đ" disabled={disabled}
                    formatter={value => `${value ?? ''}`.replace(/\B(?=(\d{3})+(?!\d))/g, '.')}
                    parser={value => Number((value || '').replace(/\./g, ''))} />
            </Form.Item>
        </div>
        <Form.Item name="description" label="Mô tả (có thể để trống)">
            <Input.TextArea rows={3} maxLength={10000} disabled={disabled} />
        </Form.Item>
        {category && <div className="mb-4 text-sm text-slate-600 dark:text-slate-300">
            Kiểu chụp: <strong>{captureLabels[profile || ''] || 'Chưa cấu hình'}</strong>
            {loginServer && <>{' · '}Hiển thị trên tin bán: <strong>{loginServer.display_server_name || 'Chưa liên kết'}</strong></>}
        </div>}
        <Form.Item name="future_chest" valuePropName="checked" className="mb-1">
            <Checkbox disabled={disabled || profile !== 'mid'}>Chụp thêm rương tương lai</Checkbox>
        </Form.Item>
        <p className="mb-4 text-xs text-slate-600 dark:text-slate-300">
            Áp dụng cho acc tầm trung từ nhiệm vụ #25. Khi chọn mục này, tool dùng <strong>1 ngọc xanh hoặc hồng</strong> để tăng tốc,
            kể cả khi chỉ còn 1 ngọc. Nếu hết cả hai loại, tool chờ miễn phí.
        </p>
    </>;
}

export default function AutoAccountPublish() {
    const [config, setConfig] = useState<AutoConfig>({ categories: [], loginServers: [], servers: [] });
    const compact = !Grid.useBreakpoint().lg;
    const [page, setPage] = useState<AutoPage>(emptyPage);
    const [form] = Form.useForm<Draft>();
    const [editForm] = Form.useForm<Draft>();
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState<string | number | null>(null);
    const [loadError, setLoadError] = useState('');
    const [configError, setConfigError] = useState('');
    const [editing, setEditing] = useState<AutoJob | null>(null);
    const [imageRefresh, setImageRefresh] = useState<number | 'bulk' | null>(null);
    const [locked, setLocked] = useState(false);
    const [mode, setMode] = useState<'single' | 'bulk'>('single');
    const [bulkLocked, setBulkLocked] = useState(false);
    const request = useRef<(Draft & { request_id: string }) | null>(null);
    const controller = useRef<AbortController>();
    const currentPage = useRef(1);
    const applied = useRef(initialFilters);
    const [filters, setFilters] = useState(initialFilters);
    const [search, setSearch] = useState('');
    const [counts, setCounts] = useState<JobCounts | null>(null);
    const [refreshing, setRefreshing] = useState(false);

    const refresh = useCallback(async (pageNumber = currentPage.current, background = false) => {
        if (background && controller.current) return;
        controller.current?.abort();
        const next = new AbortController();
        controller.current = next;
        if (!background) setRefreshing(true);
        const query = applied.current;
        try {
            const response = await axios.get<{ data: AutoPage; summary: JobCounts }>(accountAutoBase, {
                params: { ...query, q: query.q || undefined, page: pageNumber }, signal: next.signal,
            });
            if (next.signal.aborted) return;
            const { data, summary } = response.data;
            if (!Array.isArray(data?.data) || !Number.isInteger(data.current_page)
                || ![...counters, ...detailFilters].every(({ key }) => Number.isInteger(summary?.[key]))) {
                throw new Error('Unexpected queue response');
            }
            currentPage.current = data.current_page;
            setPage(data);
            setCounts(summary);
            setLoadError('');
        } catch (error) {
            if (!next.signal.aborted) setLoadError(errorText(error, 'Chưa tải được danh sách đăng tự động. Bấm Làm mới để thử lại.'));
        } finally {
            if (controller.current === next) {
                controller.current = undefined;
                setRefreshing(false);
            }
        }
    }, []);
    const applyFilters = useCallback((next: JobFilters) => {
        const previous = applied.current;
        if (next.q !== previous.q || next.category_id !== previous.category_id || next.server_game_id !== previous.server_game_id) {
            setCounts(null);
        }
        applied.current = next;
        currentPage.current = 1;
        setFilters(next);
        setPage(emptyPage);
        setLoadError('');
        return refresh(1);
    }, [refresh]);
    const resetFilters = () => {
        setSearch('');
        return applyFilters(initialFilters);
    };
    const changeFilters = (patch: Partial<JobFilters>) => {
        void applyFilters({ ...filters, q: search.trim(), ...patch });
    };
    useEffect(() => {
        const q = search.trim();
        if (q === filters.q) return;
        const timer = window.setTimeout(() => void applyFilters({ ...applied.current, q }), 350);
        return () => window.clearTimeout(timer);
    }, [search, filters.q, applyFilters]);
    useEffect(() => {
        let mounted = true;
        const load = async () => {
            try {
                const response = await axios.get(`${accountAutoBase}/config`);
                const data = response.data.data;
                if (!Array.isArray(data?.categories) || !Array.isArray(data?.loginServers) || !Array.isArray(data?.servers)) throw new Error('Unexpected config response');
                if (mounted) setConfig(data);
            } catch (error) {
                if (mounted) setConfigError(errorText(error, 'Không tải được cấu hình đăng tự động. Tải lại trang để thử lại.'));
            } finally { if (mounted) setLoading(false); }
        };
        void load(); void refresh();
        return () => { mounted = false; controller.current?.abort(); request.current = null; };
    }, [refresh]);
    const hasActive = (counts?.active ?? 0) > 0;
    const filtered = filters.filter !== 'all' || !!filters.q || !!filters.server_game_id || !!filters.category_id;
    const selectedLabel = [...counters, ...detailFilters].find(entry => entry.key === filters.filter)?.label;
    useEffect(() => {
        if (!hasActive || loadError || busy !== null) return;
        const timer = window.setInterval(() => { if (document.visibilityState === 'visible') void refresh(undefined, true); }, 5000);
        return () => window.clearInterval(timer);
    }, [hasActive, loadError, busy, refresh]);

    const submit = async (values: Draft) => {
        if (!request.current) request.current = { ...values, description: values.description || '', future_chest: !!values.future_chest, request_id: crypto.randomUUID() };
        setBusy('submit'); setLocked(true);
        try {
            const response = await axios.post(accountAutoBase, request.current);
            if (response.data?.success !== true) throw new Error('Queue request not acknowledged');
            request.current = null; setLocked(false); form.resetFields();
            message.success('Đã xếp hàng. Acc chỉ mở bán sau khi đăng nhập và tải đủ ảnh.');
            await resetFilters();
        } catch (error) {
            if (axios.isAxiosError(error) && [400, 403, 409, 422].includes(error.response?.status || 0)) {
                request.current = null; setLocked(false);
                message.error(errorText(error, 'Chưa lưu được yêu cầu đăng acc.'));
            } else {
                message.warning('Chưa xác nhận được kết quả. Kiểm tra danh sách hoặc bấm Gửi lại cùng yêu cầu để tránh tạo trùng.');
            }
        } finally { setBusy(null); }
    };
    const retry = async (item: AutoJob) => {
        setBusy(item.id);
        try { const response = await axios.post(`${accountAutoBase}/${item.id}/retry`); if (response.data?.success !== true) throw new Error('Retry not acknowledged'); message.success('Đã xếp hàng đăng lại.'); await refresh(); }
        catch (error) { message.error(errorText(error, 'Chưa thể đăng lại acc.')); }
        finally { setBusy(null); }
    };
    const startEdit = (item: AutoJob) => {
        setEditing(item);
        editForm.setFieldsValue({ account_name: item.account_name, account_password: '', category_id: item.category_id,
            server_game_id: item.server_game_id || undefined, price: Number(item.price), description: item.description || '', future_chest: item.future_chest });
    };
    const saveEdit = async (values: Draft) => {
        if (!editing) return;
        setBusy(editing.id);
        const payload = { ...values, description: values.description || '', future_chest: !!values.future_chest };
        if (!payload.account_password) delete payload.account_password;
        try { const response = await axios.patch(`${accountAutoBase}/${editing.id}`, payload); if (response.data?.success !== true) throw new Error('Update not acknowledged'); setEditing(null); editForm.resetFields(); message.success('Đã lưu. Bấm Đăng lại khi muốn chạy tiếp.'); await refresh(); }
        catch (error) { message.error(errorText(error, 'Chưa lưu được thông tin acc.')); }
        finally { setBusy(null); }
    };

    const renderAccount = (item: AutoJob) => <>
        <strong className="break-all">{item.account_name}</strong>
        <span className="ml-2 text-xs text-slate-500 dark:text-slate-400">#{item.id}</span>
        <div className="mt-1 break-all text-xs text-slate-500 dark:text-slate-400">User: {item.created_by?.username || (item.created_by?.id || item.user_id ? '#' + (item.created_by?.id || item.user_id) : '—')}</div>
    </>;
    const renderCategory = (item: AutoJob) => <>
        {item.categoryName || config.categories.find(c => c.id === item.category_id)?.name || `#${item.category_id}`}
        <div>{Number(item.price).toLocaleString('vi-VN')}đ</div>
    </>;
    const renderServer = (item: AutoJob) => {
        const server = config.servers.find(s => s.id === item.server_id);
        return <>
            <div>{config.loginServers.find(s => s.id === item.server_game_id)?.name || ('#' + item.server_game_id)}</div>
            <div className="text-xs text-slate-500 dark:text-slate-400">Tin bán: {server?.name_view || server?.name || ('#' + item.server_id)}</div>
        </>;
    };
    const renderStatus = (item: AutoJob) => {
        const details = item.error_message || failures[item.error_code || ''] || item.progress_message || item.message || item.error_code;
        return <>
            <Tag color={statuses[item.status]?.color || 'default'}>{statuses[item.status]?.label || item.status}</Tag>
            {item.image_refresh_nick_id && <div className="text-xs text-blue-600 dark:text-blue-300">Chụp lại ảnh tin #{item.image_refresh_nick_id}</div>}
            {item.future_chest && <span className="text-xs text-slate-500 dark:text-slate-400">Có chọn rương tương lai</span>}
            {details && <div className="mt-1 max-w-sm break-words text-sm text-slate-600 dark:text-slate-300">{details}</div>}
            {item.status === 'rejected' && <div className="mt-1 text-xs text-red-600 dark:text-red-400">Chưa hiển thị trên shop</div>}
        </>;
    };
    const renderActions = (item: AutoJob) => {
        if (editableStates.includes(item.status)) return <Space wrap>
            {!item.image_refresh_nick_id && <Button disabled={busy !== null} onClick={() => startEdit(item)}>Sửa thông tin</Button>}
            <Popconfirm title="Đăng lại acc này?" okText="Đăng lại" cancelText="Hủy" onConfirm={() => retry(item)}
                description={<div className="max-w-52">{item.image_refresh_nick_id ? 'Chụp lại ảnh vào đúng tin cũ. Lượt này không cấp thêm quyền dùng ngọc tăng tốc.' : item.future_chest ? 'Khi đi tương lai, tool dùng 1 ngọc xanh hoặc hồng để tăng tốc, kể cả ngọc cuối cùng. Nếu hết cả hai loại, tool chờ miễn phí.' : 'Tool sẽ kiểm tra đăng nhập và chụp bộ ảnh mới.'}</div>}>
                <Button loading={busy === item.id} disabled={busy !== null}>Đăng lại</Button>
            </Popconfirm>
        </Space>;
        if (item.status === 'published' && item.nick_id) return <Space wrap><Button onClick={() => setImageRefresh(item.nick_id!)}>Chụp lại ảnh</Button><Button
            onClick={() => router.visit('/admin/games/accounts', { data: { search: item.nick_id } })}>Xem tin #{item.nick_id}</Button></Space>;
        return null;
    };

    return <div className="space-y-5">
        {imageRefresh !== null && <AutoImageRefreshModal initialId={typeof imageRefresh === 'number' ? imageRefresh : undefined} onClose={() => setImageRefresh(null)} onCreated={resetFilters} />}
        <Alert type="info" showIcon message="web_auto tự đăng nhập, chụp ảnh và đăng bán theo danh mục."
            description="Chọn danh mục và server đăng nhập. Kiểu chụp và server hiển thị trên tin sẽ được chọn tự động. Hành tinh và cải trang lấy theo dữ liệu game." />
        <Card title={<span className="whitespace-normal">Thêm acc đăng tự động</span>} loading={loading}
            extra={config.can_use_password_codes && <PasswordCodeSettings configured={config.password_codes ?? []} ready={config.password_codes_ready ?? []}
                disabled={locked || bulkLocked || busy !== null} onSaved={(codes, ready) => {
                    setConfig(current => ({ ...current, password_codes: codes, password_codes_ready: ready }));
                    form.setFields([{ name: 'account_password', errors: [] }]);
                }} />}>
            {configError && <Alert className="mb-4" type="warning" showIcon message={configError} />}
            {config.can_bulk_create && <Segmented className="mb-4 max-w-full" value={mode}
                disabled={locked || bulkLocked || busy !== null} onChange={value => setMode(value as 'single' | 'bulk')}
                options={[{ value: 'single', label: 'Đăng từng acc' }, { value: 'bulk', label: 'Đăng hàng loạt' }]} />}
            <div hidden={mode === 'bulk' && !!config.can_bulk_create}>
            <Form form={form} layout="vertical" initialValues={{ future_chest: false }} onFinish={submit}>
                <CaptureFields config={config} disabled={locked} />
                {locked && <Alert className="mb-4" type="warning" showIcon message="Đang giữ nguyên yêu cầu để kiểm tra kết quả, tránh đăng trùng." />}
                <Button type="primary" htmlType={locked ? 'button' : 'submit'} loading={busy === 'submit'} disabled={!!configError || (busy !== null && busy !== 'submit')}
                    onClick={locked ? () => request.current && void submit(request.current) : undefined}>
                    {locked ? 'Gửi lại cùng yêu cầu' : 'Xếp hàng đăng tự động'}
                </Button>
            </Form>
            </div>
            {config.can_bulk_create && <div hidden={mode !== 'bulk'}>
                <BulkAutoAccountPublish config={config} base={accountAutoBase}
                    disabled={!!configError || locked || (busy !== null && busy !== 'bulk')}
                    onBusyChange={value => setBusy(value ? 'bulk' : null)} onLockChange={setBulkLocked}
                    onCreated={resetFilters} />
            </div>}
        </Card>
        <Card size="small" title={<span className="whitespace-normal">Theo dõi đăng acc tự động</span>}
            extra={<Space wrap>{config.can_bulk_create && <Button size="small" disabled={busy !== null} onClick={() => setImageRefresh('bulk')}>Chụp lại ảnh theo ID tin</Button>}<Button size="small" icon={<RefreshCw size={13} />} loading={refreshing} disabled={busy !== null} onClick={() => void refresh()}>Làm mới</Button></Space>}>
            {loadError && <Alert className="mb-4" type="warning" showIcon message={loadError} />}
            <div className="mb-3 grid grid-cols-2 gap-2 lg:grid-cols-[minmax(12rem,2fr)_1fr_1fr_auto]">
                <Input className="col-span-2 lg:col-auto" allowClear prefix={<Search size={15} className="text-slate-400" />}
                    aria-label="Tìm tài khoản hoặc mã yêu cầu" placeholder="Tên tài khoản hoặc #ID yêu cầu" maxLength={191}
                    value={search} onChange={event => setSearch(event.target.value)}
                    onPressEnter={() => changeFilters({})} />
                <Select showSearch allowClear optionFilterProp="label" aria-label="Lọc server đăng nhập" placeholder="Tất cả server"
                    value={filters.server_game_id} onChange={value => changeFilters({ server_game_id: value })}
                    options={config.loginServers.map(server => ({ value: server.id, label: server.name }))} />
                <Select showSearch allowClear optionFilterProp="label" aria-label="Lọc danh mục" placeholder="Tất cả danh mục"
                    value={filters.category_id} onChange={value => changeFilters({ category_id: value })}
                    options={config.categories.map(category => ({ value: category.id, label: category.name }))} />
                <Button className="col-span-2 lg:col-auto" onClick={() => void resetFilters()} disabled={!filtered && !search}>Xóa lọc</Button>
            </div>
            <JobDashboard counts={counts} filter={filters.filter} onSelect={filter => changeFilters({ filter })} />
            <div className="mb-2 flex flex-wrap items-center justify-between gap-1 text-xs text-slate-600 dark:text-slate-300">
                <span aria-live="polite">{counts && !refreshing ? `${page.total.toLocaleString('vi-VN')} yêu cầu · ${selectedLabel}` : refreshing ? 'Đang tải…' : ''}</span>
                <span>Chưa đăng xong gồm các acc đang chờ, đang xử lý hoặc gặp lỗi.</span>
            </div>
            <Table<AutoJob> size="small" rowKey="id" dataSource={page.data} pagination={false} loading={refreshing}
                showHeader={!compact} scroll={compact ? undefined : { x: 890 }} tableLayout="fixed"
                locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={loadError ? 'Chưa có dữ liệu' : filtered ? 'Không có acc phù hợp' : 'Chưa có acc đăng tự động'} /> }}
                columns={compact ? [{
                    key: 'job', render: (_, item) => <div className="space-y-2 py-1">
                        <div>{renderAccount(item)}</div>
                        <div className="flex justify-between gap-2 text-xs">
                            <div>{renderCategory(item)}</div><div className="text-right">{renderServer(item)}</div>
                        </div>
                        <div>{renderStatus(item)}</div>
                        {renderActions(item)}
                    </div>,
                }] : [
                    { title: 'Tài khoản', key: 'account', width: '19%', render: (_, item) => renderAccount(item) },
                    { title: 'Danh mục / Giá', key: 'category', width: '17%', render: (_, item) => renderCategory(item) },
                    { title: 'Server', key: 'server', width: '15%', render: (_, item) => renderServer(item) },
                    { title: 'Trạng thái', key: 'status', render: (_, item) => renderStatus(item) },
                    { title: 'Thao tác', key: 'actions', width: 240, render: (_, item) => renderActions(item) },
                ]} />
            {page.total > page.per_page && <Pagination className="mt-4" current={page.current_page} pageSize={page.per_page} total={page.total} simple={compact} responsive showSizeChanger={false} disabled={refreshing} onChange={value => void refresh(value)} />}
        </Card>
        <Modal title="Sửa thông tin trước khi đăng lại" open={!!editing} destroyOnHidden onCancel={() => { setEditing(null); editForm.resetFields(); }}
            footer={null} width={680} maskClosable={busy === null}>
            <Form name="autoAccountEdit" form={editForm} layout="vertical" onFinish={saveEdit}>
                <CaptureFields config={config} editing disabled={busy !== null} />
                <Space><Button onClick={() => { setEditing(null); editForm.resetFields(); }} disabled={busy !== null}>Hủy</Button><Button type="primary" htmlType="submit" loading={busy !== null}>Lưu thông tin</Button></Space>
            </Form>
        </Modal>
    </div>;
}
